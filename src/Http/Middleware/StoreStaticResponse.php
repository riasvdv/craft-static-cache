<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheability;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Rias\CraftStaticCache\Data\PendingResponse;
use Rias\CraftStaticCache\Http\StaticCacheProfile;
use Rias\CraftStaticCache\Stores\StaticCacheStore;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stores the renders {@see CacheStaticResponse} started, and releases their locks.
 *
 * Global middleware, so it sees the final response: after queued headers, the session and Craft's cache
 * restrictions have all changed it.
 */
readonly class StoreStaticResponse
{
    public function __construct(
        private StaticCacheProfile $profile,
        private StaticCacheStore $store,
        private ResponseCacheability $cacheability,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        try {
            $response = $next($request);
            $pending = $request->attributes->get(PendingResponse::class);

            if (
                $pending instanceof PendingResponse
                && $response instanceof Response
                && $this->profile->isResponseCacheable($request, $response)
            ) {
                $this->store($response, $pending);
            }

            return $response;
        } finally {
            $pending = $request->attributes->get(PendingResponse::class);

            if ($pending instanceof PendingResponse) {
                $request->attributes->remove(PendingResponse::class);
                $pending->lock->release();
            }
        }
    }

    private function store(Response $response, PendingResponse $pending): void
    {
        $tags = array_values(array_unique(['static-cache', ...$this->cacheability->getTags()]));

        try {
            if ($this->store->put($pending->context, $response, $tags, $this->ttl($response), $pending->version)) {
                $response->headers->set('X-Static-Cache', 'MISS');
            }
        } catch (LockTimeoutException) {
            // Keep the rendered response when invalidation holds the mutation lock.
        }
    }

    /**
     * The shorter of the response's own lifetime and the time until its earliest element expiry, or null to keep
     * it until it's invalidated.
     */
    private function ttl(Response $response): ?int
    {
        $expiresAt = $this->cacheability->getExpiryDate()?->getTimestamp();
        $ttls = array_filter(
            [$response->getMaxAge(), $expiresAt !== null ? max(0, $expiresAt - now()->getTimestamp()) : null],
            is_int(...),
        );

        return $ttls === [] ? null : min($ttls);
    }
}
