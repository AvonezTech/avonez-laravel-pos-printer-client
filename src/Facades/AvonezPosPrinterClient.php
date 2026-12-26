<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @see \AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient
 *
 * @method static \Illuminate\Database\Eloquent\Model owner()
 * @method static \Illuminate\Database\Eloquent\Model|null ownerOrNull()
 * @method static bool hasOwner()
 * @method static \Illuminate\Database\Eloquent\Collection<int, \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice> devices(\Illuminate\Database\Eloquent\Model|null $owner = null, bool $onlyActive = true)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null device(int $id, \Illuminate\Database\Eloquent\Model|null $owner = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null defaultDevice(\Illuminate\Database\Eloquent\Model|null $owner = null)
 * @method static \Illuminate\Database\Eloquent\Collection<int, \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterAssignment> assignments(\Illuminate\Database\Eloquent\Model|null $owner = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterAssignment|null assignment(string $role, \Illuminate\Database\Eloquent\Model|null $owner = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterAssignment assign(string $role, \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice $device, \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\Printer|int|null $printer = null, int $copies = 1, \Illuminate\Database\Eloquent\Model|null $owner = null, \AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType|string|null $type = null)
 * @method static bool unassign(string $role, \Illuminate\Database\Eloquent\Model|null $owner = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice register(\AvonezPosPrinterClient\AvonezPosPrinterClient\Support\SetupCode|string $code, string|null $name = null, \Illuminate\Database\Eloquent\Model|null $owner = null, iterable<\AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrinterInfo|array<string, mixed>>|null $printers = null, string|null $browserUrl = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice sync(\AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice $device)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection for(\AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null $device = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection connection(string|null $baseUrl = null, string|null $token = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\PrinterConnection|null forRole(string $role, \Illuminate\Database\Eloquent\Model|null $owner = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrintJob printTemplateFor(string $role, string $template, array<string, mixed> $attributes = [], \Illuminate\Database\Eloquent\Model|null $owner = null, \AvonezPosPrinterClient\AvonezPosPrinterClient\Data\Media|null $media = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Data\TemplateDefinition template(string $key, \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null $device = null, bool $refresh = false)
 * @method static list<\AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LabelFormat> labelFormats(\AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null $device = null)
 * @method static void forgetTemplate(string|null $key = null, \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null $device = null)
 * @method static list<\AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LayoutDefinition> layouts(\AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null $device = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LayoutDefinition layout(string $key, \AvonezPosPrinterClient\AvonezPosPrinterClient\Models\PrinterDevice|null $device = null)
 * @method static \AvonezPosPrinterClient\AvonezPosPrinterClient\Data\HealthStatus health()
 * @method static array{devices: array<int, array<string, mixed>>, roles: array<string, string>} browserPayload(\Illuminate\Database\Eloquent\Model|null $owner = null)
 * @method static array<string, string> roles()
 * @method static void resolveOwnerUsing(\Closure|null $resolver)
 * @method static void forgetOwnerResolver()
 */
class AvonezPosPrinterClient extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient::class;
    }
}
