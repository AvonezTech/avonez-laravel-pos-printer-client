<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Supplies the entity that owns printer devices — a branch, an outlet, an
 * organisation — for the current request.
 *
 * The package has no opinion about what that entity is and never derives it.
 * Implement this in the host application and name the class in
 * avonez-laravel-pos-printer-client.owner.resolver, or register a closure with
 * AvonezPosPrinterClient::resolveOwnerUsing().
 */
interface ResolvesPrinterOwner
{
    /**
     * The owner for the current context, or null when there is none, which makes
     * owner-scoped calls fail rather than return another owner's devices.
     */
    public function resolvePrinterOwner(): ?Model;
}
