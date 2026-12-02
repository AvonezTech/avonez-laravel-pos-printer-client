/**
 * Avonez POS Printer — browser client.
 *
 * The print server listens on the local network only, so the page is what can
 * reach it: the application server generally cannot. Everything that touches a
 * printer therefore happens here, and the server is told afterwards what was
 * found.
 *
 * Loaded as a plain ES module with no build step and no dependencies:
 *
 *     import { PosPrinterClient, SetupScanner, parseSetupPayload }
 *         from '/avonez-pos-printer/avonez-pos-printer.js';
 *
 * It is also attached to window.AvonezPosPrinter and registers an Alpine
 * component, which is how the bundled Livewire views use it.
 */

const SETUP_URI = 'posprint://setup';

/** The print server's own error shape is {"message": "..."}; keep that wording. */
export class PosPrinterError extends Error {
  constructor(message, { status = 0, payload = null, cause = null } = {}) {
    super(message);
    this.name = 'PosPrinterError';
    this.status = status;
    this.payload = payload;
    this.cause = cause;
  }

  /** True when the stored token is no longer the server's. */
  get isUnauthenticated() {
    return this.status === 401;
  }

  /** True when nothing answered: wrong network, server not running. */
  get isUnreachable() {
    return this.status === 0;
  }
}

/**
 * Read a pairing payload.
 *
 *     posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=66JmhOEu...
 *
 * Strict, because a half-decoded QR code should fail at the scanner rather than
 * become a device that never prints.
 */
export function parseSetupPayload(payload) {
  const text = String(payload ?? '').trim();

  if (!text.toLowerCase().startsWith(SETUP_URI)) {
    throw new PosPrinterError(
      'That QR code is not a printer pairing code. Scan the code on the print server pairing screen.',
    );
  }

  // A custom scheme is "opaque" to URL(), so read the query string directly.
  const query = text.slice(text.indexOf('?') + 1);
  const parameters = new URLSearchParams(text.includes('?') ? query : '');
  const url = (parameters.get('url') ?? '').trim();
  const token = (parameters.get('token') ?? '').trim();

  if (!url) {
    throw new PosPrinterError('The pairing code is missing the print server address.');
  }

  if (!token) {
    throw new PosPrinterError('The pairing code is missing the print server token.');
  }

  return { url: normalizeUrl(url), token, payload: text };
}

export function looksLikeSetupPayload(payload) {
  return String(payload ?? '').trim().toLowerCase().startsWith(SETUP_URI);
}

function normalizeUrl(url) {
  let parsed;

  try {
    parsed = new URL(url);
  } catch {
    throw new PosPrinterError(`"${url}" is not a usable print server address.`);
  }

  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    throw new PosPrinterError(`"${url}" is not an http or https address.`);
  }

  return parsed.origin;
}

/**
 * Every call the print server answers, from the browser.
 *
 * One instance per print server, because each issues its own token.
 */
export class PosPrinterClient {
  /**
   * @param {object} options
   * @param {string} options.url    Print server origin, e.g. http://192.168.1.92:9123
   * @param {string} [options.token] Bearer token from the pairing code.
   * @param {string} [options.apiPrefix='/api']
   * @param {number} [options.timeout=15000] Milliseconds before the call is abandoned.
   */
  constructor({ url, token = null, apiPrefix = '/api', timeout = 15000 } = {}) {
    if (!url) {
      throw new PosPrinterError('A print server address is required.');
    }

    this.url = String(url).replace(/\/+$/, '');
    this.token = token;
    this.apiPrefix = `/${String(apiPrefix).replace(/^\/+|\/+$/g, '')}`;
    this.timeout = timeout;
  }

  static fromSetupPayload(payload, options = {}) {
    const { url, token } = parseSetupPayload(payload);

    return new PosPrinterClient({ url, token, ...options });
  }

  /** Build a client from one entry of the package's devices endpoint. */
  static fromDevice(device, options = {}) {
    return new PosPrinterClient({ url: device.url, token: device.token, ...options });
  }

  // -- Health and discovery -------------------------------------------------

  /**
   * Is the server up? Never rejects: "no" is the answer to the question, and
   * off-network is the normal reason for it.
   */
  async health() {
    try {
      const payload = await this.#json('GET', '/health', null, { authenticated: false });

      return { ok: payload?.status === 'ok', status: payload?.status ?? '', payload };
    } catch (error) {
      return { ok: false, status: error.isUnreachable ? 'unreachable' : `http_${error.status}`, payload: null };
    }
  }

  /** The enabled printers, ordered by name. */
  printers() {
    return this.#json('GET', '/printers');
  }

  /** Health plus a token check, which is what pairing needs to confirm. */
  async verify() {
    const health = await this.health();

    if (!health.ok) {
      return { ok: false, reason: 'unreachable', printers: [] };
    }

    try {
      return { ok: true, reason: null, printers: await this.printers() };
    } catch (error) {
      return {
        ok: false,
        reason: error.isUnauthenticated ? 'token' : 'error',
        message: error.message,
        printers: [],
      };
    }
  }

  // -- Files ----------------------------------------------------------------

  /**
   * Render a PDF or image without printing it, to show an operator what will
   * come out. Resolves with PNG data URIs, one per page.
   */
  preview(file, { printer = null, type = null } = {}) {
    return this.#json('POST', '/preview', this.#fileBody(file, { printer, type }));
  }

  /** Print a PDF or image. Resolves with the recorded job. */
  print(file, { printer = null, type = null, copies = 1 } = {}) {
    return this.#json('POST', '/print', this.#fileBody(file, { printer, type, copies }));
  }

  /** One recorded job, for polling an outcome. */
  job(id) {
    return this.#json('GET', `/jobs/${encodeURIComponent(id)}`);
  }

  // -- Templates ------------------------------------------------------------

  /** Every layout with its page size and accepted attributes. */
  async templates() {
    const payload = await this.#json('GET', '/templates');

    return payload?.templates ?? [];
  }

  /** One layout, with the attributes it accepts and their defaults. */
  template(key) {
    return this.#json('GET', this.#templatePath(key));
  }

  /** A layout as a PDF Blob, ready for an <iframe>, a download or window.print(). */
  templatePdf(key, attributes = {}) {
    return this.#blob('POST', `${this.#templatePath(key)}/pdf`, { attributes });
  }

  /**
   * A layout as PNG data URIs. Naming a thermal printer renders the actual
   * bitmap that printer would receive rather than a screen rendering.
   */
  templateImage(key, attributes = {}, { printer = null, width = null } = {}) {
    return this.#json('POST', `${this.#templatePath(key)}/image`, this.#clean({ attributes, printer, width }));
  }

  /** A layout as plain text, for a text-mode printer or for a log. */
  templateReceipt(key, attributes = {}, { printer = null, columns = null } = {}) {
    return this.#json('POST', `${this.#templatePath(key)}/receipt`, this.#clean({ attributes, printer, columns }));
  }

  /** Draw a layout and print it. Resolves with the recorded job. */
  templatePrint(key, attributes = {}, { printer = null, type = null, copies = 1 } = {}) {
    return this.#json('POST', `${this.#templatePath(key)}/print`, this.#clean({ attributes, printer, type, copies }));
  }

  /**
   * Print a layout on whichever printer holds a role, using the assignment the
   * server stored. Pass the role entry from the devices endpoint.
   */
  templatePrintForRole(role, key, attributes = {}) {
    if (!role) {
      throw new PosPrinterError('No printer is assigned to that role yet.');
    }

    return this.templatePrint(key, attributes, {
      printer: role.printer ?? null,
      type: role.type ?? null,
      copies: role.copies ?? 1,
    });
  }

  /** Open the browser's print dialog on a rendered layout. */
  async printTemplateInBrowser(key, attributes = {}) {
    const blob = await this.templatePdf(key, attributes);
    const url = URL.createObjectURL(blob);
    const frame = document.createElement('iframe');

    frame.style.position = 'fixed';
    frame.style.width = '0';
    frame.style.height = '0';
    frame.style.border = '0';
    frame.src = url;

    document.body.appendChild(frame);

    await new Promise((resolve) => frame.addEventListener('load', resolve, { once: true }));

    frame.contentWindow?.focus();
    frame.contentWindow?.print();

    // Left in place: removing the frame mid-dialog cancels the print.
    setTimeout(() => {
      frame.remove();
      URL.revokeObjectURL(url);
    }, 60_000);

    return true;
  }

  // -- Internals ------------------------------------------------------------

  /** A template key carries one slash ("pos/kot"); both halves are path segments. */
  #templatePath(key) {
    const segments = String(key)
      .replace(/^\/+|\/+$/g, '')
      .split('/')
      .map(encodeURIComponent);

    return `/templates/${segments.join('/')}`;
  }

  #fileBody(file, extra) {
    const body = new FormData();

    body.append('file', file, file.name ?? 'document.pdf');

    for (const [key, value] of Object.entries(extra)) {
      if (value !== null && value !== undefined && value !== '') {
        body.append(key, value);
      }
    }

    return body;
  }

  #clean(values) {
    return Object.fromEntries(
      Object.entries(values).filter(([, value]) => value !== null && value !== undefined && value !== ''),
    );
  }

  async #send(method, path, body, { authenticated = true } = {}) {
    const headers = { Accept: 'application/json' };

    if (authenticated && this.token) {
      headers.Authorization = `Bearer ${this.token}`;
    }

    let payload = body;

    // FormData sets its own multipart boundary, so only JSON is encoded here.
    if (body && !(body instanceof FormData)) {
      headers['Content-Type'] = 'application/json';
      payload = JSON.stringify(body);
    }

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), this.timeout);

    let response;

    try {
      response = await fetch(`${this.url}${this.apiPrefix}${path}`, {
        method,
        headers,
        body: payload ?? undefined,
        signal: controller.signal,
        // The token is the credential; sending cookies to a printer would be noise.
        credentials: 'omit',
        mode: 'cors',
      });
    } catch (error) {
      throw new PosPrinterError(
        `Could not reach the print server at ${this.url}. Check that this device is on the same network and that the server is running.`,
        { cause: error },
      );
    } finally {
      clearTimeout(timer);
    }

    if (response.status === 401) {
      throw new PosPrinterError(
        'The print server rejected the token. Pair this terminal again to store a current one.',
        { status: 401 },
      );
    }

    if (!response.ok) {
      const failure = await response.clone().json().catch(() => null);

      throw new PosPrinterError(failure?.message ?? `The print server answered with HTTP ${response.status}.`, {
        status: response.status,
        payload: failure,
      });
    }

    return response;
  }

  async #json(method, path, body = null, options = {}) {
    const response = await this.#send(method, path, body, options);

    return response.status === 204 ? null : response.json();
  }

  async #blob(method, path, body = null) {
    const response = await this.#send(method, path, body);

    return response.blob();
  }
}

/**
 * The print servers this operator's owner has paired, from the package's
 * authenticated endpoint. The response carries tokens, so it is never cached.
 */
export async function fetchDevices(endpoint = '/avonez-pos-printer/devices') {
  const response = await fetch(endpoint, {
    headers: { Accept: 'application/json' },
    credentials: 'same-origin',
    cache: 'no-store',
  });

  if (!response.ok) {
    const failure = await response.json().catch(() => null);

    throw new PosPrinterError(failure?.message ?? `Could not load paired printers (HTTP ${response.status}).`, {
      status: response.status,
      payload: failure,
    });
  }

  return response.json();
}

/**
 * Scans pairing QR codes from a camera.
 *
 * Decoding comes from the browser's own BarcodeDetector where it exists
 * (Chrome, Edge, Android). Nothing is bundled as a fallback, because these
 * terminals are often on an offline network where a CDN is not reachable: so
 * where BarcodeDetector is missing, supply any decoder — jsQR, ZXing — as
 * `decoder`, or let the interface fall back to pasting the payload.
 *
 *     new SetupScanner({
 *       video,
 *       decoder: (imageData) => window.jsQR(imageData.data, imageData.width, imageData.height)?.data,
 *       onResult: (code) => ...,
 *     })
 */
export class SetupScanner {
  constructor({
    video,
    onResult = () => {},
    onError = () => {},
    decoder = null,
    facingMode = 'environment',
    interval = 250,
  } = {}) {
    this.video = video;
    this.onResult = onResult;
    this.onError = onError;
    this.decoder = decoder;
    this.facingMode = facingMode;
    this.interval = interval;
    this.stream = null;
    this.timer = null;
    this.detector = null;
    this.canvas = null;
    this.running = false;
  }

  /** Whether this browser can scan at all, given what has been supplied. */
  static isSupported(decoder = null) {
    const secure = typeof window !== 'undefined' && window.isSecureContext;
    const camera = Boolean(navigator.mediaDevices?.getUserMedia);

    return Boolean(secure && camera && ('BarcodeDetector' in window || decoder));
  }

  /** Why scanning is unavailable, in words an operator can act on. */
  static unsupportedReason(decoder = null) {
    if (typeof window !== 'undefined' && !window.isSecureContext) {
      return 'Camera access needs a secure page. Open this screen over HTTPS, or on localhost, or paste the pairing code instead.';
    }

    if (!navigator.mediaDevices?.getUserMedia) {
      return 'This browser does not give pages access to a camera. Paste the pairing code instead.';
    }

    if (!('BarcodeDetector' in window) && !decoder) {
      return 'This browser cannot decode QR codes on its own. Paste the pairing code instead, or supply a QR decoder.';
    }

    return null;
  }

  async start() {
    if (this.running) {
      return;
    }

    const reason = SetupScanner.unsupportedReason(this.decoder);

    if (reason) {
      this.onError(new PosPrinterError(reason));

      return;
    }

    try {
      this.stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: this.facingMode },
        audio: false,
      });
    } catch (error) {
      this.onError(
        new PosPrinterError(
          error?.name === 'NotAllowedError'
            ? 'Camera access was declined. Allow the camera for this site, or paste the pairing code instead.'
            : 'No camera could be opened on this device. Paste the pairing code instead.',
          { cause: error },
        ),
      );

      return;
    }

    this.video.srcObject = this.stream;
    this.video.setAttribute('playsinline', 'true');
    await this.video.play().catch(() => {});

    if ('BarcodeDetector' in window) {
      this.detector = new window.BarcodeDetector({ formats: ['qr_code'] });
    }

    this.running = true;
    this.timer = setInterval(() => this.#tick(), this.interval);
  }

  stop() {
    this.running = false;

    if (this.timer) {
      clearInterval(this.timer);
      this.timer = null;
    }

    this.stream?.getTracks().forEach((track) => track.stop());
    this.stream = null;

    if (this.video) {
      this.video.srcObject = null;
    }
  }

  async #tick() {
    if (!this.running || this.video.readyState < 2) {
      return;
    }

    try {
      const text = this.detector ? await this.#detect() : this.#decode();

      if (!text || !looksLikeSetupPayload(text)) {
        return;
      }

      // Stop before handing the result over: a second frame would pair twice.
      this.stop();
      this.onResult(parseSetupPayload(text));
    } catch (error) {
      if (error instanceof PosPrinterError) {
        this.onError(error);
      }
    }
  }

  async #detect() {
    const found = await this.detector.detect(this.video);

    return found?.[0]?.rawValue ?? null;
  }

  #decode() {
    if (!this.canvas) {
      this.canvas = document.createElement('canvas');
    }

    const width = this.video.videoWidth;
    const height = this.video.videoHeight;

    if (!width || !height) {
      return null;
    }

    this.canvas.width = width;
    this.canvas.height = height;

    const context = this.canvas.getContext('2d', { willReadFrequently: true });

    context.drawImage(this.video, 0, 0, width, height);

    return this.decoder(context.getImageData(0, 0, width, height)) ?? null;
  }
}

const AvonezPosPrinter = {
  PosPrinterClient,
  PosPrinterError,
  SetupScanner,
  parseSetupPayload,
  looksLikeSetupPayload,
  fetchDevices,
};

if (typeof window !== 'undefined') {
  window.AvonezPosPrinter = AvonezPosPrinter;

  /**
   * Alpine bindings for the bundled Livewire views.
   *
   * The scanner reads the code, checks the server and reads its printer list —
   * all of which only the browser can do — then hands the result to Livewire to
   * persist.
   */
  const register = () => {
    if (!window.Alpine || window.Alpine.__avonezPosPrinter) {
      return;
    }

    window.Alpine.__avonezPosPrinter = true;

    window.Alpine.data('avonezPrinterScanner', (options = {}) => ({
      scanning: false,
      busy: false,
      error: null,
      notice: null,
      manual: '',
      supported: SetupScanner.isSupported(window.jsQR ? jsQrDecoder : null),
      unsupportedReason: SetupScanner.unsupportedReason(window.jsQR ? jsQrDecoder : null),
      scanner: null,

      init() {
        this.$watch('scanning', (on) => (on ? this.open() : this.close()));
      },

      destroy() {
        this.close();
      },

      async open() {
        this.error = null;
        this.scanner = new SetupScanner({
          video: this.$refs.video,
          decoder: window.jsQR ? jsQrDecoder : null,
          facingMode: options.facingMode ?? 'environment',
          interval: options.interval ?? 250,
          onResult: (code) => this.pair(code.payload),
          onError: (error) => {
            this.error = error.message;
            this.scanning = false;
          },
        });

        await this.scanner.start();
      },

      close() {
        this.scanner?.stop();
        this.scanner = null;
      },

      /** Paste path, for a browser that cannot use a camera. */
      submitManual() {
        if (!this.manual.trim()) {
          return;
        }

        this.pair(this.manual.trim());
      },

      /**
       * Check the server from here, read its printers, then let the server
       * store it. The application server cannot do any of the first part.
       */
      async pair(payload) {
        this.busy = true;
        this.error = null;
        this.notice = null;
        this.scanning = false;

        try {
          const code = parseSetupPayload(payload);
          const client = new PosPrinterClient({ url: code.url, token: code.token });
          const result = await client.verify();

          if (!result.ok) {
            this.error =
              result.reason === 'unreachable'
                ? `Found the code, but nothing answered at ${code.url}. Check that this terminal is on the same network as the print server.`
                : (result.message ?? 'The print server refused that pairing code. Reopen its pairing screen and scan again.');

            return;
          }

          await this.$wire.pair(payload, result.printers);

          this.notice = `Paired with ${code.url}.`;
          this.manual = '';
        } catch (error) {
          this.error = error.message;
        } finally {
          this.busy = false;
        }
      },
    }));
  };

  const jsQrDecoder = (imageData) =>
    window.jsQR?.(imageData.data, imageData.width, imageData.height)?.data ?? null;

  document.addEventListener('alpine:init', register);

  if (window.Alpine) {
    register();
  }
}

export default AvonezPosPrinter;
