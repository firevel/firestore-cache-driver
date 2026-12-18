<?php

namespace Firevel\FirestoreCacheDriver\Tests;

use Firevel\FirestoreCacheDriver\FirestoreCache;
use Firevel\FirestoreCacheDriver\FirestoreCacheServiceProvider;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class FirestoreCacheServiceProviderTest extends TestCase
{
    protected $app;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('grpc')) {
            $this->markTestSkipped('The grpc extension is required to construct a FirestoreClient.');
        }

        $this->app = new Container;

        $this->app->singleton('config', function () {
            return new ConfigRepository([
                'cache' => [
                    'default' => 'array',
                    'prefix' => 'global_prefix_',
                    'stores' => [
                        'array' => [
                            'driver' => 'array',
                        ],
                        'firestore' => [
                            'driver' => 'firestore',
                            'collection' => 'my_cache',
                            'firestore' => $this->firestoreClientConfig(),
                        ],
                        'firestore_custom' => [
                            'driver' => 'firestore',
                            'collection' => 'other_cache',
                            'prefix' => 'store_prefix_',
                            'firestore' => $this->firestoreClientConfig(),
                        ],
                    ],
                ],
            ]);
        });

        $this->app->singleton('cache', function ($app) {
            return new CacheManager($app);
        });

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);

        (new FirestoreCacheServiceProvider($this->app))->boot();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    /**
     * A fake service account so FirestoreClient can be constructed offline.
     */
    protected function firestoreClientConfig()
    {
        return [
            'projectId' => 'test-project',
            'keyFile' => [
                'type' => 'service_account',
                'project_id' => 'test-project',
                'private_key' => 'fake-key',
                'client_email' => 'test@test-project.iam.gserviceaccount.com',
                'client_id' => '123',
            ],
        ];
    }

    public function testFirestoreStoreResolvesEvenWhenNotDefaultStore()
    {
        $repository = $this->app['cache']->store('firestore');

        $this->assertInstanceOf(CacheRepository::class, $repository);
        $this->assertInstanceOf(FirestoreCache::class, $repository->getStore());
    }

    public function testStoreUsesItsOwnCollectionNotTheDefaultStores()
    {
        $this->assertSame('my_cache', $this->collectionOf('firestore'));
        $this->assertSame('other_cache', $this->collectionOf('firestore_custom'));
    }

    public function testCollectionDefaultsToCache()
    {
        $this->app['config']->set('cache.stores.firestore_bare', [
            'driver' => 'firestore',
            'firestore' => $this->firestoreClientConfig(),
        ]);

        $this->assertSame('cache', $this->collectionOf('firestore_bare'));
    }

    /**
     * Read the collection a resolved store writes to.
     */
    protected function collectionOf($name)
    {
        $store = $this->app['cache']->store($name)->getStore();

        return (new \ReflectionProperty($store, 'collection'))->getValue($store);
    }

    public function testStoreFallsBackToGlobalCachePrefix()
    {
        $store = $this->app['cache']->store('firestore')->getStore();

        $this->assertSame('global_prefix_', $store->getPrefix());
    }

    public function testStoreUsesItsOwnPrefixWhenConfigured()
    {
        $store = $this->app['cache']->store('firestore_custom')->getStore();

        $this->assertSame('store_prefix_', $store->getPrefix());
    }
}
