<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Support;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\InvalidSetupCode;
use SensitiveParameter;
use Stringable;

/**
 * The pairing payload a terminal scans from the print server.
 *
 *     posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=66JmhOEu...
 *
 * A custom scheme so a scanning app can claim it, carrying the two things a
 * terminal cannot work out for itself: where the server is on this network, and
 * the token it must send. Parsing is strict because a half-read QR code should
 * say so at the scanner rather than become a device that never prints.
 */
final readonly class SetupCode implements Stringable
{
    public const string SCHEME = 'posprint';

    public const string HOST = 'setup';

    public const string URI = self::SCHEME.'://'.self::HOST;

    public function __construct(
        public string $baseUrl,
        #[SensitiveParameter]
        public string $token,
    ) {}

    /**
     * Read a scanned or pasted payload.
     *
     * @throws InvalidSetupCode
     */
    public static function parse(#[SensitiveParameter] string $payload): self
    {
        $payload = trim($payload);

        if (! str_starts_with(mb_strtolower($payload), self::URI)) {
            throw InvalidSetupCode::scheme($payload);
        }

        $query = parse_url($payload, PHP_URL_QUERY);

        if (! is_string($query) || $query === '') {
            throw InvalidSetupCode::missing('url');
        }

        /**
         * parse_str yields an array for a repeated or bracketed key, such as
         * "url[]=...", so each value is only taken when it really is a string.
         *
         * @var array<string, mixed> $parameters
         */
        $parameters = [];
        parse_str($query, $parameters);

        $url = $parameters['url'] ?? null;
        $token = $parameters['token'] ?? null;

        if (! is_string($url) || trim($url) === '') {
            throw InvalidSetupCode::missing('url');
        }

        if (! is_string($token) || trim($token) === '') {
            throw InvalidSetupCode::missing('token');
        }

        $url = trim($url);
        $token = trim($token);

        return new self(self::normalizeUrl($url), $token);
    }

    /** Parse without throwing, for callers that treat a bad scan as "keep scanning". */
    public static function tryParse(#[SensitiveParameter] string $payload): ?self
    {
        try {
            return self::parse($payload);
        } catch (InvalidSetupCode) {
            return null;
        }
    }

    public static function looksLikeSetupCode(string $payload): bool
    {
        return str_starts_with(mb_strtolower(trim($payload)), self::URI);
    }

    /**
     * Reject anything that is not an absolute http(s) address with a host, and
     * drop a trailing slash so the same server never yields two base URLs.
     *
     * @throws InvalidSetupCode
     */
    public static function normalizeUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw InvalidSetupCode::url($url);
        }

        if (! in_array(mb_strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw InvalidSetupCode::url($url);
        }

        return $url;
    }

    /** The host and port an operator recognises, without the scheme. */
    public function host(): string
    {
        $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);
        $port = parse_url($this->baseUrl, PHP_URL_PORT);

        return is_int($port) ? $host.':'.$port : $host;
    }

    /** Rebuild the payload, for generating a pairing code rather than reading one. */
    public function toUri(): string
    {
        return self::URI.'?'.http_build_query(['url' => $this->baseUrl, 'token' => $this->token]);
    }

    /**
     * @return array{url: string, token: string}
     */
    public function toArray(): array
    {
        return ['url' => $this->baseUrl, 'token' => $this->token];
    }

    /** The token is deliberately left out, so logging a code cannot leak it. */
    public function __toString(): string
    {
        return self::URI.'?url='.$this->baseUrl.'&token=[redacted]';
    }
}
