<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient;

use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\HealthStatus;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\JobPage;
use AvonezPosPrinterClient\AvonezPosPrinterClient\Data\LabelFormat;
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
     */
    public function cachedTemplate(string $key, bool $refresh = false): TemplateDefinition
    {
        $ttl = (int) config('avonez-laravel-pos-printer-client.templates.cache_ttl', 3600);

        if ($ttl <= 0) {
            return $this->template($key);
        }

        $cacheKey = 'avonez-pos-printer:template:'.hash('sha256', $this->baseUrl.'|'.$this->apiPrefix).':'.$key;

        if (! $refresh) {
            $cached = Cache::get($cacheKey);

            if (is_array($cached)) {
                return TemplateDefinition::fromArray($cached);
            }
        }

        $definition = $this->template($key);

        Cache::put($cacheKey, $definition->toArray(), $ttl);

        return $definition;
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
