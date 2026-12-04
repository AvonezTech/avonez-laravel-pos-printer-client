{{--
    Pairing screen.

    The camera, the decode, the call to the print server and the read of its
    printer list all happen in the browser, because the print server answers
    only on this terminal's network. Livewire is handed the result to store.

    Deliberately unstyled beyond a light inline skeleton: publish this view and
    restyle it with the host application's own design system.
--}}
<div
    x-data="avonezPrinterScanner({
        facingMode: @js($scanner['facing_mode'] ?? 'environment'),
        interval: @js($scanner['scan_interval'] ?? 250),
    })"
    wire:ignore.self
    class="avonez-pos-printer-scan"
>
    {{--
        @assets loads this once per page, ahead of Livewire's own scripts, and
        never again on a re-render. That ordering matters: the module registers
        the Alpine component below, so it has to run before Alpine starts.
    --}}
    @assets
        <script type="module" src="{{ $scriptUrl }}"></script>
    @endassets

    <div class="avonez-pos-printer-scan__head">
        <h2>Connect a printer</h2>
        <p>
            Open the print server's pairing screen and scan the QR code it shows. The code carries the
            server's address on this network and the token this terminal needs.
        </p>
    </div>

    {{-- Server-side outcomes. --}}
    @if ($status)
        <p role="status" class="avonez-pos-printer-scan__status">{{ $status }}</p>
    @endif

    @if ($error)
        <p role="alert" class="avonez-pos-printer-scan__error">{{ $error }}</p>
    @endif

    {{-- Browser-side outcomes: unreachable server, declined camera, bad code. --}}
    <template x-if="notice">
        <p role="status" class="avonez-pos-printer-scan__status" x-text="notice"></p>
    </template>

    <template x-if="error">
        <p role="alert" class="avonez-pos-printer-scan__error" x-text="error"></p>
    </template>

    <label class="avonez-pos-printer-scan__field">
        <span>Name this printer station <small>(optional)</small></span>
        <input type="text" wire:model="name" placeholder="Front counter" maxlength="255">
    </label>

    <div class="avonez-pos-printer-scan__camera" x-show="scanning" x-cloak>
        <video x-ref="video" muted playsinline></video>
        <p>Point the camera at the QR code.</p>
    </div>

    <div class="avonez-pos-printer-scan__actions">
        <button type="button" x-show="supported && !scanning" x-on:click="scanning = true" x-bind:disabled="busy">
            Scan QR code
        </button>

        <button type="button" x-show="scanning" x-on:click="scanning = false">
            Stop scanning
        </button>

        <span x-show="busy" x-cloak>Checking the print server&hellip;</span>
    </div>

    {{--
        A camera needs a secure page and a decoder. Where either is missing the
        payload can be pasted, so pairing is never blocked by the browser.
    --}}
    <div x-show="!supported" x-cloak class="avonez-pos-printer-scan__fallback">
        <p x-text="unsupportedReason"></p>
    </div>

    <details class="avonez-pos-printer-scan__manual">
        <summary>Enter the pairing code by hand</summary>

        <label>
            <span>Pairing code</span>
            <input
                type="text"
                x-model="manual"
                placeholder="{{ $setupUri }}?url=...&amp;token=..."
                x-on:keydown.enter.prevent="submitManual()"
                autocomplete="off"
                spellcheck="false"
            >
        </label>

        <p class="avonez-pos-printer-scan__hint">
            Or type the print server's address and token. A page served over HTTPS can only reach a plain-HTTP
            print server through <code>http://localhost:&lt;port&gt;</code>, on the machine it runs on.
        </p>

        <label>
            <span>Print server address</span>
            <input type="text" x-model="manualUrl" placeholder="http://localhost:9123" autocomplete="off" spellcheck="false">
        </label>

        <label>
            <span>Token</span>
            <input type="password" x-model="manualToken" autocomplete="off" spellcheck="false">
        </label>

        <button type="button" x-on:click="submitManual()" x-bind:disabled="busy">Connect</button>
    </details>

    <style>
        .avonez-pos-printer-scan { display: grid; gap: 1rem; max-width: 32rem; }
        .avonez-pos-printer-scan__head p { color: #52525b; font-size: 0.875rem; margin: 0.25rem 0 0; }
        .avonez-pos-printer-scan__field { display: grid; gap: 0.25rem; font-size: 0.875rem; }
        .avonez-pos-printer-scan__field input,
        .avonez-pos-printer-scan__manual input { padding: 0.5rem; border: 1px solid #d4d4d8; border-radius: 0.375rem; width: 100%; }
        .avonez-pos-printer-scan__camera video { width: 100%; max-width: 24rem; border-radius: 0.5rem; background: #18181b; aspect-ratio: 4 / 3; object-fit: cover; }
        .avonez-pos-printer-scan__actions { display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap; }
        .avonez-pos-printer-scan__status { color: #15803d; }
        .avonez-pos-printer-scan__error { color: #b91c1c; }
        .avonez-pos-printer-scan__hint { color: #52525b; margin: 0; }
        .avonez-pos-printer-scan__manual { font-size: 0.875rem; display: grid; gap: 0.5rem; }
        [x-cloak] { display: none !important; }
    </style>
</div>
