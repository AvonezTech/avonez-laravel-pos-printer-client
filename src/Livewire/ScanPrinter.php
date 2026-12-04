<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Livewire;

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\InvalidSetupCode;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\OwnerNotResolvable;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\SetupCode;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Pair a print server by scanning the QR code on its pairing screen.
 *
 * The work is split because of where the print server lives. The browser reads
 * the QR code, calls the server to confirm it answers, and reads its printer
 * list — none of which this process can usually do, since the server is only
 * reachable on the terminal's own network. This component then stores what the
 * browser found.
 *
 * So the printer list arriving here is client input and is validated as such.
 * It is not trusted for anything but naming printers: the token is only ever
 * taken from the pairing payload, never from the printer list.
 */
class ScanPrinter extends Component
{
    /** A name for the device, defaulting to its host and port. */
    public string $name = '';

    #[Locked]
    public ?int $pairedDeviceId = null;

    public string $status = '';

    public string $error = '';

    public function mount(): void
    {
        $this->status = '';
        $this->error = '';
    }

    /**
     * Store a scanned pairing code and the printers the browser read from it.
     *
     * $browserUrl is the address that answered in the browser, when it was not
     * the one in the code.
     *
     * @param  array<int, array<string, mixed>>  $printers
     */
    public function pair(string $payload, array $printers = [], ?string $browserUrl = null): void
    {
        $this->error = '';
        $this->status = '';

        try {
            $code = SetupCode::parse($payload);
        } catch (InvalidSetupCode $e) {
            $this->error = $e->getMessage();

            return;
        }

        $validator = Validator::make(
            ['printers' => $printers, 'name' => $this->name === '' ? null : $this->name],
            [
                'name' => ['nullable', 'string', 'max:255'],
                'printers' => ['array', 'max:200'],
                'printers.*.id' => ['required', 'integer', 'min:1'],
                'printers.*.name' => ['required', 'string', 'max:255'],
                'printers.*.type' => ['nullable', 'string', 'max:64'],
                'printers.*.connection' => ['nullable', 'string', 'max:64'],
                'printers.*.paper_width_mm' => ['nullable', 'integer', 'min:1', 'max:2000'],
                'printers.*.is_default' => ['nullable', 'boolean'],
            ],
        );

        if ($validator->fails()) {
            $this->error = 'The print server reported printers this application could not read. Pair again, or check the print server version.';

            return;
        }

        try {
            $device = app(AvonezPosPrinterClient::class)->register(
                code: $code,
                name: $this->name === '' ? null : $this->name,
                printers: $printers,
                browserUrl: $this->usableUrl($browserUrl),
            );
        } catch (OwnerNotResolvable $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->pairedDeviceId = (int) $device->getKey();
        $this->name = '';
        $this->status = sprintf(
            'Paired %s with %d printer%s.',
            $device->name,
            $count = $device->printers->where('is_active', true)->count(),
            $count === 1 ? '' : 's',
        );

        $this->dispatch('avonez-printer-paired', deviceId: $this->pairedDeviceId);
    }

    protected function usableUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        try {
            return SetupCode::normalizeUrl($url);
        } catch (InvalidSetupCode) {
            return null;
        }
    }

    public function render(): View
    {
        return view('avonez-laravel-pos-printer-client::livewire.scan-printer', [
            'scanner' => (array) config('avonez-laravel-pos-printer-client.scanner', []),
            'scriptUrl' => $this->scriptUrl(),
            'setupUri' => SetupCode::URI,
        ]);
    }

    protected function scriptUrl(): string
    {
        $name = (string) config('avonez-laravel-pos-printer-client.routes.name_prefix', 'avonez-pos-printer.');

        return route($name.'script');
    }
}
