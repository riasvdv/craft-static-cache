<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\HttpCache\Facades\HttpCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Rias\CraftStaticCache\Invalidator;
use Rias\CraftStaticCache\Jobs\InvalidateStaticCache;
use Rias\CraftStaticCache\Repositories\CacheEntryRepository;
use Rias\CraftStaticCache\StaticCache;

use function CraftCms\Cms\renderString;

beforeEach(function () {
    config()->set('craft.static-cache.enabled', true);
    config()->set('craft.static-cache.publish', true);
    config()->set('craft.static-cache.disk.path', storage_path('framework/testing/response-cache-'.getmypid()));
});

afterEach(function () {
    File::deleteDirectory(config('craft.static-cache.disk.path'));
});

it('serves complete GET responses after a first HEAD request', function () {
    Route::middleware(
        'craft.web',
    )->withLazySession()->get('response-head', fn () => response('<html>complete</html>', headers: [
        'Cache-Control' => 'public',
    ]));

    $this->head('/response-head')->assertOk();
    expect(app(CacheEntryRepository::class)->count())->toBe(0);

    $this->get('/response-head')->assertHeader('X-Static-Cache', 'MISS')->assertSee('complete');
    $this->get('/response-head')->assertHeader('X-Static-Cache', 'HIT')->assertSee('complete');
    $this->head('/response-head')->assertHeader('X-Static-Cache', 'HIT')->assertContent('');
    $this->get('/response-head')->assertSee('complete');
});

it('reads responses back from a cache store resolved before the plugin registered', function () {
    config()->set('craft.static-cache.store', 'file');
    // Craft has registered TagDependency, but the plugin hasn't registered CachedResponse yet.
    config()->set('cache.serializable_classes', [TagDependency::class]);

    Cache::forgetDriver('file');
    Cache::store('file')->flush();

    StaticCache::getInstance()->register();

    Route::middleware(
        'craft.web',
    )->withLazySession()->get('response-early-store', fn () => response('<html>early</html>', headers: [
        'Cache-Control' => 'public',
    ]));

    $this->get('/response-early-store')->assertHeader('X-Static-Cache', 'MISS');
    $this->get('/response-early-store')->assertHeader('X-Static-Cache', 'HIT')->assertSee('early');

    Cache::store('file')->flush();
});

it('preserves end-to-end security headers without replaying connection headers', function () {
    Route::middleware(
        'craft.web',
    )->withLazySession()->get('response-headers', fn () => response('<html>secure</html>', headers: [
        'Cache-Control' => 'public',
        'Content-Security-Policy' => "default-src 'none'",
        'X-Content-Type-Options' => 'nosniff',
        'Connection' => 'X-Transient',
        'X-Transient' => 'connection-specific',
    ]));

    $this->get('/response-headers')->assertHeader('X-Static-Cache', 'MISS');
    $this
        ->get('/response-headers')
        ->assertHeader('X-Static-Cache', 'HIT')
        ->assertHeader('Content-Security-Policy', "default-src 'none'")
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderMissing('Connection')
        ->assertHeaderMissing('X-Transient');
});

it('does not share responses forbidden by cache-control', function (string $policy) {
    $renders = 0;
    Route::middleware('craft.web')->withLazySession()->get('response-private', function () use (&$renders, $policy) {
        return response('<html>visitor '.++$renders.'</html>', headers: ['Cache-Control' => $policy]);
    });

    $this->get('/response-private')->assertSee('visitor 1')->assertHeaderMissing('X-Static-Cache');
    $this->get('/response-private')->assertSee('visitor 2')->assertHeaderMissing('X-Static-Cache');
    expect(app(CacheEntryRepository::class)->count())->toBe(0);
})->with(['private', 'public, no-store', 'public, no-cache']);

it('expires at the collected Craft deadline without publishing a timeless file', function () {
    $renders = 0;
    $expiring = false;
    Route::middleware(['craft', 'craft.web'])->withLazySession()->get('response-expiry', function () use (
        &$renders,
        &$expiring,
    ) {
        if ($expiring) {
            CacheDependencyCollector::addExpiryDate(now()->addSeconds(60));
            CacheDependencyCollector::addExpiryDate(now()->addSeconds(10));
            CacheDependencyCollector::addExpiryDate(now()->addSeconds(90));
        }

        return response('<html>version '.++$renders.'</html>', headers: ['Cache-Control' => 'public']);
    });

    $this->get('/response-expiry')->assertHeader('X-Static-Cache', 'MISS')->assertSee('version 1');
    $oldFile = app(CacheEntryRepository::class)->all()->first()->filePath;
    expect(is_file($oldFile))->toBeTrue();

    Cache::flush();
    $expiring = true;
    $this->get('/response-expiry')->assertHeader('X-Static-Cache', 'MISS')->assertSee('version 2');
    $this->travel(9)->seconds();
    $this->get('/response-expiry')->assertHeader('X-Static-Cache', 'HIT')->assertSee('version 2');
    $this->travel(1)->seconds();
    $this->get('/response-expiry')->assertHeader('X-Static-Cache', 'MISS')->assertSee('version 3');

    expect(app(CacheEntryRepository::class)->all()->first()->filePath)->toBeNull();
    expect(is_file($oldFile))->toBeFalse();
    expect(File::allFiles(config('craft.static-cache.disk.path')))->toBeEmpty();
});

it('does not store pages that contain the visitors CSRF token', function () {
    Route::middleware('craft.web')->withLazySession()->get('response-csrf', fn () => response(
        '<html><input name="_token" value="'.csrf_token().'"></html>',
        headers: ['Cache-Control' => 'public'],
    ));

    $this
        ->withSession(['_token' => str_repeat('a', 40)])
        ->get('/response-csrf')
        ->assertHeaderMissing('X-Static-Cache')
        ->assertSee(str_repeat('a', 40));
    $this
        ->withSession(['_token' => str_repeat('b', 40)])
        ->get('/response-csrf')
        ->assertHeaderMissing('X-Static-Cache')
        ->assertSee(str_repeat('b', 40));

    expect(app(CacheEntryRepository::class)->count())->toBe(0);
    expect(File::exists(config('craft.static-cache.disk.path')))->toBeFalse();
});

it('does not cache a render invalidated before its dependencies are registered', function () {
    $invalidate = true;
    $content = 'old content';

    Route::middleware(['craft', 'craft.web'])->withLazySession()->get('response-race', function () use (
        &$invalidate,
        &$content,
    ) {
        CacheDependencyCollector::addTags(['response-race-entry']);
        $response = response('<html>'.$content.'</html>', headers: ['Cache-Control' => 'public']);

        if ($invalidate) {
            app(Invalidator::class)->clearTags(['response-race-entry']);
        }

        return $response;
    });

    $this->get('/response-race')->assertSee('old content');
    expect(app(CacheEntryRepository::class)->count())->toBe(0);
    expect(File::exists(config('craft.static-cache.disk.path')))->toBeFalse();

    $invalidate = false;
    $content = 'updated content';
    $this->get('/response-race')->assertHeader('X-Static-Cache', 'MISS')->assertSee('updated content');
    $this->get('/response-race')->assertHeader('X-Static-Cache', 'HIT')->assertSee('updated content');
});

it('stores tags collected from PHP and cached Twig blocks', function () {
    Route::middleware(['craft', 'craft.web'])->withLazySession()->get('response-tagged', function () {
        CacheDependencyCollector::addTags(['element::response-tagged', 'from-php']);

        return response(
            renderString(
                "{% cache globally using key 'response-tagged' %}{% do CacheDependencyCollector.addTags(['from-twig']) %}{% endcache %}<html>tagged</html>",
            ),
            headers: ['Cache-Control' => 'public'],
        );
    });

    // The second render takes `from-twig` from the template cache.
    foreach ([1, 2] as $render) {
        $this->get('/response-tagged')->assertHeader('X-Static-Cache', 'MISS');

        expect(app(CacheEntryRepository::class)->all()->first()->tags)
            ->toContain('static-cache', 'element::response-tagged', 'from-php', 'from-twig');

        app(Invalidator::class)->clearTags(['from-twig']);

        expect(app(CacheEntryRepository::class)->count())->toBe(0);
    }
});

it('purges entries through the static-cache HTTP cache client', function () {
    foreach (['nav', 'footer'] as $tag) {
        Route::middleware(['craft', 'craft.web'])->withLazySession()->get("response-{$tag}", function () use ($tag) {
            CacheDependencyCollector::addTags([$tag]);

            return response("<html>{$tag}</html>", headers: ['Cache-Control' => 'public']);
        });
    }

    $warm = function (): void {
        foreach (['/response-nav', '/response-footer'] as $uri) {
            $this->get($uri);
        }
    };

    $warm();
    $this->get('/response-nav')->assertHeader('X-Static-Cache', 'HIT');

    expect(HttpCache::invalidator('static-cache')->invalidateTags(['nav'])->flush())->toBe(1);
    $this->get('/response-nav')->assertHeader('X-Static-Cache', 'MISS');
    $this->get('/response-footer')->assertHeader('X-Static-Cache', 'HIT');

    expect(HttpCache::invalidator('static-cache')->invalidatePath('https://localhost/response-footer')->flush())
        ->toBe(1);
    $this->get('/response-footer')->assertHeader('X-Static-Cache', 'MISS');

    $warm();
    expect(HttpCache::invalidator('static-cache')->clearCache()->flush())
        ->toBe(2)
        ->and(app(CacheEntryRepository::class)->count())
        ->toBe(0)
        ->and(File::allFiles(config('craft.static-cache.disk.path')))
        ->toBeEmpty();
});

it('does not store a page that queues no-cache headers', function () {
    $renders = 0;
    Route::middleware(['craft', 'craft.web'])->withLazySession()->get('response-queued-no-cache', function () use (
        &$renders,
    ) {
        ResponseHeaders::noCache();

        return response('<html>render '.++$renders.'</html>', headers: ['Cache-Control' => 'public']);
    });

    $this
        ->get('/response-queued-no-cache')
        ->assertSee('render 1')
        ->assertHeaderMissing('X-Static-Cache');
    expect($this->get('/response-queued-no-cache')->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $this->get('/response-queued-no-cache')->assertSee('render 3');

    expect(app(CacheEntryRepository::class)->count())
        ->toBe(0)
        ->and(File::exists(config('craft.static-cache.disk.path')))
        ->toBeFalse();
});

it('stores a page no longer than its own lifetime or its earliest element expiry', function (
    ?int $elementExpiry,
    int $ttl,
) {
    $renders = 0;
    Route::middleware(['craft', 'craft.web'])->withLazySession()->get('response-lifetime', function () use (
        &$renders,
        $elementExpiry,
    ) {
        if ($elementExpiry !== null) {
            CacheDependencyCollector::addExpiryDate(now()->addSeconds($elementExpiry));
        }

        return response(renderString('{% expires in 1 hour %}<html>render '.++$renders.'</html>'));
    });

    $this->get('/response-lifetime')->assertHeader('X-Static-Cache', 'MISS');
    $this->travel($ttl - 1)->seconds();
    $this->get('/response-lifetime')->assertHeader('X-Static-Cache', 'HIT')->assertSee('render 1');
    $this->travel(1)->seconds();
    app()->forgetScopedInstances();
    $this->get('/response-lifetime')->assertHeader('X-Static-Cache', 'MISS')->assertSee('render 2');
})->with([
    'its own lifetime' => [null, 3600],
    'an earlier element expiry' => [600, 600],
]);

it('retries purges that time out waiting for the cache lock', function () {
    Queue::fake();
    config()->set('craft.static-cache.locks.waitSeconds', 0);
    Route::middleware(['craft', 'craft.web'])->withLazySession()->get('response-locked', function () {
        CacheDependencyCollector::addTags(['locked']);

        return response('<html>locked</html>', headers: ['Cache-Control' => 'public']);
    });

    $this->get('/response-locked')->assertHeader('X-Static-Cache', 'MISS');

    $lock = Cache::lock('static-cache:mutation', 60);
    expect($lock->get())->toBeTrue();
    expect(HttpCache::invalidator('static-cache')->invalidateTags(['locked'])->flush())->toBe(0);
    $lock->release();

    expect(app(CacheEntryRepository::class)->count())->toBe(1);
    Queue::assertPushed(InvalidateStaticCache::class, function (InvalidateStaticCache $job): bool {
        app()->call([$job, 'handle']);

        return true;
    });
    expect(app(CacheEntryRepository::class)->count())->toBe(0);
});
