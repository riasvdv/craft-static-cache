<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Rias\CraftStaticCache\Invalidator;

/**
 * An invalidation queued by the `static-cache` HTTP cache client. The client runs it right away and only queues it
 * when it times out waiting for the cache lock, so a busy lock delays the invalidation instead of losing it.
 */
class InvalidateStaticCache implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120];

    /**
     * @param  list<string>  $tags  Tags to clear, for a tag invalidation.
     * @param  string|null  $url  The URL to clear, for a purge.
     */
    public function __construct(
        public array $tags = [],
        public ?string $url = null,
        public bool $all = false,
    ) {}

    /**
     * @return int The number of cached entries cleared.
     */
    public function handle(Invalidator $invalidator): int
    {
        return match (true) {
            $this->all => $invalidator->clearAll(),
            $this->url !== null => $invalidator->clearUrl($this->url),
            default => $invalidator->clearTags($this->tags),
        };
    }
}
