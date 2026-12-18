<?php

namespace Firevel\FirestoreCacheDriver\Tests;

use DateTime;
use Firevel\FirestoreCacheDriver\FirestoreCache;
use Google\Cloud\Core\Exception\ConflictException;
use Google\Cloud\Core\Exception\FailedPreconditionException;
use Google\Cloud\Core\Timestamp;
use Google\Cloud\Firestore\CollectionReference;
use Google\Cloud\Firestore\DocumentReference;
use Google\Cloud\Firestore\DocumentSnapshot;
use Google\Cloud\Firestore\FirestoreClient;
use Google\Cloud\Firestore\Query;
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
     * Make the given document resolve to a snapshot as read by compare-and-swap.
     *
     * Pass null as $data for a document that does not exist.
     */
    protected function givenStoredItem($document, $data, $updateTime = null)
    {
        $snapshot = Mockery::mock(DocumentSnapshot::class);
        $snapshot->shouldReceive('exists')->andReturn($data !== null);
        $snapshot->shouldReceive('data')->andReturn($data);
        $snapshot->shouldReceive('updateTime')->andReturn($updateTime);

        $document->shouldReceive('snapshot')->andReturn($snapshot);

        return $snapshot;
    }

    /**
     * Turn the field list passed to update() back into a map.
     */
    protected function fieldMap(array $paths)
    {
        return array_column($paths, 'value', 'path');
    }

    public function testIncrementCreatesMissingItemStoredForever()
    {
        $document = $this->expectDocument('counter');
        $this->givenStoredItem($document, null);

        $document->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function ($payload) {
                return $payload['value'] === serialize(5)
                    && $payload['key'] === 'counter'
                    && $payload['expiration']->get()->getTimestamp() === FirestoreCache::FOREVER_TIMESTAMP;
            }));

        $this->assertSame(5, $this->store()->increment('counter', 5));
    }

    public function testIncrementUpdatesOnlyValueGuardedByUpdateTime()
    {
        $updateTime = $this->pastTimestamp(5);

        $document = $this->expectDocument('counter');
        $this->givenStoredItem($document, $this->itemData('counter', 5, $this->futureTimestamp()), $updateTime);

        $document->shouldReceive('update')
            ->once()
            ->with(
                [['path' => 'value', 'value' => serialize(6)]],
                ['precondition' => ['updateTime' => $updateTime]]
            );

        $this->assertSame(6, $this->store()->increment('counter'));
    }

    public function testIncrementTreatsExpiredItemAsMissing()
    {
        $updateTime = $this->pastTimestamp(5);

        $document = $this->expectDocument('counter');
        $this->givenStoredItem($document, $this->itemData('counter', 100, $this->pastTimestamp()), $updateTime);

        $document->shouldReceive('update')
            ->once()
            ->with(
                Mockery::on(function ($paths) {
                    $fields = $this->fieldMap($paths);

                    return $fields['value'] === serialize(1)
                        && $fields['key'] === 'counter'
                        && $fields['expiration']->get()->getTimestamp() === FirestoreCache::FOREVER_TIMESTAMP;
                }),
                ['precondition' => ['updateTime' => $updateTime]]
            );

        $this->assertSame(1, $this->store()->increment('counter'));
    }

    public function testIncrementRetriesWhenDocumentChangedConcurrently()
    {
        $document = $this->expectDocument('counter');

        $first = Mockery::mock(DocumentSnapshot::class);
        $first->shouldReceive('exists')->andReturn(true);
        $first->shouldReceive('data')->andReturn($this->itemData('counter', 5, $this->futureTimestamp()));
        $first->shouldReceive('updateTime')->andReturn($this->pastTimestamp(5));

        $second = Mockery::mock(DocumentSnapshot::class);
        $second->shouldReceive('exists')->andReturn(true);
        $second->shouldReceive('data')->andReturn($this->itemData('counter', 6, $this->futureTimestamp()));
        $second->shouldReceive('updateTime')->andReturn($this->pastTimestamp(1));

        $document->shouldReceive('snapshot')->twice()->andReturn($first, $second);

        $document->shouldReceive('update')
            ->once()
            ->with([['path' => 'value', 'value' => serialize(6)]], Mockery::any())
            ->andThrow(new FailedPreconditionException('changed'));

        $document->shouldReceive('update')
            ->once()
            ->with([['path' => 'value', 'value' => serialize(7)]], Mockery::any());

        $this->assertSame(7, $this->store()->increment('counter'));
    }

    public function testIncrementRetriesWhenAnotherWriterCreatedTheItemFirst()
    {
        $document = $this->expectDocument('counter');

        $missing = Mockery::mock(DocumentSnapshot::class);
        $missing->shouldReceive('exists')->andReturn(false);

        $created = Mockery::mock(DocumentSnapshot::class);
        $created->shouldReceive('exists')->andReturn(true);
        $created->shouldReceive('data')->andReturn($this->itemData('counter', 1, $this->futureTimestamp()));
        $created->shouldReceive('updateTime')->andReturn($this->pastTimestamp(1));

        $document->shouldReceive('snapshot')->twice()->andReturn($missing, $created);
        $document->shouldReceive('create')->once()->andThrow(new ConflictException('exists'));
        $document->shouldReceive('update')
            ->once()
            ->with([['path' => 'value', 'value' => serialize(2)]], Mockery::any());

        $this->assertSame(2, $this->store()->increment('counter'));
    }

    public function testIncrementGivesUpAfterMaxAttempts()
    {
        $document = $this->expectDocument('counter');
        $this->givenStoredItem($document, null);

        $document->shouldReceive('create')
            ->times(FirestoreCache::MAX_ATTEMPTS)
            ->andThrow(new ConflictException('exists'));

        $this->expectException(ConflictException::class);

        $this->store()->increment('counter');
    }

    public function testDecrementSubtractsFromExistingValue()
    {
        $document = $this->expectDocument('counter');
        $this->givenStoredItem($document, $this->itemData('counter', 5, $this->futureTimestamp()), $this->pastTimestamp(5));

        $document->shouldReceive('update')
            ->once()
            ->with([['path' => 'value', 'value' => serialize(3)]], Mockery::any());

        $this->assertSame(3, $this->store()->decrement('counter', 2));
    }

    public function testAddStoresItemWhenMissing()
    {
        $document = $this->expectDocument('foo');
        $this->givenStoredItem($document, null);

        $document->shouldReceive('create')
            ->once()
            ->with(Mockery::on(function ($payload) {
                $expiration = $payload['expiration']->get()->getTimestamp();

                return $payload['value'] === serialize('bar')
                    && $payload['key'] === 'foo'
                    && abs($expiration - (time() + 60)) <= 2;
            }));

        $this->assertTrue($this->store()->add('foo', 'bar', 60));
    }

    public function testAddOverwritesExpiredItem()
    {
        $updateTime = $this->pastTimestamp(5);

        $document = $this->expectDocument('foo');
        $this->givenStoredItem($document, $this->itemData('foo', 'stale', $this->pastTimestamp()), $updateTime);

        $document->shouldReceive('update')
            ->once()
            ->with(
                Mockery::on(function ($paths) {
                    $fields = $this->fieldMap($paths);
                    $expiration = $fields['expiration']->get()->getTimestamp();

                    return $fields['value'] === serialize('bar')
                        && abs($expiration - (time() + 60)) <= 2;
                }),
                ['precondition' => ['updateTime' => $updateTime]]
            );

        $this->assertTrue($this->store()->add('foo', 'bar', 60));
    }

    public function testAddDoesNotOverwriteExistingItem()
    {
        $document = $this->expectDocument('foo');
        $this->givenStoredItem($document, $this->itemData('foo', 'old', $this->futureTimestamp()), $this->pastTimestamp(5));

        $document->shouldNotReceive('update');
        $document->shouldNotReceive('create');

        $this->assertFalse($this->store()->add('foo', 'bar', 60));
    }

    public function testAddReturnsFalseWhenAnotherWriterAddedTheItemFirst()
    {
        $document = $this->expectDocument('foo');

        $missing = Mockery::mock(DocumentSnapshot::class);
        $missing->shouldReceive('exists')->andReturn(false);

        $created = Mockery::mock(DocumentSnapshot::class);
        $created->shouldReceive('exists')->andReturn(true);
        $created->shouldReceive('data')->andReturn($this->itemData('foo', 'theirs', $this->futureTimestamp()));

        $document->shouldReceive('snapshot')->twice()->andReturn($missing, $created);
        $document->shouldReceive('create')->once()->andThrow(new ConflictException('exists'));
        $document->shouldNotReceive('update');

        $this->assertFalse($this->store()->add('foo', 'mine', 60));
    }

    public function testTouchUpdatesOnlyExpiration()
    {
        $updateTime = $this->pastTimestamp(5);

        $document = $this->expectDocument('foo');
        $this->givenStoredItem($document, $this->itemData('foo', 'bar', $this->futureTimestamp(10)), $updateTime);

        $document->shouldReceive('update')
            ->once()
            ->with(
                Mockery::on(function ($paths) {
                    $fields = $this->fieldMap($paths);

                    return array_keys($fields) === ['expiration']
                        && abs($fields['expiration']->get()->getTimestamp() - (time() + 600)) <= 2;
                }),
                ['precondition' => ['updateTime' => $updateTime]]
            );

        $this->assertTrue($this->store()->touch('foo', 600));
    }

    public function testTouchReturnsFalseWhenItemIsMissing()
    {
        $document = $this->expectDocument('foo');
        $this->givenStoredItem($document, null);

        $document->shouldNotReceive('update');
        $document->shouldNotReceive('create');

        $this->assertFalse($this->store()->touch('foo', 600));
    }

    public function testTouchReturnsFalseWhenItemIsExpired()
    {
        $document = $this->expectDocument('foo');
        $this->givenStoredItem($document, $this->itemData('foo', 'bar', $this->pastTimestamp()), $this->pastTimestamp(5));

        $document->shouldNotReceive('update');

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
