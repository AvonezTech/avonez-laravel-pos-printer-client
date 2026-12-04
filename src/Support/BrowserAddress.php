<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Support;

/**
 * The addresses a browser should try, in order, to reach a print server.
 *
 * A page served over HTTPS may not fetch a plain-HTTP address on a private IP
 * (mixed content); only localhost, 127.0.0.1 and [::1] are exempt. So a server
 * paired as http://192.168.1.92:9123 is reachable from a secure page only when
 * that page's machine also runs it, through a loopback alias. The order here
 * mirrors addressesFor() in the bundled JavaScript client.
 */
final class BrowserAddress
{
    /** @var list<string> */
    public const array TRUSTED_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

    /**
     * @return list<string>
     */
    public static function candidates(string $baseUrl, ?string $preferred = null, bool $pageIsSecure = true): array
    {
        $candidates = [];

        if ($preferred !== null && $preferred !== '') {
            $candidates[] = $preferred;
        }

        $parts = parse_url($baseUrl);
        $port = is_array($parts) && isset($parts['port']) ? ':'.$parts['port'] : '';

        /** An HTTPS address would present a certificate for its own name, not for localhost. */
        if (is_array($parts) && mb_strtolower((string) ($parts['scheme'] ?? '')) === 'http') {
            foreach (['localhost', '127.0.0.1'] as $alias) {
                $candidates[] = 'http://'.$alias.$port;
            }
        }

        $candidates[] = $baseUrl;

        $candidates = array_values(array_unique(array_map(static fn (string $url): string => rtrim($url, '/'), $candidates)));

        if (! $pageIsSecure) {
            return $candidates;
        }

        $reachable = array_values(array_filter($candidates, static fn (string $url): bool => ! self::isBlockedOnSecurePage($url)));
        $blocked = array_values(array_filter($candidates, static fn (string $url): bool => self::isBlockedOnSecurePage($url)));

        return [...$reachable, ...$blocked];
    }

    /** Would a browser refuse to fetch this address from an HTTPS page? */
    public static function isBlockedOnSecurePage(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || mb_strtolower((string) ($parts['scheme'] ?? '')) !== 'http') {
            return false;
        }

        return ! in_array(mb_strtolower((string) ($parts['host'] ?? '')), self::TRUSTED_HOSTS, true);
    }
}
