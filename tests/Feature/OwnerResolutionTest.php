<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\AvonezPosPrinterClient;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\OwnerNotResolvable;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\Branch;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Tests\Fixtures\BranchOwnerResolver;

function printers(): AvonezPosPrinterClient
{
    return app(AvonezPosPrinterClient::class);
}

it('refuses to act when the application has not said who the owner is', function () {
    printers()->devices();
})->throws(OwnerNotResolvable::class, 'No printer owner resolver is configured');

it('resolves the owner from a registered closure', function () {
    $branch = $this->branch('Downtown');

    expect(printers()->owner()->is($branch))->toBeTrue()
        ->and(printers()->hasOwner())->toBeTrue();
});

it('resolves the owner from a configured resolver class', function () {
    /** @var Branch $branch */
    $branch = Branch::query()->create(['name' => 'Airport']);

    config()->set('avonez-laravel-pos-printer-client.owner.resolver', BranchOwnerResolver::class);

    expect(printers()->owner()->is($branch))->toBeTrue();
});

it('fails when a configured resolver finds no owner', function () {
    config()->set('avonez-laravel-pos-printer-client.owner.resolver', BranchOwnerResolver::class);

    printers()->owner();
})->throws(OwnerNotResolvable::class, 'returned no owner');

it('fails when the configured resolver class does not exist', function () {
    config()->set('avonez-laravel-pos-printer-client.owner.resolver', 'App\\Nope');

    printers()->owner();
})->throws(OwnerNotResolvable::class, 'must be a class implementing ResolvesPrinterOwner');

it('fails when the configured resolver does not implement the contract', function () {
    config()->set('avonez-laravel-pos-printer-client.owner.resolver', Branch::class);

    printers()->owner();
})->throws(OwnerNotResolvable::class, 'must be a class implementing ResolvesPrinterOwner');

it('refuses an unsaved owner, which could not own a stored device', function () {
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): Branch => new Branch(['name' => 'Unsaved']));

    printers()->owner();
})->throws(OwnerNotResolvable::class, 'unsaved');

it('fails when a registered closure returns nothing', function () {
    AvonezPosPrinterClient::resolveOwnerUsing(fn (): ?Branch => null);

    printers()->owner();
})->throws(OwnerNotResolvable::class, 'returned no owner');

it('reports a missing owner without throwing when asked softly', function () {
    expect(printers()->ownerOrNull())->toBeNull()
        ->and(printers()->hasOwner())->toBeFalse();
});

it('prefers a registered closure over a configured class', function () {
    Branch::query()->create(['name' => 'Airport']);
    $chosen = $this->branch('Downtown');

    config()->set('avonez-laravel-pos-printer-client.owner.resolver', BranchOwnerResolver::class);

    expect(printers()->owner()->is($chosen))->toBeTrue();
});
