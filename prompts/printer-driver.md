# Print server (printer driver) changes requested by the Laravel client

> Status: the driver now implements items 1–3 (jobs index, `local` in the pairing code, `required`/`item_keys` and `?strict=1`); the package consumes them from v1.0.2. Item 4 remains open.

Changes below need the print server API itself, not this package. The client already
works without them (see "Client behaviour today"); each one removes a workaround.

## 1. `GET /api/jobs` — list jobs

Today only `GET /api/jobs/{id}` exists (`GET /api/jobs` answers 404), so a caller can only
ask about a job whose id it already kept.

- Newest first, paginated (`?page=`, `?per_page=`, default 25, max 100).
- Filters: `printer` (id), `status` (`pending|printed|failed`), `since` (ISO 8601).
- Shape: `{"data": [<job as in GET /api/jobs/{id}>], "meta": {"page", "per_page", "total"}}`.
- Same bearer-token auth and error shape (`{"message": "..."}`) as the other endpoints.

Once it exists the client can add `PrinterConnection::jobs(array $filters = [])` and the JS
`jobs(filters)` returning `PrintJob` objects. Until then the package keeps its own log in
`avonez_pos_printer_jobs`, which also records the operator, something the server cannot know.

## 2. `local` parameter in the pairing code

Add an optional `local` parameter to the QR code / pairing URI, holding the address the
print server's *own host* should use for itself:

```
posprint://setup?url=http%3A%2F%2F192.168.1.92%3A9123&local=http%3A%2F%2Flocalhost%3A9123&token=...
```

- `url` stays the LAN address other terminals use; `local` is `http://localhost:<port>`
  on the same port the server listens on.
- The client already parses and stores it (`SetupCode::$localUrl`, device `browser_url`);
  codes without it keep working, and the client derives loopback aliases itself.
- This removes the guessing on HTTPS pages, where a plain-HTTP LAN address is blocked as
  mixed content and only loopback addresses are reachable.

## 3. Template definitions: say which attributes are required

`GET /api/templates/{template}` returns `attributes` (the defaults), which doubles as the
list of accepted keys. Please also return:

- `required`: list of attribute names the layout cannot print without. Omitted attributes
  currently fall back silently to the layout's demo values ("ACME Store, 123 Example
  Street"), so a dropped field produces a plausible but wrong receipt.
- `item_keys`: keys accepted on one entry of a line-item list (for example `items`), so
  callers need not infer them from the demo row.

The client reads both when present (`TemplateDefinition::requiredAttributeNames()` and
`itemKeys()`); `itemKeys()` falls back to the first row of the `items` default.

Optionally offer a strict mode (for example `?strict=1` on the print endpoints) that
rejects a request leaving a required attribute out, instead of substituting demo values.

## 4. HTTPS and CORS

Browsers on an HTTPS page can only reach the server over HTTPS or loopback. If the server
can optionally serve TLS (a configurable certificate, or a documented reverse-proxy
setup), the "print server behind HTTPS" topology in the README becomes practical for LAN
terminals. CORS must allow the `Authorization` header and `POST`/`OPTIONS` from the
application's origin, as it does today.

## Client behaviour today

- Mixed-content blocks are detected in the browser and reported as `isBlocked`.
- Undeclared attributes are refused client-side against the cached template definition.
- Jobs are logged locally; the server's job index is not required.
