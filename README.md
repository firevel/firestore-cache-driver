# Firestore Cache Driver for Laravel / Firevel

[![Tests](https://github.com/firevel/firestore-cache-driver/actions/workflows/tests.yml/badge.svg)](https://github.com/firevel/firestore-cache-driver/actions/workflows/tests.yml)

Cache driver for Laravel/Firevel applications running inside App Engine standard environment.

# Installation

`composer require firevel/firestore-cache-driver`

Add firestore driver to config/cache.php
```php
    'stores' => [
        ...
        'firestore' => [
            'driver' => 'firestore',
            'collection' => 'cache', // Firestore collection name.
        ],
        ...
    ];
```

Set `CACHE_STORE=firestore` in your .env (`CACHE_DRIVER=firestore` before Laravel 11).

The store also works next to another default store, for the few values that have to be shared between instances:

```php
Cache::store('firestore')->put('key', 'value', 600);
```

## Configuration options

All options besides `driver` are optional:

```php
    'firestore' => [
        'driver' => 'firestore',

        // Firestore collection used to store cache items. Defaults to "cache".
        'collection' => 'cache',

        // Cache key prefix for this store. Defaults to the global "cache.prefix".
        'prefix' => env('CACHE_PREFIX', 'my_app'),

        // Options passed to Google\Cloud\Firestore\FirestoreClient.
        // Not needed on App Engine, where credentials are auto-detected.
        'firestore' => [
            'projectId' => env('GOOGLE_CLOUD_PROJECT'),
            // 'keyFilePath' => storage_path('service-account.json'),
        ],
    ],
```

# Testing

`composer test`

# Limitations

- Up-to-date limitation https://cloud.google.com/firestore/quotas.
- Maximum size for a document is 1MB, so keep your cache values small.
- Maximum write rate to a document is 1 per second (looks like its higher in practice). `increment()`, `decrement()` and `add()` are atomic: a write only succeeds if the document did not change since it was read, and is retried otherwise. Under very heavy contention on a single key they give up after 25 attempts and throw. It might affect functionalities based on fast value increase (for example api throttling).
- Firestore can delete one document per call, so operations like `flush()` taking some time.
