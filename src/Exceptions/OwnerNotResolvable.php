<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions;

/**
 * An owner-scoped call was made before the application said who the owner is.
 *
 * Devices always belong to an owner, and only the host application knows what
 * that is at run time, so this fails loudly instead of falling back to every
 * device in the database.
 */
class OwnerNotResolvable extends PosPrinterException
{
    public static function unconfigured(): self
    {
        return new self(
            'No printer owner resolver is configured. Register one from a service provider, for example '
            .'AvonezPosPrinterClient::resolveOwnerUsing(fn () => auth()->user()->branch), '
            .'or set avonez-laravel-pos-printer-client.owner.resolver to a class implementing ResolvesPrinterOwner. '
            .'Alternatively pass the owner explicitly to the call.',
        );
    }

    public static function returnedNothing(): self
    {
        return new self(
            'The printer owner resolver returned no owner. It must return an Eloquent model, such as the branch '
            .'or organisation the current operator belongs to.',
        );
    }

    public static function unsaved(string $class): self
    {
        return new self(sprintf(
            'The printer owner resolver returned an unsaved %s. An owner must exist in the database before devices can belong to it.',
            $class,
        ));
    }

    public static function invalidResolver(string $resolver): self
    {
        return new self(sprintf(
            'The configured printer owner resolver "%s" must be a class implementing ResolvesPrinterOwner.',
            $resolver,
        ));
    }
}
