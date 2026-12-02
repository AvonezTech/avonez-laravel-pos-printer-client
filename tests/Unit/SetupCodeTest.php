<?php

declare(strict_types=1);

use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\InvalidSetupCode;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Support\SetupCode;

it('parses the pairing payload a print server shows', function () {
    $code = SetupCode::parse('posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=66JmhOEuITPlOzBtiaFoRlyjAeeXlSBjOHFyIyo6');

    expect($code->baseUrl)->toBe('http://192.168.1.92:9123')
        ->and($code->token)->toBe('66JmhOEuITPlOzBtiaFoRlyjAeeXlSBjOHFyIyo6')
        ->and($code->host())->toBe('192.168.1.92:9123');
});

it('ignores surrounding whitespace from a scan or a paste', function () {
    $code = SetupCode::parse("  posprint://setup?url=http%3A%2F%2F10.0.0.5%3A9123&token=abc \n");

    expect($code->baseUrl)->toBe('http://10.0.0.5:9123');
});

it('drops a trailing slash so one server yields one base url', function () {
    $code = SetupCode::parse('posprint://setup?url=http%3A%2F%2F10.0.0.5%3A9123%2F&token=abc');

    expect($code->baseUrl)->toBe('http://10.0.0.5:9123');
});

it('accepts a hostname and https', function () {
    $code = SetupCode::parse('posprint://setup?url=https%3A%2F%2Fprinter.local&token=abc');

    expect($code->baseUrl)->toBe('https://printer.local')
        ->and($code->host())->toBe('printer.local');
});

it('rejects a payload that is not a pairing code', function () {
    SetupCode::parse('https://example.com/not-a-printer');
})->throws(InvalidSetupCode::class, 'posprint://setup');

it('rejects a pairing code with no query at all', function () {
    SetupCode::parse('posprint://setup');
})->throws(InvalidSetupCode::class, 'url');

it('rejects a pairing code with no token', function () {
    SetupCode::parse('posprint://setup?url=http%3A%2F%2F10.0.0.5%3A9123');
})->throws(InvalidSetupCode::class, 'token');

it('rejects a pairing code with no url', function () {
    SetupCode::parse('posprint://setup?token=abc');
})->throws(InvalidSetupCode::class, 'url');

it('rejects a url that is not http or https', function () {
    SetupCode::parse('posprint://setup?url=file%3A%2F%2F%2Fetc%2Fpasswd&token=abc');
})->throws(InvalidSetupCode::class);

it('rejects a url with no host', function () {
    SetupCode::parse('posprint://setup?url=9123&token=abc');
})->throws(InvalidSetupCode::class);

it('returns null instead of throwing when asked to try', function () {
    expect(SetupCode::tryParse('nonsense'))->toBeNull()
        ->and(SetupCode::tryParse('posprint://setup?url=http%3A%2F%2F10.0.0.5%3A9123&token=abc'))
        ->toBeInstanceOf(SetupCode::class);
});

it('recognises a pairing code without parsing it', function () {
    expect(SetupCode::looksLikeSetupCode('POSPRINT://SETUP?url=x'))->toBeTrue()
        ->and(SetupCode::looksLikeSetupCode('https://example.com'))->toBeFalse();
});

it('rebuilds the payload it was read from', function () {
    $payload = 'posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&token=abc123';

    expect(SetupCode::parse($payload)->toUri())->toBe($payload);
});

it('keeps the token out of its string form so logging cannot leak it', function () {
    $code = new SetupCode('http://10.0.0.5:9123', 'super-secret-token');

    expect((string) $code)->not->toContain('super-secret-token')
        ->and((string) $code)->toContain('[redacted]');
});
