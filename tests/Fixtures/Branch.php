<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * Stands in for the host application's owning entity — a branch, an outlet, an
 * organisation — which the package never defines and resolves at run time.
 *
 * @property int $id
 * @property string $name
 */
class Branch extends Model
{
    protected $table = 'branches';

    protected $guarded = [];

    public $timestamps = false;
}
