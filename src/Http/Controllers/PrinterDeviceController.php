<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Http\Controllers;

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\InvalidSetupCode;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\OwnerNotResolvable;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\SetupCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Hands a signed-in operator the print servers their owner has paired.
 *
 * The browser needs this because the print server only answers on the local
 * network: the page, not the application server, is what can reach it. The
 * response therefore contains bearer tokens, which is why the route is
 * authenticated, why it is never cached, and why an ability can be required on
 * top of being logged in.
 */
class PrinterDeviceController
{
    public function __construct(protected readonly AvonezPosPrinterClient $printers) {}

    /** The owner's devices, their printers and their role assignments. */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeRequest($request);

        try {
            return $this->private(response()->json($this->printers->browserPayload()));
        } catch (OwnerNotResolvable $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function show(Request $request, int $device): JsonResponse
    {
        $this->authorizeRequest($request);

        try {
            $found = $this->printers->device($device);
        } catch (OwnerNotResolvable $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        if (! $found instanceof PrinterDevice) {
            return response()->json(['message' => 'That print server is not paired with this account.'], 404);
        }

        return $this->private(response()->json($found->toBrowserPayload()));
    }

    /**
     * Pair a print server from a scanned payload.
     *
     * The printer list is optional and comes from the client, because the
     * client is on the print server's network and this process is usually not.
     * It is validated the same as any other input.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeRequest($request);

        $data = $request->validate([
            'payload' => ['required', 'string', 'max:2048'],
            'name' => ['nullable', 'string', 'max:255'],
            'printers' => ['sometimes', 'array', 'max:200'],
            'printers.*.id' => ['required', 'integer', 'min:1'],
            'printers.*.name' => ['required', 'string', 'max:255'],
            'printers.*.type' => ['nullable', 'string', 'max:64'],
            'printers.*.connection' => ['nullable', 'string', 'max:64'],
            'printers.*.paper_width_mm' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'printers.*.is_default' => ['nullable', 'boolean'],
        ]);

        try {
            $device = $this->printers->register(
                code: SetupCode::parse($data['payload']),
                name: $data['name'] ?? null,
                printers: $data['printers'] ?? null,
            );
        } catch (InvalidSetupCode $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (OwnerNotResolvable $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $this->private(response()->json($device->toBrowserPayload(), 201));
    }

    /**
     * Refresh a device's cached printer list from what the browser just read.
     */
    public function sync(Request $request, int $device): JsonResponse
    {
        $this->authorizeRequest($request);

        $data = $request->validate([
            'printers' => ['required', 'array', 'max:200'],
            'printers.*.id' => ['required', 'integer', 'min:1'],
            'printers.*.name' => ['required', 'string', 'max:255'],
            'printers.*.type' => ['nullable', 'string', 'max:64'],
            'printers.*.connection' => ['nullable', 'string', 'max:64'],
            'printers.*.paper_width_mm' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'printers.*.is_default' => ['nullable', 'boolean'],
        ]);

        try {
            $found = $this->printers->device($device);
        } catch (OwnerNotResolvable $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        if (! $found instanceof PrinterDevice) {
            return response()->json(['message' => 'That print server is not paired with this account.'], 404);
        }

        $found->syncPrinters($data['printers']);

        return $this->private(response()->json($found->fresh(['printers', 'assignments.printer'])?->toBrowserPayload() ?? []));
    }

    protected function authorizeRequest(Request $request): void
    {
        $ability = config('avonez-laravel-pos-printer-client.routes.ability');

        if (is_string($ability) && $ability !== '') {
            Gate::forUser($request->user())->authorize($ability);
        }
    }

    /** Tokens must not be stored by a browser or an intermediary. */
    protected function private(JsonResponse $response): JsonResponse
    {
        return $response->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
        ]);
    }
}
