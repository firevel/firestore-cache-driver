<?php

namespace Firevel\FirestoreCacheDriver;

use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

class FirestoreCacheServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        Cache::extend('firestore', function ($app, array $config) {
            return Cache::repository(
                new FirestoreCache(
                    $app->make(FirestoreClient::class, ['config' => $config['firestore'] ?? []]),
                    $config['collection'] ?? 'cache',
                    $config['prefix'] ?? $app['config']['cache.prefix'] ?? ''
                ),
                $config
            );
        });
    }
}
