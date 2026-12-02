<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Contracts\ResolvesPrinterOwner;
use Illuminate\Database\Eloquent\Model;

/**
 * The class-based half of owner resolution, for applications that would rather
 * configure a class than register a closure.
 */
class BranchOwnerResolver implements ResolvesPrinterOwner
{
    public function resolvePrinterOwner(): ?Model
    {
        return Branch::query()->first();
    }
}
