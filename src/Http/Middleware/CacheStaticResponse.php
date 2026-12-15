<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Rias\CraftStaticCache\CacheContextFactory;
use Rias\CraftStaticCache\CacheState;
use Rias\CraftStaticCache\Configuration;
use Rias\CraftStaticCache\Data\PendingResponse;
use Rias\CraftStaticCache\Http\StaticCacheProfile;
use Rias\CraftStaticCache\Stores\StaticCacheStore;

/**
 * Serves cached pages and starts the renders {@see StoreStaticResponse} stores.
 *
 * It runs in the `craft.web` group, after the session starts, so it can skip signed-in users and restore each
 * visitor's CSRF token on a hit.
 */
readonly class CacheStaticResponse
{
    public function __construct(
        private Configuration $config,
        private StaticCacheProfile $profile,
        private CacheContextFactory $cacheContext,
        private StaticCacheStore $store,
        private CacheState $state,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (! $this->config->enabled() || ! $this->profile->isRequestCacheable($request)) {
            return $next($request);
        }

        $context = $this->cacheContext->make($request);

        try {
            $cached = $this->store->get($context);
        } catch (LockTimeoutException) {
            return $next($request);
        }

        if ($cached) {
            return $cached;
        }

        if ($request->isMethod('HEAD')) {
            return $next($request);
        }

        $cacheStore = Cache::store($this->config->lockStore())->getStore();

        if (! $cacheStore instanceof LockProvider) {
            return $next($request);
        }

        $lock = $cacheStore->lock("static-cache:{$context->key}", 30);

        try {
            $lock->block($this->config->lockWaitSeconds());
        } catch (LockTimeoutException) {
            return $next($request);
        }

        try {
            $cached = $this->store->get($context);
            $version = $cached ? null : $this->state->version();
        } catch (LockTimeoutException) {
            $cached = $version = null;
        }

        if ($cached || $version === null) {
            $lock->release();

            return $cached ?: $next($request);
        }

        // StoreStaticResponse stores the render once its headers are final, and releases the lock.
        $request->attributes->set(PendingResponse::class, new PendingResponse($context, $version, $lock));

        return $next($request);
    }
}
