<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache;

use FOS\HttpCache\ProxyClient\Invalidation\ClearCapable;
use FOS\HttpCache\ProxyClient\Invalidation\PurgeCapable;
use FOS\HttpCache\ProxyClient\Invalidation\TagCapable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Rias\CraftStaticCache\Jobs\InvalidateStaticCache;

/**
 * The `static-cache` HTTP cache client, so the static cache can be purged through `HttpCache::invalidator()`
 * and combined with a CDN in a `MultiplexerClient`.
 *
 * Like other FOSHttpCache clients, it queues invalidations until {@see flush()}.
 */
class StaticCacheProxyClient implements ClearCapable, PurgeCapable, TagCapable
{
    /** @var list<InvalidateStaticCache> */
    private array $queue = [];

    public function __construct(
        private readonly Invalidator $invalidator,
    ) {}

    public function invalidateTags(array $tags): static
    {
        $this->queue[] = new InvalidateStaticCache(tags: array_values(array_map(strval(...), $tags)));

        return $this;
    }

    public function purge(string $url, array $headers = []): static
    {
        $this->queue[] = new InvalidateStaticCache(url: $url);

        return $this;
    }

    public function clear(): static
    {
        $this->queue[] = new InvalidateStaticCache(all: true);

        return $this;
    }

    /**
     * Invalidations that time out waiting for the cache lock are retried on the queue.
     *
     * @return int The number of cached entries cleared.
     */
    public function flush(): int
    {
        $queue = $this->queue;
        $this->queue = [];

        $cleared = 0;

        foreach ($queue as $invalidation) {
            try {
                $cleared += $invalidation->handle($this->invalidator);
            } catch (LockTimeoutException) {
                dispatch($invalidation);
            }
        }

        return $cleared;
    }
}
