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

/**
 * Hosts a browser treats as potentially trustworthy, so an HTTPS page may fetch
 * plain HTTP from them. Any other http: address is mixed content and is blocked
 * before the request leaves the tab.
 */
const TRUSTED_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

/**
 * Would the browser refuse to fetch this address from the current page?
 * True for an http: address on anything but loopback, from a secure page.
 */
export function isMixedContentBlocked(url, pageIsSecure = typeof window !== 'undefined' && window.isSecureContext) {
  if (!pageIsSecure) {
    return false;
  }

  try {
    const { protocol, hostname } = new URL(url);

    return protocol === 'http:' && !TRUSTED_HOSTS.includes(hostname);
  } catch {
    return false;
  }
}

/**
 * The addresses to try, in order, for one print server: the preferred address,
 * then loopback aliases on the base URL's port, then the base URL itself. On a
 * secure page the ones the browser will allow are moved ahead of those it will
 * block. Mirrors PrinterDevice::browserUrls() on the server side.
 */
export function addressesFor(
  baseUrl,
  { preferred = null, pageIsSecure = typeof window !== 'undefined' && window.isSecureContext } = {},
) {
  const candidates = [];

  if (preferred) {
    candidates.push(preferred);
  }

  try {
    const base = new URL(baseUrl);

    // An https address presents a certificate for its own name, never for localhost.
    if (base.protocol === 'http:') {
      for (const alias of ['localhost', '127.0.0.1']) {
        candidates.push(`http://${alias}${base.port ? `:${base.port}` : ''}`);
      }
    }
  } catch {
    // An unparsable base URL is still offered as given, below.
  }

  candidates.push(baseUrl);

  const unique = [...new Set(candidates.map((url) => String(url).replace(/\/+$/, '')))];

  if (!pageIsSecure) {
    return unique;
  }

  return [
    ...unique.filter((url) => !isMixedContentBlocked(url, true)),
    ...unique.filter((url) => isMixedContentBlocked(url, true)),
  ];
}

/** The print server's own error shape is {"message": "..."}; keep that wording. */
export class PosPrinterError extends Error {
  constructor(message, { status = 0, payload = null, cause = null, blocked = false } = {}) {
    super(message);
    this.name = 'PosPrinterError';
    this.status = status;
    this.payload = payload;
    this.cause = cause;
    this.isBlocked = blocked;
  }

  /** True when the stored token is no longer the server's. */
  get isUnauthenticated() {
    return this.status === 401;
  }

  /** True when nothing answered: wrong network, server not running. */
  get isUnreachable() {
    return this.status === 0 && !this.isBlocked;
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

  // The address the print server's own machine should use; ignored when malformed.
  let local = null;

  try {
    local = parameters.get('local') ? normalizeUrl(parameters.get('local').trim()) : null;
  } catch {
    local = null;
  }

  return { url: normalizeUrl(url), token, local, payload: text };
}

export function looksLikeSetupPayload(payload) {
  return String(payload ?? '').trim().toLowerCase().startsWith(SETUP_URI);
}

/** The name the PHP side uses for the same check. */
export const looksLikeSetupCode = looksLikeSetupPayload;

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

function blockedMessage(url) {
  let local = 'http://localhost:9123';

  try {
    const { port } = new URL(url);

    local = `http://localhost${port ? `:${port}` : ''}`;
  } catch {
    // Keep the default example.
  }

  return `This page is served over HTTPS, so the browser will not let it reach ${url}. Use the print server's localhost address on the machine it runs on (${local}), or serve the print server over HTTPS.`;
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
   * @param {{endpoint: string}|null} [options.jobLog] Where to record each print's outcome
   *        (the package's devices/{id}/jobs endpoint). Best effort: never throws.
   */
  constructor({ url, token = null, apiPrefix = '/api', timeout = 15000, jobLog = null, strict = false } = {}) {
    if (!url) {
      throw new PosPrinterError('A print server address is required.');
    }

    this.url = String(url).replace(/\/+$/, '');
    this.token = token;
    this.apiPrefix = `/${String(apiPrefix).replace(/^\/+|\/+$/g, '')}`;
    this.timeout = timeout;
    this.jobLog = jobLog;
    this.strict = strict;
  }

  static fromSetupPayload(payload, options = {}) {
    const { url, token } = parseSetupPayload(payload);

    return new PosPrinterClient({ url, token, ...options });
  }

  /** Build a client from one entry of the package's devices endpoint. */
  static fromDevice(device, { logJobs = true, jobsEndpoint = null, ...options } = {}) {
    const jobLog =
      logJobs && device.id ? { endpoint: jobsEndpoint ?? `/avonez-pos-printer/devices/${device.id}/jobs` } : null;

    return new PosPrinterClient({ url: device.url, token: device.token, jobLog, ...options });
  }

  /**
   * Probe /api/health across candidate addresses and resolve to a client bound
   * to the first that answers. Rejects when none does; the error says whether
   * the browser blocked every address (error.isBlocked) or nothing answered, and
   * carries each attempt in error.attempts.
   *
   *     const client = await PosPrinterClient.connectFirstReachable(
   *       addressesFor(device.url, { preferred: device.browser_url }), device.token);
   */
  static async connectFirstReachable(urls, token = null, { probeTimeout = 3000, ...options } = {}) {
    const attempts = [];

    for (const url of [...new Set(urls)]) {
      const client = new PosPrinterClient({ url, token, ...options });
      const probe = new PosPrinterClient({ url, token, ...options, timeout: probeTimeout });
      const health = await probe.health();

      attempts.push({ url, status: health.status });

      if (health.ok) {
        return client;
      }
    }

    const blocked = attempts.length > 0 && attempts.every((attempt) => attempt.status === 'blocked');
    const error = new PosPrinterError(
      blocked
        ? blockedMessage(attempts[0].url)
        : `Nothing answered at ${attempts.map((attempt) => attempt.url).join(', ')}. Check that this device is on the same network and that the print server is running.`,
      { blocked },
    );

    error.attempts = attempts;

    throw error;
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
      const status = error.isBlocked ? 'blocked' : error.isUnreachable ? 'unreachable' : `http_${error.status}`;

      return { ok: false, status, payload: null };
    }
  }

  /** The enabled printers, ordered by name. */
  printers() {
    return this.#json('GET', '/printers');
  }

  /**
   * The label sheet formats configured on the server, for printing a grid of
   * labels on a laser printer. Pass a format's id as media.label_format.
   */
  async labelFormats() {
    const payload = await this.#json('GET', '/label-formats');

    return payload?.formats ?? [];
  }

  /** Health plus a token check, which is what pairing needs to confirm. */
  async verify() {
    const health = await this.health();

    if (!health.ok) {
      return health.status === 'blocked'
        ? { ok: false, reason: 'blocked', message: blockedMessage(this.url), printers: [] }
        : { ok: false, reason: 'unreachable', printers: [] };
    }

    try {
      return { ok: true, reason: null, printers: await this.printers() };
    } catch (error) {
      return {
        ok: false,
        reason: error.isBlocked ? 'blocked' : error.isUnauthenticated ? 'token' : 'error',
        message: error.message,
        printers: [],
      };
    }
  }

  // -- Files ----------------------------------------------------------------

  /** Print a PDF or image. Resolves with the recorded job. */
  print(file, { printer = null, type = null, copies = 1 } = {}) {
    return this.#logged(() => this.#json('POST', '/print', this.#fileBody(file, { printer, type, copies })), {
      printer,
      copies,
    });
  }

  /** One recorded job, for polling an outcome. */
  job(id) {
    return this.#json('GET', `/jobs/${encodeURIComponent(id)}`);
  }

  /**
   * The server's recorded jobs, newest first. Filters: printer, status
   * (pending|printed|failed), since (ISO 8601 with timezone), page, per_page.
   * Resolves with { data, meta: { page, per_page, total } }.
   */
  jobs({ printer = null, status = null, since = null, page = null, perPage = null } = {}) {
    const query = new URLSearchParams(
      Object.entries(this.#clean({ printer, status, since, page, per_page: perPage })).map(([k, v]) => [k, String(v)]),
    ).toString();

    return this.#json('GET', query ? `/jobs?${query}` : '/jobs');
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

  /**
   * A layout as a PDF Blob, ready for an <iframe>, a download or window.print().
   *
   * Nothing names a printer here, so the page is the layout's own default
   * unless `media` overrides it.
   */
  templatePdf(key, attributes = {}, { media = null } = {}) {
    return this.#blob('POST', this.#templatePost(key, '/pdf'), { attributes, ...this.#media(media) });
  }

  /**
   * A layout as plain text — the server's legacy receipt form, for a text-mode
   * printer or for a log. POS layouts only: a sheet or label layout is refused.
   */
  templateReceipt(key, attributes = {}, { printer = null, columns = null, media = null } = {}) {
    return this.#json('POST', this.#templatePost(key, '/receipt'), {
      ...this.#clean({ attributes, printer, columns }),
      ...this.#media(media),
    });
  }

  /**
   * Draw a layout and print it. Resolves with the recorded job.
   *
   * `media` overrides the paper for this job only — a 58mm roll in a printer
   * otherwise loaded with 80mm, or `{ label_format, skip }` to carry on down a
   * part-used sheet of labels.
   */
  templatePrint(key, attributes = {}, { printer = null, type = null, copies = 1, role = null, media = null } = {}) {
    return this.#logged(
      () =>
        this.#json('POST', this.#templatePost(key, '/print'), {
          ...this.#clean({ attributes, printer, type, copies }),
          ...this.#media(media),
        }),
      { printer, copies, template: key, role },
    );
  }

  /**
   * Print a layout on whichever printer holds a role, using the assignment the
   * server stored. Pass the role entry from the devices endpoint.
   */
  templatePrintForRole(role, key, attributes = {}, { media = null } = {}) {
    if (!role) {
      throw new PosPrinterError('No printer is assigned to that role yet.');
    }

    return this.templatePrint(key, attributes, {
      printer: role.printer ?? null,
      type: role.type ?? null,
      copies: role.copies ?? 1,
      role: role.role ?? null,
      media,
    });
  }

  /** Open the browser's print dialog on a rendered layout. */
  async printTemplateInBrowser(key, attributes = {}, { media = null } = {}) {
    const blob = await this.templatePdf(key, attributes, { media });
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

  /** Run a submission and, when a job log is set, tell the application how it ended. */
  async #logged(submit, context) {
    try {
      const job = await submit();

      await this.#recordJob({ ...context, status: job?.status ?? 'pending', remote_id: job?.id, error: job?.error });

      return job;
    } catch (error) {
      await this.#recordJob({
        ...context,
        status: 'failed',
        remote_id: error.payload?.id,
        error: error.message,
      });

      throw error;
    }
  }

  async #recordJob({ printer, template, role, status, copies, remote_id: remoteId, error }) {
    if (!this.jobLog?.endpoint) {
      return;
    }

    const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
    const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1];
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;

    if (xsrf) {
      headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrf);
    } else if (csrf) {
      headers['X-CSRF-TOKEN'] = csrf;
    }

    try {
      await fetch(this.jobLog.endpoint, {
        method: 'POST',
        headers,
        credentials: 'same-origin',
        body: JSON.stringify(
          this.#clean({
            printer: printer === null || printer === undefined ? null : String(printer),
            template,
            role,
            status,
            copies,
            remote_id: remoteId === null || remoteId === undefined ? null : String(remoteId),
            error: error ? String(error).slice(0, 2000) : null,
          }),
        ),
      });
    } catch {
      // The print already happened; a missing log line must not turn it into a failure.
    }
  }

  /** Template POST path; strict asks the server to refuse a payload missing required attributes. */
  #templatePost(key, suffix) {
    return `${this.#templatePath(key)}${suffix}${this.strict ? '?strict=1' : ''}`;
  }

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

  /**
   * The media object for a request body, or nothing at all.
   *
   * An omitted key means "take it from the printer", so a null is dropped
   * rather than sent: sending one would override the printer with nothing.
   */
  #media(media) {
    if (!media) {
      return {};
    }

    const values = this.#clean(media);

    return Object.keys(values).length > 0 ? { media: values } : {};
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

    // A secure page cannot fetch plain http from a LAN address. Say so, rather
    // than letting the TypeError read as "nothing answered".
    if (isMixedContentBlocked(this.url)) {
      throw new PosPrinterError(blockedMessage(this.url), { blocked: true });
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
  looksLikeSetupCode,
  isMixedContentBlocked,
  addressesFor,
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
      manualUrl: '',
      manualToken: '',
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
        if (this.manual.trim()) {
          this.pair(this.manual.trim());
        } else if (this.manualUrl.trim() && this.manualToken.trim()) {
          // Typing the address and token builds the same code a scan would carry.
          this.pair(`${SETUP_URI}?${new URLSearchParams({ url: this.manualUrl.trim(), token: this.manualToken.trim() })}`);
        }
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

          // The code's own address first only when the browser may use it; otherwise
          // the loopback aliases a print server on this very machine answers on.
          let client;

          try {
            client = await PosPrinterClient.connectFirstReachable(addressesFor(code.url, { preferred: code.local }), code.token);
          } catch (error) {
            this.error = error.isBlocked
              ? `${error.message} You can also enter the print server's address and token by hand below.`
              : `Found the code, but nothing answered at ${code.url}. Check that this terminal is on the same network as the print server.`;

            return;
          }

          const result = await client.verify();

          if (!result.ok) {
            this.error =
              result.reason === 'blocked'
                ? result.message
                : (result.message ?? 'The print server refused that pairing code. Reopen its pairing screen and scan again.');

            return;
          }

          await this.$wire.pair(payload, result.printers, client.url === code.url ? null : client.url);

          this.notice = `Paired with ${client.url}.`;
          this.manual = '';
          this.manualUrl = '';
          this.manualToken = '';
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
