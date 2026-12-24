<?php

declare(strict_types=1);

namespace AvonezPosPrinterClient\AvonezPosPrinterClient\Data;

use Countable;
use Illuminate\Support\Collection;
use IteratorAggregate;
use Traversable;

/**
 * One page of the print server's job list, with the counts it reports.
 *
 * GET /api/jobs answers {"data": [...], "meta": {...}}. The jobs alone are
 * enough for "show me the last few prints"; the counts are what a screen paging
 * through a day's jobs needs, so they are kept rather than dropped.
 *
 * @implements IteratorAggregate<int, PrintJob>
 */
final readonly class JobPage implements Countable, IteratorAggregate
{
    /**
     * @param  Collection<int, PrintJob>  $jobs
     */
    public function __construct(
        public Collection $jobs,
        public int $page = 1,
        public int $perPage = 25,
        public int $total = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload): self
    {
        $rows = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];

        /** @var Collection<int, PrintJob> $jobs */
        $jobs = collect($rows)
            ->filter(static fn (mixed $row): bool => is_array($row))
            ->map(static fn (array $row): PrintJob => PrintJob::fromArray($row))
            ->values();

        return new self(
            jobs: $jobs,
            page: max(1, (int) ($meta['page'] ?? 1)),
            perPage: max(1, (int) ($meta['per_page'] ?? ($jobs->count() ?: 25))),
            total: (int) ($meta['total'] ?? $jobs->count()),
        );
    }

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function hasMorePages(): bool
    {
        return $this->page < $this->lastPage();
    }

    /** The page number to ask for next, or null on the last one. */
    public function nextPage(): ?int
    {
        return $this->hasMorePages() ? $this->page + 1 : null;
    }

    public function isEmpty(): bool
    {
        return $this->jobs->isEmpty();
    }

    public function count(): int
    {
        return $this->jobs->count();
    }

    public function getIterator(): Traversable
    {
        return $this->jobs->getIterator();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'data' => $this->jobs->map(static fn (PrintJob $job): array => $job->toArray())->all(),
            'meta' => ['page' => $this->page, 'per_page' => $this->perPage, 'total' => $this->total],
        ];
    }
}
