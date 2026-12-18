<?php

namespace Firevel\FirestoreCacheDriver;

use DateTime;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\FirestoreClient;
use Illuminate\Cache\RetrievesMultipleKeys;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\InteractsWithTime;

class FirestoreCache implements Store
{
    use InteractsWithTime, RetrievesMultipleKeys;

    /**
     * Timestamp used for items stored "forever".
     *
     * @var int
     */
    const FOREVER_TIMESTAMP = 9999999999;

    /**
     * Firestore client.
     *
     * @var \Google\Cloud\Firestore\FirestoreClient
     */
    protected $client;

    /**
     * Collection name.
     *
     * @var string
     */
    protected $collection;

    /**
     * Prefix.
     *
     * @var string
     */
    protected $prefix;

    /**
     * Create a new firestore cache store instance.
     *
     * @param  \Google\Cloud\Firestore\FirestoreClient  $client
     * @param  string  $collection
     * @param  string  $prefix
     * @return void
     */
    public function __construct(FirestoreClient $client, $collection = 'cache', $prefix = '')
    {
        $this->client = $client;
        $this->collection = $collection;
        $this->prefix = $prefix;
    }

    /**
     * Retrieve an item from the cache by key.
     *
     * @param  string  $key
     * @return mixed
     */
    public function get($key)
    {
        $item = $this->find($key);

        if (empty($item)) {
            return null;
        }

        if ($this->expired($item)) {
            $this->forget($key);

            return null;
        }

        return $item->value;
    }

    /**
     * Check if item expired.
     *
     * @param object $item
     * @return bool
     */
    public function expired($item)
    {
        return $item->expiration->get()->getTimestamp() < time();
    }

    /**
     * Find item by key.
     *
     * @param string $key
     * @return object|null
     */
    public function find($key)
    {
        $data = $this
            ->getDocument($key)
            ->snapshot()
            ->data();

        if (empty($data)) {
            return null;
        }

        $data['value'] = unserialize($data['value']);

        return (object) $data;
    }

    /**
     * Store an item in the cache for a given number of seconds.
     *
     * @param  string  $key
     * @param  mixed   $value
     * @param  int|Timestamp  $seconds
     * @return bool
     */
    public function put($key, $value, $seconds)
    {
        $this
            ->getDocument($key)
            ->set($this->payload($key, $value, $seconds));

        return true;
    }

    /**
     * Store an item in the cache if the key does not exist.
     *
     * Runs inside a Firestore transaction so only one of several
     * concurrent callers adds the item.
     *
     * @param  string  $key
     * @param  mixed   $value
     * @param  int  $seconds
     * @return bool
     */
    public function add($key, $value, $seconds)
    {
        $document = $this->getDocument($key);

        return $this->client->runTransaction(function ($transaction) use ($document, $key, $value, $seconds) {
            $data = $transaction->snapshot($document)->data();

            if (! empty($data) && ! $this->expired((object) $data)) {
                return false;
            }

            $transaction->set($document, $this->payload($key, $value, $seconds));

            return true;
        });
    }

    /**
     * Set the expiration of an existing item without changing its value.
     *
     * @param  string  $key
     * @param  int  $seconds
     * @return bool
     */
    public function touch($key, $seconds)
    {
        $document = $this->getDocument($key);

        return $this->client->runTransaction(function ($transaction) use ($document, $seconds) {
            $data = $transaction->snapshot($document)->data();

            if (empty($data) || $this->expired((object) $data)) {
                return false;
            }

            $data['expiration'] = $this->expiration($seconds);

            $transaction->set($document, $data);

            return true;
        });
    }

    /**
     * Increment the value of an item in the cache.
     *
     * Runs inside a Firestore transaction so concurrent increments
     * do not overwrite each other.
     *
     * @param  string  $key
     * @param  mixed   $value
     * @return int
     */
    public function increment($key, $value = 1)
    {
        $document = $this->getDocument($key);

        return $this->client->runTransaction(function ($transaction) use ($document, $key, $value) {
            $data = $transaction->snapshot($document)->data();

            if (empty($data) || $this->expired((object) $data)) {
                $current = 0;
                $expiration = 0;
            } else {
                $current = intval(unserialize($data['value']));
                $expiration = $data['expiration'];
            }

            $new = $current + $value;

            $transaction->set($document, $this->payload($key, $new, $expiration));

            return $new;
        });
    }

    /**
     * Decrement the value of an item in the cache.
     *
     * @param  string  $key
     * @param  mixed   $value
     * @return int
     */
    public function decrement($key, $value = 1)
    {
        return $this->increment($key, $value * -1);
    }

    /**
     * Store an item in the cache indefinitely.
     *
     * @param  string  $key
     * @param  mixed   $value
     * @return bool
     */
    public function forever($key, $value)
    {
        return $this->put($key, $value, 0);
    }

    /**
     * Remove an item from the cache.
     *
     * @param  string  $key
     * @return bool
     */
    public function forget($key)
    {
        $this->getDocument($key)->delete();

        return true;
    }

    /**
     * Remove all items from the cache.
     *
     * @return bool
     */
    public function flush()
    {
        $items = $this
            ->getCollection()
            ->where('prefix', '=', $this->getPrefix())
            ->documents();

        foreach ($items as $item) {
            $item->reference()->delete();
        }

        return true;
    }

    /**
     * Build the document payload for a cache item.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @param  int|Timestamp  $seconds
     * @return array
     */
    protected function payload($key, $value, $seconds)
    {
        return [
            'value' => serialize($value),
            'expiration' => $this->expiration($seconds),
            'key' => $key,
            'prefix' => $this->getPrefix(),
        ];
    }

    /**
     * Get the expiration time based on the given seconds.
     *
     * @param  int|Timestamp  $seconds
     * @return Timestamp
     */
    protected function expiration($seconds)
    {
        if ($seconds instanceof Timestamp) {
            return $seconds;
        }

        $timestamp = $this->availableAt($seconds);

        if ($seconds === 0 || $timestamp > self::FOREVER_TIMESTAMP) {
            $timestamp = self::FOREVER_TIMESTAMP;
        }

        return new Timestamp(new DateTime("@$timestamp"));
    }

    /**
     * Get the cache key prefix.
     *
     * @return string
     */
    public function getPrefix()
    {
        return $this->prefix;
    }

    /**
     * Get the document reference for the given cache key.
     *
     * @param  string  $key
     * @return \Google\Cloud\Firestore\DocumentReference
     */
    protected function getDocument($key)
    {
        return $this->getCollection()->document($this->getPrefix().md5($key));
    }

    /**
     * Get a collection reference.
     *
     * @return \Google\Cloud\Firestore\CollectionReference
     */
    protected function getCollection()
    {
        return $this->client->collection($this->collection);
    }
}
