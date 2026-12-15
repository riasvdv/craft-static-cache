<?php

declare(strict_types=1);

namespace Rias\CraftStaticCache\Data;

use Illuminate\Contracts\Cache\Lock;

/**
 * A render that {@see \Rias\CraftStaticCache\Http\Middleware\StoreStaticResponse} stores once its headers are final.
 */
readonly class PendingResponse
{
    public function __construct(
        public CacheContext $context,
        public string $version,
        public Lock $lock,
    ) {}
}
