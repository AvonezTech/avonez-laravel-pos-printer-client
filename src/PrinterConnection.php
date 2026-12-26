<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\HealthStatus;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\JobPage;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LabelFormat;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LayoutDefinition;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\Media;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrinterInfo;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\PrintJob;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\ReceiptResult;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\TemplateDefinition;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Enums\PrinterType;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PrinterRequestFailed;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Exceptions\PrinterUnreachable;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Every call the print server answers, against one server.
 *
 * Built around one base URL and one token, because a deployment has a print
 * server per counter and each issues its own token. Resolve one from the
 * manager rather than constructing it: AvonezPosPrinterClient::for($device).
 *
 * Reachability is the thing to keep in mind. The print server listens on its
 * own local network, so this class works from a machine on that network — a
 * till, an on-premise app, a local queue worker — and raises PrinterUnreachable
 * from anywhere else. That is why the browser client exists; this one is for
 * server-side work such as health checks, pairing verification and syncing the
 * printer list.
 */
class PrinterConnection
{
    /**
     * @param  int  $timeout  Seconds to wait for the whole request.
     * @param  int  $connectTimeout  Seconds to wait for the connection itself.
     */
    public function __construct(
        public readonly string $baseUrl,
        #[SensitiveParameter]
        protected readonly ?string $token = null,
        protected readonly string $apiPrefix = '/api',
        protected readonly int $timeout = 10,
        protected readonly int $connectTimeout = 3,
        protected readonly int $retries = 0,
        protected readonly int $retryDelay = 100,
    ) {}

    /**
     * Is the server up and answering?
     *
     * Never throws for an unreachable server: the caller is asking exactly that
     * question, and off-network is the normal answer rather than a fault.
     */
    public function health(?string $endpoint = null): HealthStatus
    {
        $endpoint ??= $this->apiPrefix.'/health';

        try {
            $response = $this->request(authenticated: false)->get($endpoint);
        } catch (ConnectionException) {
            return HealthStatus::unreachable();
        }

        if ($response->failed()) {
            return new HealthStatus(ok: false, status: 'http_'.$response->status());
        }

        return HealthStatus::fromArray($this->payload($response));
    }

    /** True when the server is up and the token it holds matches ours. */
    public function verify(): bool
    {
        if (! $this->health()->ok) {
            return false;
        }

        try {
            $this->printers();
        } catch (PrinterRequestFailed|PrinterUnreachable) {
            return false;
        }

        return true;
    }

    /**
     * The enabled printers, ordered by name.
     *
     * @return list<PrinterInfo>
     */
    public function printers(): array
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get($this->url('/printers')), 'Listing printers');

        /** @var list<PrinterInfo> $printers */
        $printers = array_values(array_map(
            PrinterInfo::fromArray(...),
            array_filter($this->list($response), is_array(...)),
        ));

        return $printers;
    }

    /**
     * The label sheet formats configured on the server, for printing a grid of
     * labels on a laser printer.
     *
     * Pass one's id as Media::labelSheet(), or the format itself, when printing
     * a sheet-label layout such as a4/labels.
     *
     * @return list<LabelFormat>
     */
    public function labelFormats(): array
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->get($this->url('/label-formats')),
            'Listing label formats',
        );

        $payload = $this->payload($response);
        $formats = is_array($payload['formats'] ?? null) ? $payload['formats'] : [];

        /** @var list<LabelFormat> $definitions */
        $definitions = array_values(array_map(
            LabelFormat::fromArray(...),
            array_filter($formats, is_array(...)),
        ));

        return $definitions;
    }

    /** One configured label sheet format, or null when the server has no such id. */
    public function labelFormat(string $id): ?LabelFormat
    {
        foreach ($this->labelFormats() as $format) {
            if ($format->id === $id) {
                return $format;
            }
        }

        return null;
    }

    /**
     * The server's recorded jobs, newest first.
     *
     * @param  array{printer?: int|string, status?: string, since?: DateTimeInterface|string, page?: int, per_page?: int}  $filters
     * @return Collection<int, PrintJob>
     */
    public function jobs(array $filters = []): Collection
    {
        return $this->jobPage($filters)->jobs;
    }

    /**
     * One page of the recorded jobs, with the totals the server reports — what
     * a screen paging through a day's prints needs.
     *
     * @param  array{printer?: int|string, status?: string, since?: DateTimeInterface|string, page?: int, per_page?: int}  $filters
     */
    public function jobPage(array $filters = []): JobPage
    {
        $query = array_filter(Arr::only($filters, ['printer', 'status', 'since', 'page', 'per_page']), static fn (mixed $value): bool => $value !== null && $value !== '');

        if (($query['since'] ?? null) instanceof DateTimeInterface) {
            $query['since'] = CarbonImmutable::instance($query['since'])->utc()->format('Y-m-d\TH:i:s\Z');
        }

        $response = $this->send(
            fn (PendingRequest $request): Response => $request->get($this->url('/jobs'), $query),
            'Listing jobs',
        );

        return JobPage::fromArray($this->payload($response));
    }

    /** One recorded job, including its status and any error. */
    public function job(int $id): PrintJob
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->get($this->url('/jobs/'.$id)),
            sprintf('Fetching job %d', $id),
        );

        return PrintJob::fromArray($this->payload($response));
    }

    /**
     * Print an uploaded PDF or image.
     *
     * @param  UploadedFile|string  $file  An uploaded file, or a path on disk.
     *
     * @throws PrinterRequestFailed when the job is refused or the printer fails,
     *                              in which case the recorded job is on the exception.
     */
    public function print(UploadedFile|string $file, ?string $printer = null, PrinterType|string|null $type = null, int $copies = 1): PrintJob
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $this->attach($request, $file)
                ->post($this->url('/print'), array_filter([
                    'printer' => $printer,
                    'type' => $this->typeValue($type),
                    'copies' => $copies,
                ], static fn (mixed $value): bool => $value !== null)),
            'Printing the file',
        );

        return PrintJob::fromArray($this->payload($response));
    }

    /**
     * Every registered layout with its page size and accepted attributes.
     *
     * Only the layouts that can actually print: a layout an operator has turned
     * off under Layouts on the till is withheld from this list, and every
     * template endpoint refuses a job for it. So a picker built from this list
     * is a shorter list on a server where one has been withdrawn, which is the
     * intended behaviour rather than a layout that has gone missing. Read
     * layouts() to see them all, turned-off ones included.
     *
     * Never cached, unlike template(): the list is what is printable now.
     *
     * @return list<TemplateDefinition>
     */
    public function templates(): array
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get($this->url('/templates')), 'Listing templates');

        $payload = $this->payload($response);
        $templates = is_array($payload['templates'] ?? null) ? $payload['templates'] : [];

        /** @var list<TemplateDefinition> $definitions */
        $definitions = array_values(array_map(
            TemplateDefinition::fromArray(...),
            array_filter($templates, is_array(...)),
        ));

        return $definitions;
    }

    /** One layout, with the attributes it accepts and their defaults. */
    public function template(string $key): TemplateDefinition
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->get($this->templateUrl($key)),
            sprintf('Describing template "%s"', $key),
        );

        return TemplateDefinition::fromArray($this->payload($response));
    }

    /**
     * One layout's definition, cached per print server for the configured TTL.
     *
     * The cache key holds the server's address and the template, never the token.
     *
     * A layout is stored data on the print server and an operator can correct
     * one while it is running, so this cache may lag by up to its TTL. What a
     * stale definition can get wrong is narrow, because the server will not
     * accept a replacement that drops an attribute or starts requiring one: it
     * can only be missing attributes added since the cache was filled, which
     * guardAttributes() re-reads once before it refuses. Call forgetTemplate()
     * when the application knows a layout changed.
     */
    public function cachedTemplate(string $key, bool $refresh = false): TemplateDefinition
    {
        $ttl = (int) config('avonez-laravel-pos-printer-client.templates.cache_ttl', 300);

        if ($ttl <= 0) {
            return $this->template($key);
        }

        $cacheKey = $this->templateCacheKey($key);

        if (! $refresh) {
            $cached = Cache::get($cacheKey);

            if (is_array($cached)) {
                return TemplateDefinition::fromArray($cached);
            }
        }

        $definition = $this->template($key);

        Cache::put($cacheKey, $definition->toArray(), $ttl);
        $this->rememberTemplateKey($key);

        return $definition;
    }

    /**
     * Forget one cached layout definition for this print server, or all of them.
     *
     * For an application that knows a layout was corrected — it saved the
     * definition itself, or an operator told it so — rather than one waiting
     * out templates.cache_ttl. templates() is uncached, so only the per-layout
     * definitions read by template() and the attribute guard are dropped here.
     */
    public function forgetTemplate(?string $key = null): void
    {
        $keys = $key === null ? $this->cachedTemplateKeys() : [$key];

        foreach ($keys as $cached) {
            Cache::forget($this->templateCacheKey($cached));
        }

        $this->storeTemplateKeys($key === null ? [] : array_values(array_diff($this->cachedTemplateKeys(), [$key])));
    }

    /**
     * A layout as raw PDF bytes.
     *
     * Drawn on the layout's own default paper unless $media says otherwise:
     * nothing names a printer here, so there is none to take the page from.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Media|null  $media  Paper for this job only.
     */
    public function templatePdf(string $key, array $attributes = [], ?Media $media = null): string
    {
        $this->guardAttributes($key, $attributes);

        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post(
                $this->templateUrl($key, '/pdf'),
                $this->body(['attributes' => $attributes, 'media' => $media]),
            ),
            sprintf('Rendering template "%s" as PDF', $key),
        );

        return $response->body();
    }

    /**
     * A layout as plain text, the print server's legacy receipt form.
     *
     * Only POS layouts have one: a sheet or label layout is refused, because
     * neither has a text form to send to a thermal printer.
     *
     * @param  array<string, mixed>  $attributes
     * @param  int|null  $columns  Characters per line, 24 to 96.
     * @param  Media|null  $media  Paper for this job only.
     */
    public function templateReceipt(
        string $key,
        array $attributes = [],
        ?string $printer = null,
        ?int $columns = null,
        ?Media $media = null,
    ): ReceiptResult {
        $this->guardAttributes($key, $attributes);

        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post($this->templateUrl($key, '/receipt'), $this->body([
                'attributes' => $attributes,
                'printer' => $printer,
                'columns' => $columns,
                'media' => $media,
            ])),
            sprintf('Rendering template "%s" as text', $key),
        );

        return ReceiptResult::fromArray($this->payload($response));
    }

    /**
     * Draw a layout and send it to a printer.
     *
     * @param  array<string, mixed>  $attributes  Only keys the template declares.
     * @param  Media|null  $media  Paper for this job only, overriding the printer's.
     *
     * @throws PrinterRequestFailed for an unknown template, an undeclared
     *                              attribute, a template that cannot reach the
     *                              chosen printer, or a printer that failed.
     */
    public function templatePrint(
        string $key,
        array $attributes = [],
        ?string $printer = null,
        PrinterType|string|null $type = null,
        int $copies = 1,
        ?Media $media = null,
    ): PrintJob {
        $this->guardAttributes($key, $attributes);

        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post($this->templateUrl($key, '/print'), $this->body([
                'attributes' => $attributes,
                'printer' => $printer,
                'type' => $this->typeValue($type),
                'copies' => $copies,
                'media' => $media,
            ])),
            sprintf('Printing template "%s"', $key),
        );

        return PrintJob::fromArray($this->payload($response));
    }

    /**
     * Refuse undeclared attributes here rather than as a 422 from the far end.
     *
     * Only a definition that was read can judge: if the server cannot describe
     * the template (unknown key, say), the real request reports that itself.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws PrinterRequestFailed
     */
    protected function guardAttributes(string $key, array $attributes): void
    {
        if ($attributes === [] || ! config('avonez-laravel-pos-printer-client.templates.validate', true)) {
            return;
        }

        try {
            $definition = $this->cachedTemplate($key);
        } catch (PrinterRequestFailed) {
            return;
        }

        /** A reply that does not describe the template cannot be used to judge a payload. */
        if ($definition->key === '' || $definition->validate($attributes) === []) {
            return;
        }

        /** A cached definition may predate a server upgrade, so look once more before refusing. */
        try {
            $definition = $this->cachedTemplate($key, refresh: true);
        } catch (PrinterRequestFailed) {
            return;
        }

        $undeclared = $definition->validate($attributes);

        if ($definition->key !== '' && $undeclared !== []) {
            throw PrinterRequestFailed::undeclaredAttributes($key, $undeclared, $definition->attributeNames());
        }
    }

    /**
     * Every layout this print server holds, turned off and hidden ones
     * included, each with its origin, its switches and its whole definition.
     *
     * This is the management view. Read templates() instead to know what can be
     * printed and what attributes a job may carry.
     *
     * @return list<LayoutDefinition>
     */
    public function layouts(): array
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->get($this->url('/layouts')),
            'Listing layouts',
        );

        $payload = $this->payload($response);
        $layouts = is_array($payload['layouts'] ?? null) ? $payload['layouts'] : [];

        /** @var list<LayoutDefinition> $definitions */
        $definitions = array_values(array_map(
            LayoutDefinition::fromArray(...),
            array_filter($layouts, is_array(...)),
        ));

        return $definitions;
    }

    /** One layout and its whole definition — the thing to edit and send back. */
    public function layout(string $key): LayoutDefinition
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->get($this->layoutUrl($key)),
            sprintf('Reading layout "%s"', $key),
        );

        return LayoutDefinition::fromArray($this->payload($response));
    }

    /**
     * Create a layout, or replace one that shipped with the print server.
     *
     * The server decides whether a definition is acceptable, and says so in
     * words written for a person: a replacement may add attributes, relax a
     * requirement and redraw the document, but it may not drop an attribute its
     * callers send, start requiring one they do not send, or change the media
     * it is drawn on. Each of those comes back as a PrinterRequestFailed naming
     * what to put back. That rule is not repeated here: a second copy of it in
     * PHP would only drift from the server's.
     *
     * Saving does not touch the cached template definitions, which describe a
     * layout as a caller prints it: call forgetTemplate($key) afterwards where
     * the same application also prints that layout, rather than letting the
     * guard work from the definition as it was.
     *
     * @param  array<string, mixed>  $definition  The definition document.
     * @param  string|null  $key  The layout to replace; taken from the definition when omitted.
     *
     * @throws PrinterRequestFailed when the definition is refused.
     */
    public function saveLayout(array $definition, ?string $key = null): LayoutDefinition
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $key === null
                ? $request->post($this->url('/layouts'), ['definition' => $definition])
                : $request->put($this->layoutUrl($key), ['definition' => $definition]),
            $key === null ? 'Saving a layout' : sprintf('Saving layout "%s"', $key),
        );

        return LayoutDefinition::fromArray($this->payload($response));
    }

    /**
     * Delete a layout added here; on one that replaced a shipped layout, put
     * the shipped layout back.
     *
     * False for a shipped layout that was never replaced: there was nothing
     * saved here to remove, and the layout itself stays.
     */
    public function deleteLayout(string $key): bool
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->delete($this->layoutUrl($key)),
            sprintf('Deleting layout "%s"', $key),
        );

        return (bool) ($this->payload($response)['deleted'] ?? false);
    }

    /**
     * Turn a layout off or back on, or hide it from the desktop application's
     * own lists. A switch left null is left as it is.
     *
     * Turning one off withdraws it from templates() and makes every template
     * endpoint refuse a job for it, while keeping the layout readable and
     * editable. Hiding one is the desktop application's business: a hidden
     * layout is still listed here and still prints.
     */
    public function setLayoutState(string $key, ?bool $enabled = null, ?bool $hidden = null): LayoutDefinition
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post(
                $this->layoutUrl($key, '/state'),
                $this->body(['enabled' => $enabled, 'hidden' => $hidden]),
            ),
            sprintf('Setting the state of layout "%s"', $key),
        );

        return LayoutDefinition::fromArray($this->payload($response));
    }

    /**
     * A bundle of layouts, decoded rather than as bytes.
     *
     * $keys names exactly which layouts to take; otherwise $include is "saved"
     * for the ones added or replaced on this server, or "all" for every one it
     * holds. A bundle always carries a list, so an export of a single layout is
     * still a one-element list: write it as it came. The desktop application's
     * file dialogs filter on "*.print-layout.json".
     *
     * @param  list<string>|null  $keys
     * @return array<string, mixed>
     */
    public function exportLayouts(?array $keys = null, string $include = 'saved'): array
    {
        $query = $keys === null ? ['include' => $include] : ['keys' => implode(',', $keys)];

        $response = $this->send(
            fn (PendingRequest $request): Response => $request->get($this->url('/layouts/export'), $query),
            'Exporting layouts',
        );

        return $this->payload($response);
    }

    /**
     * What a bundle holds and what each layout in it would replace, saving none
     * of it.
     *
     * Per layout: whether the key is "known" here, whether it is "built_in",
     * what it "replaces" and whether it is already the "same". This is what a
     * read-then-choose-then-import screen reads; pass the chosen keys to
     * importLayouts().
     *
     * @param  array<string, mixed>  $bundle
     * @return list<array<string, mixed>>
     */
    public function inspectLayoutBundle(array $bundle): array
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post($this->url('/layouts/import').'?inspect=1', ['bundle' => $bundle]),
            'Inspecting a layout bundle',
        );

        $payload = $this->payload($response);
        $layouts = is_array($payload['layouts'] ?? null) ? $payload['layouts'] : [];

        /** @var list<array<string, mixed>> $entries */
        $entries = array_values(array_filter($layouts, is_array(...)));

        return $entries;
    }

    /**
     * Read a bundle back into this print server.
     *
     * $mode "merge" keeps the layouts already saved here and adds to them;
     * "replace" makes the bundle the whole of what this server has saved.
     * $keys takes only part of the bundle. One unusable layout refuses the
     * whole bundle, so an import never lands half done.
     *
     * @param  array<string, mixed>  $bundle
     * @param  list<string>|null  $keys
     * @return array<string, mixed>
     */
    public function importLayouts(array $bundle, string $mode = 'merge', ?array $keys = null): array
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post($this->url('/layouts/import'), $this->body([
                'bundle' => $bundle,
                'mode' => $mode,
                'keys' => $keys,
            ])),
            'Importing layouts',
        );

        return $this->payload($response);
    }

    /**
     * Forget every layout added or replaced on this print server, and turn them
     * all back on — the shipped set, as the application was installed.
     *
     * @return array<string, mixed>
     */
    public function resetLayouts(): array
    {
        $response = $this->send(
            fn (PendingRequest $request): Response => $request->post($this->url('/layouts/reset')),
            'Resetting layouts',
        );

        return $this->payload($response);
    }

    /** The pending request, for a call this class does not wrap. */
    public function request(bool $authenticated = true): PendingRequest
    {
        $request = Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout)
            ->acceptJson();

        if ($this->retries > 0) {
            $request = $request->retry($this->retries + 1, $this->retryDelay, throw: false);
        }

        return $authenticated && $this->token !== null && $this->token !== ''
            ? $request->withToken($this->token)
            : $request;
    }

    /**
     * Run a call, turning transport and HTTP failures into this package's
     * exceptions so callers never have to read status codes.
     *
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws PrinterUnreachable|PrinterRequestFailed
     */
    protected function send(callable $call, string $context): Response
    {
        try {
            $response = $call($this->request());
        } catch (ConnectionException $e) {
            throw PrinterUnreachable::at($this->baseUrl, $e);
        }

        if ($response->status() === 401) {
            throw PrinterRequestFailed::unauthenticated($context);
        }

        if ($response->failed()) {
            throw PrinterRequestFailed::fromResponse($response, $context);
        }

        return $response;
    }

    /**
     * The print endpoints take multipart/form-data, so a path is streamed from
     * disk and an uploaded file keeps its original name — the server records it
     * on the job.
     */
    protected function attach(PendingRequest $request, UploadedFile|string $file): PendingRequest
    {
        if ($file instanceof UploadedFile) {
            return $request->attach('file', $file->getContent(), $file->getClientOriginalName());
        }

        return $request->attach('file', fopen($file, 'r') ?: '', basename($file));
    }

    protected function url(string $path): string
    {
        return rtrim($this->apiPrefix, '/').'/'.ltrim($path, '/');
    }

    /**
     * A template key carries one slash, as in "pos/kot", and both halves belong
     * in the path rather than encoded into a single segment.
     */
    protected function templateUrl(string $key, string $suffix = ''): string
    {
        $segments = array_map(rawurlencode(...), explode('/', trim($key, '/')));

        $strict = $suffix !== '' && config('avonez-laravel-pos-printer-client.templates.strict', false) ? '?strict=1' : '';

        return $this->url('/templates/'.implode('/', $segments)).$suffix.$strict;
    }

    /**
     * A layout key carries one slash too, as in "pos/invoice", and the layout
     * endpoints take it as two path segments the same way the template ones do.
     */
    protected function layoutUrl(string $key, string $suffix = ''): string
    {
        $segments = array_map(rawurlencode(...), explode('/', trim($key, '/')));

        return $this->url('/layouts/'.implode('/', $segments)).$suffix;
    }

    /** Holds the server's address and the template, never the token. */
    protected function templateCacheKey(string $key): string
    {
        return 'avonez-pos-printer:template:'.$this->serverHash().':'.$key;
    }

    /**
     * The keys cached for this server, kept because the cache has no way to ask
     * for "everything under this prefix" and a tag needs a store that has them.
     */
    protected function templateIndexKey(): string
    {
        return 'avonez-pos-printer:template-keys:'.$this->serverHash();
    }

    protected function serverHash(): string
    {
        return hash('sha256', $this->baseUrl.'|'.$this->apiPrefix);
    }

    /**
     * @return list<string>
     */
    protected function cachedTemplateKeys(): array
    {
        $cached = Cache::get($this->templateIndexKey());

        /** @var list<string> $keys */
        $keys = is_array($cached) ? array_values(array_filter($cached, is_string(...))) : [];

        return $keys;
    }

    protected function rememberTemplateKey(string $key): void
    {
        $keys = $this->cachedTemplateKeys();

        if (! in_array($key, $keys, true)) {
            $this->storeTemplateKeys([...$keys, $key]);
        }
    }

    /**
     * The index outlives the definitions it names, which costs nothing: a key
     * it still holds after its definition has expired only means one extra
     * Cache::forget().
     *
     * @param  list<string>  $keys
     */
    protected function storeTemplateKeys(array $keys): void
    {
        $keys === []
            ? Cache::forget($this->templateIndexKey())
            : Cache::forever($this->templateIndexKey(), $keys);
    }

    protected function typeValue(PrinterType|string|null $type): ?string
    {
        return $type instanceof PrinterType ? $type->value : $type;
    }

    /**
     * A JSON body with the optional keys the caller left out dropped, so an
     * omitted media field keeps meaning "take it from the printer" rather than
     * "override it with nothing".
     *
     * "attributes" is kept even when empty: it is what these endpoints are for,
     * and an empty one asks for the layout's own defaults.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function body(array $values): array
    {
        $body = [];

        foreach ($values as $key => $value) {
            if ($value instanceof Media) {
                $media = $value->toArray();

                if ($media !== []) {
                    $body[$key] = $media;
                }

                continue;
            }

            if ($value === null || $value === '' || ($value === [] && $key !== 'attributes')) {
                continue;
            }

            $body[$key] = $value;
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(Response $response): array
    {
        $decoded = $response->json();

        /** @var array<string, mixed> $payload */
        $payload = is_array($decoded) ? $decoded : [];

        return $payload;
    }

    /**
     * @return array<int, mixed>
     */
    protected function list(Response $response): array
    {
        $decoded = $response->json();

        /** @var array<int, mixed> $payload */
        $payload = is_array($decoded) ? array_values($decoded) : [];

        return $payload;
    }
}
