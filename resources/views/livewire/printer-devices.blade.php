{{--
    Paired print servers, and which printer does which named job.

    "Check" and "Refresh printers" run in the browser, since that is the side
    that can reach the print server; each hands its result back to Livewire.

    Deliberately unstyled beyond a light inline skeleton: publish this view and
    restyle it with the host application's own design system.
--}}
<div
    x-data="{
        busy: null,
        results: {},
        async check(device) {
            this.busy = device.id;
            this.results[device.id] = { state: 'checking', message: 'Checking…' };

            try {
                const { PosPrinterClient, addressesFor } = window.AvonezPosPrinter;
                const client = await PosPrinterClient.connectFirstReachable(
                    addressesFor(device.url, { preferred: device.browser_url }),
                    device.token,
                );
                const result = await client.verify();

                if (result.ok) {
                    this.results[device.id] = { state: 'ok', message: `Online at ${client.url}, ${result.printers.length} printer(s).` };
                    await $wire.syncPrinters(device.id, result.printers);
                } else if (result.reason === 'blocked') {
                    this.results[device.id] = { state: 'error', message: result.message };
                } else if (result.reason === 'token') {
                    this.results[device.id] = { state: 'error', message: 'The token was refused. Pair this server again.' };
                } else {
                    this.results[device.id] = { state: 'error', message: 'No answer. This terminal may be on another network.' };
                }
            } catch (error) {
                this.results[device.id] = { state: 'error', message: error.message };
            } finally {
                this.busy = null;
            }
        },
        /**
         * A template reaches only the printer type holding its media, so the test
         * page is chosen by type: sending pos/kot to a label printer is a 422.
         * Attributes beyond a visible marker are left out, so the print server
         * fills them from its own Settings.
         */
        testPage(type) {
            if (type === 'label') {
                return ['label/product', { items: [{ product_name: 'TEST PRINT', sku: 'TEST', copies: 1 }] }];
            }

            if (type === 'laser' || type === 'inkjet_or_laser_printer') {
                return ['a4/invoice', {}];
            }

            return ['pos/kot', { heading: 'TEST PRINT' }];
        },
        async test(device, printer, type) {
            this.busy = device.id;

            try {
                const { PosPrinterClient, addressesFor } = window.AvonezPosPrinter;
                const reachable = await PosPrinterClient.connectFirstReachable(
                    addressesFor(device.url, { preferred: device.browser_url }),
                    device.token,
                );
                const client = PosPrinterClient.fromDevice({ ...device, url: reachable.url });
                const [template, attributes] = this.testPage(type);
                const job = await client.templatePrint(template, attributes, { printer: String(printer) });

                this.results[device.id] = {
                    state: job.status === 'printed' ? 'ok' : 'error',
                    message: job.status === 'printed' ? 'Test page sent.' : (job.error ?? 'The printer refused the job.'),
                };
            } catch (error) {
                this.results[device.id] = { state: 'error', message: error.message };
            } finally {
                this.busy = null;
            }
        },
    }"
    class="avonez-pos-printer-devices"
>
    {{-- Loaded once per page, before Livewire's scripts; see the scan view. --}}
    @assets
        <script type="module" src="{{ $scriptUrl }}"></script>
    @endassets

    @if ($status)
        <p role="status" class="avonez-pos-printer-devices__status">{{ $status }}</p>
    @endif

    @if ($error)
        <p role="alert" class="avonez-pos-printer-devices__error">{{ $error }}</p>
    @endif

    <section>
        <h2>Printer stations</h2>

        @forelse ($devices as $device)
            {{--
                The payload carries this device's token, which the browser needs to
                call the print server. It is already on an authenticated page for
                this owner; keep it out of any shared or cached markup.
            --}}
            <article
                class="avonez-pos-printer-devices__device @unless ($device->is_active) is-off @endunless"
                x-data="{ device: @js($device->toBrowserPayload()) }"
                wire:key="device-{{ $device->id }}"
            >
                <header>
                    <strong>{{ $device->name }}</strong>
                    <code>{{ $device->base_url }}</code>
                    @if ($device->browser_url)
                        <small>(this terminal uses <code>{{ $device->browser_url }}</code>)</small>
                    @endif

                    @unless ($device->is_active)
                        <em>switched off</em>
                    @endunless
                </header>

                <p class="avonez-pos-printer-devices__meta">
                    {{ $device->printers->where('is_active', true)->count() }} printer(s)
                    @if ($device->last_seen_at)
                        · last seen {{ $device->last_seen_at->diffForHumans() }}
                    @endif
                </p>

                <template x-if="results[device.id]">
                    <p x-bind:class="results[device.id].state === 'ok'
                        ? 'avonez-pos-printer-devices__status'
                        : 'avonez-pos-printer-devices__error'"
                       x-text="results[device.id].message"></p>
                </template>

                <ul>
                    @foreach ($device->printers->where('is_active', true) as $printer)
                        <li wire:key="printer-{{ $printer->id }}">
                            {{ $printer->name }}
                            <small>
                                {{ $printer->type?->label() ?? 'unknown type' }}
                                {{-- Which media a printer reports depends on its type: a roll width, a label size or a page size. --}}
                                @if ($printer->paper_width_mm) · {{ $printer->paper_width_mm }}mm @endif
                                @if ($printer->label_width_mm && $printer->label_height_mm)
                                    · {{ rtrim(rtrim(number_format($printer->label_width_mm, 2), '0'), '.') }} ×
                                    {{ rtrim(rtrim(number_format($printer->label_height_mm, 2), '0'), '.') }}mm
                                @endif
                                @if ($printer->page_size) · {{ strtoupper($printer->page_size) }} @endif
                                @if ($printer->is_default) · default @endif
                            </small>

                            <button type="button" x-on:click="test(device, {{ $printer->remote_id }}, @js($printer->type?->value))"
                                    x-bind:disabled="busy === device.id">
                                Test print
                            </button>
                        </li>
                    @endforeach
                </ul>

                <div class="avonez-pos-printer-devices__actions">
                    <button type="button" x-on:click="check(device)" x-bind:disabled="busy === device.id">
                        Check &amp; refresh printers
                    </button>

                    <label>
                        <span>Address this terminal's browser uses <small>(blank to work it out)</small></span>
                        <input type="text" placeholder="http://localhost:9123" value="{{ $device->browser_url }}"
                               x-on:change="$wire.setBrowserUrl({{ $device->id }}, $event.target.value)">
                    </label>

                    <button type="button" wire:click="toggleActive({{ $device->id }})">
                        {{ $device->is_active ? 'Switch off' : 'Switch on' }}
                    </button>

                    <button type="button"
                            wire:click="forget({{ $device->id }})"
                            wire:confirm="Unpair {{ $device->name }}? Roles pointing at it will be cleared.">
                        Unpair
                    </button>
                </div>
            </article>
        @empty
            <p>No printer is connected yet. Scan a print server's QR code to add one.</p>
        @endforelse
    </section>

    @if ($devices->isNotEmpty())
        <section>
            <h2>What prints where</h2>
            <p class="avonez-pos-printer-devices__meta">
                Each job asks for a role rather than a printer, so hardware can change without touching the app.
            </p>

            @foreach ($roles as $role => $label)
                <div class="avonez-pos-printer-devices__role" wire:key="role-{{ $role }}">
                    <strong>{{ $label }}</strong>
                    <code>{{ $role }}</code>

                    <label>
                        <span>Station</span>
                        <select wire:model="assignments.{{ $role }}.device_id">
                            <option value="">Not assigned</option>
                            @foreach ($devices->where('is_active', true) as $device)
                                <option value="{{ $device->id }}">{{ $device->name }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>Printer</span>
                        <select wire:model="assignments.{{ $role }}.printer_id">
                            <option value="">Let the print server choose</option>
                            @foreach ($devices as $device)
                                @if ((int) ($assignments[$role]['device_id'] ?? 0) === $device->id)
                                    @foreach ($device->printers->where('is_active', true) as $printer)
                                        <option value="{{ $printer->id }}">{{ $printer->name }}</option>
                                    @endforeach
                                @endif
                            @endforeach
                        </select>
                    </label>

                    {{--
                        Only meaningful when no printer is named: it tells the print
                        server which kind of printer to pick, so the role survives the
                        hardware behind it being swapped.
                    --}}
                    <label>
                        <span>Or any printer of type</span>
                        <select wire:model="assignments.{{ $role }}.type">
                            <option value="">No preference</option>
                            @foreach ($printerTypes as $type)
                                <option value="{{ $type->value }}">{{ $type->label() }}</option>
                            @endforeach
                        </select>
                    </label>

                    <label>
                        <span>Copies</span>
                        <input type="number" min="1" max="99" wire:model="assignments.{{ $role }}.copies">
                    </label>

                    <button type="button" wire:click="assign('{{ $role }}')">Save</button>
                    <button type="button" wire:click="unassign('{{ $role }}')">Clear</button>
                </div>
            @endforeach
        </section>
    @endif

    <style>
        .avonez-pos-printer-devices { display: grid; gap: 1.5rem; max-width: 48rem; }
        .avonez-pos-printer-devices__device { border: 1px solid #e4e4e7; border-radius: 0.5rem; padding: 1rem; margin-bottom: 0.75rem; }
        .avonez-pos-printer-devices__device.is-off { opacity: 0.6; }
        .avonez-pos-printer-devices__device header { display: flex; gap: 0.5rem; align-items: baseline; flex-wrap: wrap; }
        .avonez-pos-printer-devices__device code { color: #52525b; font-size: 0.8125rem; }
        .avonez-pos-printer-devices__device ul { list-style: none; padding: 0; display: grid; gap: 0.375rem; }
        .avonez-pos-printer-devices__device li { display: flex; gap: 0.5rem; align-items: baseline; flex-wrap: wrap; }
        .avonez-pos-printer-devices__meta, .avonez-pos-printer-devices__device small { color: #52525b; font-size: 0.8125rem; }
        .avonez-pos-printer-devices__actions { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-top: 0.75rem; }
        .avonez-pos-printer-devices__role { display: flex; gap: 0.75rem; align-items: end; flex-wrap: wrap; border-bottom: 1px solid #f4f4f5; padding: 0.75rem 0; }
        .avonez-pos-printer-devices__role label { display: grid; gap: 0.25rem; font-size: 0.8125rem; }
        .avonez-pos-printer-devices__status { color: #15803d; }
        .avonez-pos-printer-devices__error { color: #b91c1c; }
    </style>
</div>
