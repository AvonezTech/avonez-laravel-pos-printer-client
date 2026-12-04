<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions;

use Illuminate\Http\Client\Response;
use Throwable;

/**
 * The print server answered, but not with success.
 *
 * The server states its reason in a JSON "message", which is written for an
 * operator ("Printer is offline."), so it is carried through unchanged. A failed
 * print still records a job, which is kept here for inspection.
 */
class PrinterRequestFailed extends PosPrinterException
{
    /**
     * @param  array<string, mixed>  $payload
     */
    final public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly array $payload = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function fromResponse(Response $response, string $context): self
    {
        $payload = is_array($decoded = $response->json()) ? $decoded : [];
        $message = is_string($payload['message'] ?? null) ? $payload['message'] : $response->reason();

        return new self(
            sprintf('%s failed with HTTP %d: %s', $context, $response->status(), $message === '' ? 'no reason given' : $message),
            $response->status(),
            $payload,
        );
    }

    /**
     * @param  list<string>  $undeclared
     * @param  list<string>  $accepted
     */
    public static function undeclaredAttributes(string $template, array $undeclared, array $accepted): self
    {
        return new self(
            sprintf(
                'Template "%s" does not declare %s: %s. It accepts: %s.',
                $template,
                count($undeclared) === 1 ? 'the attribute' : 'the attributes',
                implode(', ', $undeclared),
                $accepted === [] ? 'no attributes' : implode(', ', $accepted),
            ),
            422,
            ['undeclared' => $undeclared],
        );
    }

    public static function unauthenticated(string $context): self
    {
        return new self(
            sprintf('%s was refused: the print server rejected the API token. Pair this device again to store a current token.', $context),
            401,
        );
    }

    /**
     * The job the server recorded before the print failed, when it reported one.
     *
     * @return array<string, mixed>|null
     */
    public function job(): ?array
    {
        return isset($this->payload['id'], $this->payload['status']) ? $this->payload : null;
    }
}
