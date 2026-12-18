<?php

namespace Firevel\FirestoreCacheDriver\Tests;

use DateTime;
use Firevel\FirestoreCacheDriver\FirestoreCache;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Query;
use Google\Cloud\Firestore\Transaction;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryTestCase;

class FirestoreCacheTest extends MockeryTestCase
{
    protected $client;

    protected $collection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Mockery::mock(FirestoreClient::class);
        $this->collection = Mockery::mock(CollectionReference::class);

        $this->client->shouldReceive('collection')
            ->with('cache')
            ->andReturn($this->collection);
    }

    protected function store($prefix = '')
    {
        return new FirestoreCache($this->client, 'cache', $prefix);
    }

    /**
     * Expect a document lookup for the given key and return its reference mock.
     */
    protected function expectDocument($key, $prefix = '')
    {
        $document = Mockery::mock(DocumentReference::class);

        $this->collection->shouldReceive('document')
            ->with($prefix.md5($key))
            ->andReturn($document);

        return $document;
    }

    /**
     * Make the given document reference resolve to a snapshot holding $data.
     */
    protected function givenSnapshot($document, $data)
    {
        $snapshot = Mockery::mock(DocumentSnapshot::class);
        $snapshot->shouldReceive('data')->andReturn($data);

        $document->shouldReceive('snapshot')->andReturn($snapshot);

        return $snapshot;
    }

    protected function futureTimestamp($seconds = 3600)
    {
        return new Timestamp(new DateTime('@'.(time() + $seconds)));
    }

    protected function pastTimestamp($seconds = 3600)
    {
        return new Timestamp(new DateTime('@'.(time() - $seconds)));
    }

    protected function itemData($key, $value, Timestamp $expiration, $prefix = '')
    {
        return [
            'value' => serialize($value),
            'expiration' => $expiration,
            'key' => $key,
            'prefix' => $prefix,
        ];
    }

    public function testGetReturnsNullWhenItemIsMissing()
    {
        $document = $this->expectDocument('foo');
        $this->givenSnapshot($document, null);

        $this->assertNull($this->store()->get('foo'));
    }

    public function testGetReturnsUnserializedValue()
    {
        $document = $this->expectDocument('foo');
        $this->givenSnapshot($document, $this->itemData('foo', ['bar' => 1], $this->futureTimestamp()));

        $this->assertSame(['bar' => 1], $this->store()->get('foo'));
    }

    public function testGetReturnsFalsyValues()
    {
        $document = $this->expectDocument('foo');
        $this->givenSnapshot($document, $this->itemData('foo', 0, $this->futureTimestamp()));

        $this->assertSame(0, $this->store()->get('foo'));
    }

    public function testGetForgetsAndReturnsNullWhenItemIsExpired()
    {
        $document = $this->expectDocument('foo');
        $this->givenSnapshot($document, $this->itemData('foo', 'stale', $this->pastTimestamp()));

        $document->shouldReceive('delete')->once();

        $this->assertNull($this->store()->get('foo'));
    }

    public function testPutStoresSerializedPayloadWithExpiration()
    {
        $document = $this->expectDocument('foo');

        $document->shouldReceive('set')
            ->once()
            ->with(Mockery::on(function ($payload) {
                $expiration = $payload['expiration']->get()->getTimestamp();

                return $payload['value'] === serialize('bar')
                    && $payload['key'] === 'foo'
                    && $payload['prefix'] === ''
                    && abs($expiration - (time() + 60)) <= 2;
            }));

        $this->assertTrue($this->store()->put('foo', 'bar', 60));
    }

    public function testPutUsesPrefixInDocumentIdAndPayload()
    {
        $document = $this->expectDocument('foo', 'myapp_');

        $document->shouldReceive('set')
            ->once()
            ->with(Mockery::on(function ($payload) {
                return $payload['prefix'] === 'myapp_';
            }));

        $this->assertTrue($this->store('myapp_')->put('foo', 'bar', 60));
    }

    public function testForeverStoresItemWithFarFutureExpiration()
    {
        $document = $this->expectDocument('foo');

        $document->shouldReceive('set')
            ->once()
            ->with(Mockery::on(function ($payload) {
                return $payload['expiration']->get()->getTimestamp() === FirestoreCache::FOREVER_TIMESTAMP;
            }));

        $this->assertTrue($this->store()->forever('foo', 'bar'));
    }

    public function testForgetDeletesDocumentAndReturnsTrue()
    {
        $document = $this->expectDocument('foo');
        $document->shouldReceive('delete')->once();

        $this->assertTrue($this->store()->forget('foo'));
    }

    public function testFlushDeletesOnlyDocumentsMatchingPrefix()
    {
        $query = Mockery::mock(Query::class);

        $this->collection->shouldReceive('where')
            ->once()
            ->with('prefix', '=', 'myapp_')
            ->andReturn($query);

        $reference = Mockery::mock(DocumentReference::class);
        $reference->shouldReceive('delete')->twice();

        $item = Mockery::mock(DocumentSnapshot::class);
        $item->shouldReceive('reference')->andReturn($reference);

        $query->shouldReceive('documents')->andReturn([$item, $item]);

        $this->assertTrue($this->store('myapp_')->flush());
    }

    /**
     * Run $callback inside a mocked Firestore transaction against $document.
     */
    protected function expectTransaction($document, $data)
    {
        $transaction = Mockery::mock(Transaction::class);

        $snapshot = Mockery::mock(DocumentSnapshot::class);
        $snapshot->shouldReceive('data')->andReturn($data);

        $transaction->shouldReceive('snapshot')
            ->with($document)
            ->andReturn($snapshot);

        $this->client->shouldReceive('runTransaction')
            ->once()
            ->andReturnUsing(function ($callback) use ($transaction) {
                return $callback($transaction);
            });

        return $transaction;
    }

    public function testIncrementCreatesMissingItemStoredForever()
    {
        $document = $this->expectDocument('counter');
        $transaction = $this->expectTransaction($document, null);

        $transaction->shouldReceive('set')
            ->once()
            ->with($document, Mockery::on(function ($payload) {
                return $payload['value'] === serialize(5)
                    && $payload['expiration']->get()->getTimestamp() === FirestoreCache::FOREVER_TIMESTAMP;
            }));

        $this->assertSame(5, $this->store()->increment('counter', 5));
    }

    public function testIncrementAddsToExistingValueAndKeepsExpiration()
    {
        $expiration = $this->futureTimestamp();

        $document = $this->expectDocument('counter');
        $transaction = $this->expectTransaction($document, $this->itemData('counter', 5, $expiration));

        $transaction->shouldReceive('set')
            ->once()
            ->with($document, Mockery::on(function ($payload) use ($expiration) {
                return $payload['value'] === serialize(6)
                    && $payload['expiration'] === $expiration;
            }));

        $this->assertSame(6, $this->store()->increment('counter'));
    }

    public function testIncrementTreatsExpiredItemAsMissing()
    {
        $document = $this->expectDocument('counter');
        $transaction = $this->expectTransaction($document, $this->itemData('counter', 100, $this->pastTimestamp()));

        $transaction->shouldReceive('set')
            ->once()
            ->with($document, Mockery::on(function ($payload) {
                return $payload['value'] === serialize(1)
                    && $payload['expiration']->get()->getTimestamp() === FirestoreCache::FOREVER_TIMESTAMP;
            }));

        $this->assertSame(1, $this->store()->increment('counter'));
    }

    public function testDecrementSubtractsFromExistingValue()
    {
        $expiration = $this->futureTimestamp();

        $document = $this->expectDocument('counter');
        $transaction = $this->expectTransaction($document, $this->itemData('counter', 5, $expiration));

        $transaction->shouldReceive('set')
            ->once()
            ->with($document, Mockery::on(function ($payload) {
                return $payload['value'] === serialize(3);
            }));

        $this->assertSame(3, $this->store()->decrement('counter', 2));
    }

    public function testAddStoresItemWhenMissing()
    {
        $document = $this->expectDocument('foo');
        $transaction = $this->expectTransaction($document, null);

        $transaction->shouldReceive('set')
            ->once()
            ->with($document, Mockery::on(function ($payload) {
                $expiration = $payload['expiration']->get()->getTimestamp();

                return $payload['value'] === serialize('bar')
                    && $payload['key'] === 'foo'
                    && abs($expiration - (time() + 60)) <= 2;
            }));

        $this->assertTrue($this->store()->add('foo', 'bar', 60));
    }

    public function testAddOverwritesExpiredItem()
    {
        $document = $this->expectDocument('foo');
        $transaction = $this->expectTransaction($document, $this->itemData('foo', 'stale', $this->pastTimestamp()));

        $transaction->shouldReceive('set')
            ->once()
            ->with($document, Mockery::on(function ($payload) {
                return $payload['value'] === serialize('bar');
            }));

        $this->assertTrue($this->store()->add('foo', 'bar', 60));
    }

    public function testAddDoesNotOverwriteExistingItem()
    {
        $document = $this->expectDocument('foo');
        $transaction = $this->expectTransaction($document, $this->itemData('foo', 'old', $this->futureTimestamp()));

        $transaction->shouldNotReceive('set');

        $this->assertFalse($this->store()->add('foo', 'bar', 60));
    }

    public function testTouchUpdatesExpirationAndKeepsValue()
    {
        $document = $this->expectDocument('foo');
        $transaction = $this->expectTransaction($document, $this->itemData('foo', 'bar', $this->futureTimestamp(10)));

        $transaction->shouldReceive('set')
            ->once()
            ->with($document, Mockery::on(function ($payload) {
                $expiration = $payload['expiration']->get()->getTimestamp();

                return $payload['value'] === serialize('bar')
                    && $payload['key'] === 'foo'
                    && abs($expiration - (time() + 600)) <= 2;
            }));

        $this->assertTrue($this->store()->touch('foo', 600));
    }

    public function testTouchReturnsFalseWhenItemIsMissing()
    {
        $document = $this->expectDocument('foo');
        $transaction = $this->expectTransaction($document, null);

        $transaction->shouldNotReceive('set');

        $this->assertFalse($this->store()->touch('foo', 600));
    }

    public function testTouchReturnsFalseWhenItemIsExpired()
    {
        $document = $this->expectDocument('foo');
        $transaction = $this->expectTransaction($document, $this->itemData('foo', 'bar', $this->pastTimestamp()));

        $transaction->shouldNotReceive('set');

        $this->assertFalse($this->store()->touch('foo', 600));
    }

    public function testExpirationIsCappedAtForeverTimestamp()
    {
        $document = $this->expectDocument('foo');

        $document->shouldReceive('set')
            ->once()
            ->with(Mockery::on(function ($payload) {
                return $payload['expiration']->get()->getTimestamp() === FirestoreCache::FOREVER_TIMESTAMP;
            }));

        $this->assertTrue($this->store()->put('foo', 'bar', FirestoreCache::FOREVER_TIMESTAMP));
    }

    public function testManyReturnsValuesForEachKey()
    {
        $foo = $this->expectDocument('foo');
        $this->givenSnapshot($foo, $this->itemData('foo', 'one', $this->futureTimestamp()));

        $missing = $this->expectDocument('missing');
        $this->givenSnapshot($missing, null);

        $this->assertSame(
            ['foo' => 'one', 'missing' => null],
            $this->store()->many(['foo', 'missing'])
        );
    }

    public function testPutManyStoresEveryKey()
    {
        foreach (['foo', 'bar'] as $key) {
            $this->expectDocument($key)
                ->shouldReceive('set')
                ->once()
                ->with(Mockery::on(function ($payload) use ($key) {
                    return $payload['key'] === $key;
                }));
        }

        $this->assertTrue($this->store()->putMany(['foo' => 1, 'bar' => 2], 60));
    }

    public function testGetPrefix()
    {
        $this->assertSame('myapp_', $this->store('myapp_')->getPrefix());
    }
}
