<?php

namespace PostHog\Test;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PostHog\Consumer\ForkCurl;
use PostHog\Consumer\LibCurl;
use PostHog\Consumer\Socket;
use PostHog\HttpClient;
use PostHog\HttpResponse;
use PostHog\QueueConsumer;
use RuntimeException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

class QueueConsumerTest extends TestCase
{
    public function testDefaultQueueAcceptsTenThousandItemsAndRejectsTheNext(): void
    {
        $consumer = new QueueConsumerTestConsumer(
            [],
            ['batch_size' => 20_000, 'flush_interval_seconds' => 3600]
        );

        for ($i = 0; $i < 10_000; ++$i) {
            $consumer->enqueue($i);
        }

        $this->assertCount(10_000, $consumer->queuedItems());
        $this->assertFalse($consumer->enqueue('overflow'));
        $this->assertCount(10_000, $consumer->queuedItems());
    }

    public function testBatchPayloadSizeLimitAppliesToRawJson(): void
    {
        $emptyPayload = (new QueueConsumerTestConsumer([]))->encodedBatchPayload([['event' => '']]);
        $this->assertIsString($emptyPayload);
        $consumer = new LibCurl('test-key', [], new MockedHttpClient('app.posthog.com'));

        $remainingBytes = (1024 * 1024) - strlen($emptyPayload);
        $belowLimit = [['event' => str_repeat('x', $remainingBytes - 1)]];
        $atLimit = [['event' => str_repeat('x', $remainingBytes)]];

        $this->assertTrue($consumer->flushBatch($belowLimit));
        $this->assertSame('payload_too_large', $consumer->flushBatch($atLimit));
    }

    public function testBatchPayloadEncodingFailureIsNotSendable(): void
    {
        $error = null;
        $consumer = new QueueConsumerTestConsumer(
            [],
            [
                'error_handler' => static function ($code, $message) use (&$error): void {
                    $error = [$code, $message];
                },
            ]
        );

        $this->assertFalse($consumer->encodedBatchPayload([['event' => "\xB1\x31"]]));
        $this->assertSame(JSON_ERROR_UTF8, $error[0]);
        $this->assertStringContainsString('Failed to encode batch payload', $error[1]);
    }

    public function testLibCurlRejectsOversizedPayloadBeforeSendingRequest(): void
    {
        $httpClient = new MockedHttpClient('app.posthog.com');
        $consumer = new LibCurl('test-key', ['compress_request' => true], $httpClient);

        $result = $consumer->flushBatch([['event' => str_repeat('x', 1024 * 1024)]]);

        $this->assertSame('payload_too_large', $result);
        $this->assertNull($httpClient->calls);
    }

    public function testForkCurlRejectsExpandedShellPayloadWithoutLeakingTempFile(): void
    {
        $before = glob('/tmp/forkcurl_*') ?: [];
        $consumer = new ForkCurl('test-key', ['compress_request' => true]);
        $marker = bin2hex(random_bytes(16));

        // The raw JSON is below 1 MiB, but shell escaping expands each apostrophe.
        $result = $consumer->flushBatch([['event' => $marker . str_repeat("'", 300_000)]]);

        $after = glob('/tmp/forkcurl_*') ?: [];
        $createdByTest = array_values(array_filter(
            array_diff($after, $before),
            static function ($file) use ($marker): bool {
                $compressed = @file_get_contents($file);
                $payload = false !== $compressed ? @gzdecode($compressed) : false;
                return false !== $payload && str_contains($payload, $marker);
            }
        ));
        foreach ($createdByTest as $file) {
            @unlink($file);
        }

        $this->assertSame('payload_too_large', $result);
        $this->assertSame([], $createdByTest);
    }

    public function testSocketRejectsOversizedPayloadBeforeOpeningConnection(): void
    {
        $networkAttempted = false;
        $consumer = new Socket(
            'test-key',
            [
                'compress_request' => true,
                'host' => 'invalid.invalid',
                'ssl' => false,
                'timeout' => 0.01,
                'error_handler' => static function () use (&$networkAttempted): void {
                    $networkAttempted = true;
                },
            ]
        );

        $result = $consumer->flushBatch([['event' => str_repeat('x', 1024 * 1024)]]);

        $this->assertSame('payload_too_large', $result);
        $this->assertFalse($networkAttempted);
    }

    public function testBatchOverTheSizeLimitIsSentInSmallerBatches(): void
    {
        $httpClient = new MockedHttpClient('app.posthog.com');
        $consumer = $this->consumerWithOversizedBatch($httpClient);

        $this->assertTrue($consumer->flush());

        $this->assertSame([['a', 'b'], ['c', 'd']], $this->sentBatches($httpClient));
        $this->assertSame([], $this->queuedItems($consumer));
    }

    public function testEventOverTheSizeLimitIsReportedAndDroppedWithoutTheRestOfItsBatch(): void
    {
        $errors = [];
        $httpClient = new MockedHttpClient('app.posthog.com');
        $consumer = new LibCurl(
            'test-key',
            [
                'error_handler' => static function ($code, $message) use (&$errors): void {
                    $errors[] = [$code, $message];
                },
            ],
            $httpClient
        );
        foreach (['a', 'b', 'c', 'huge', 'd', 'e', 'f', 'g'] as $event) {
            $data = str_repeat('x', 'huge' === $event ? 1024 * 1024 : 1);
            $consumer->enqueue(['properties' => ['data' => $data]] + $this->message($event));
        }

        $this->assertFalse($consumer->flush());

        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g'], array_merge(...$this->sentBatches($httpClient)));
        $this->assertSame([], $this->queuedItems($consumer));
        $this->assertSame([[0, 'Dropped an event larger than 1024KB']], $errors);
    }

    public function testFullBatchOverTheSizeLimitIsPackedWithoutEncodingItRepeatedly(): void
    {
        $httpClient = new MockedHttpClient('app.posthog.com');
        $consumer = new class ('test-key', [], $httpClient) extends LibCurl {
            public int $encodedEvents = 0;

            protected function encodeBatchPayload($batch)
            {
                $this->encodedEvents += count($batch);
                return parent::encodeBatchPayload($batch);
            }
        };

        for ($i = 0; $i < 100; ++$i) {
            $consumer->enqueue(['properties' => ['data' => str_repeat('x', 400_000)]] + $this->message("event-$i"));
        }

        $sent = $this->sentBatches($httpClient);
        $this->assertCount(50, $sent);
        $this->assertSame(array_map(static fn (int $i): string => "event-$i", range(0, 99)), array_merge(...$sent));
        // Once in the batch that was too large, and once in the batch that was sent.
        $this->assertSame(200, $consumer->encodedEvents);
        $this->assertSame([], $this->queuedItems($consumer));
    }

    public static function forkCurlEscapingCases(): array
    {
        return [
            'over the size limit' => [
                ['a', 'b', 'c', 'd'],
                ['a,b,c,d payload_too_large', 'a,b', 'c,d'],
            ],
            // 2.4 MB once escaped, which escapeshellarg() refuses with a fatal error on Linux.
            'over the Linux argument limit' => [
                ['a', 'b', 'c', 'd', 'e', 'f'],
                [
                    'a,b,c,d,e,f payload_too_large',
                    'a,b,c payload_too_large', 'a', 'b,c',
                    'd,e,f payload_too_large', 'd', 'e,f',
                ],
            ],
        ];
    }

    #[DataProvider('forkCurlEscapingCases')]
    public function testForkCurlBatchThatEscapingMakesTooLargeIsHalved(array $events, array $attempts): void
    {
        $consumer = new class ('test-key', ['batch_size' => count($events)]) extends ForkCurl {
            public array $attempts = [];

            public function flushBatch($messages)
            {
                $events = implode(',', array_column($messages, 'event'));
                try {
                    $result = parent::flushBatch($messages);
                } catch (RuntimeException) {
                    $this->attempts[] = $events;
                    return true;
                }
                $this->attempts[] = "$events $result";

                return $result;
            }

            // Called once the batch has passed the size checks. Stops before curl is started.
            protected function ssl(): never
            {
                throw new RuntimeException('Batch fits');
            }
        };

        // About 100 KB of JSON each, but shell escaping makes every apostrophe four bytes.
        foreach ($events as $event) {
            $consumer->enqueue(['properties' => ['data' => str_repeat("'", 100_000)]] + $this->message($event));
        }

        $this->assertSame($attempts, $consumer->attempts);
        $this->assertSame([], $this->queuedItems($consumer));
    }

    public static function smallerBatchFailureCases(): array
    {
        return [
            'first smaller batch fails' => [[503], [['a', 'b']], ['a', 'b', 'c', 'd']],
            'second smaller batch fails' => [[200, 503], [['a', 'b'], ['c', 'd']], ['c', 'd']],
        ];
    }

    #[DataProvider('smallerBatchFailureCases')]
    public function testRetryableFailureOfASmallerBatchKeepsUnsentEventsQueued(
        array $statuses,
        array $attempted,
        array $queued
    ): void {
        $httpClient = $this->scriptedHttpClient($statuses);
        $consumer = $this->consumerWithOversizedBatch($httpClient);

        $this->assertFalse($consumer->flush());

        $this->assertSame($attempted, $httpClient->batches);
        $this->assertSame($queued, array_column($this->queuedItems($consumer), 'event'));
    }

    public function testBatchTheServerCallsTooLargeIsNotSplit(): void
    {
        $httpClient = $this->scriptedHttpClient([413]);
        $consumer = new LibCurl('test-key', ['batch_size' => 2], $httpClient);
        $consumer->enqueue($this->message('a'));

        $this->assertFalse($consumer->enqueue($this->message('b')));

        $this->assertSame([['a', 'b']], $httpClient->batches);
        $this->assertSame([], $this->queuedItems($consumer));
    }

    public function testRejectionOfASuspendedFlushIsNotMistakenForAnOversizedEvent(): void
    {
        $errors = [];
        $httpClient = $this->scriptedHttpClient([400], static function (int $sent): void {
            if (1 === $sent) {
                \Fiber::suspend();
            }
        });
        $consumer = new LibCurl(
            'test-key',
            [
                'error_handler' => static function ($code, $message) use (&$errors): void {
                    $errors[] = $message;
                },
            ],
            $httpClient
        );
        $consumer->enqueue($this->message('a'));
        $consumer->enqueue($this->message('b'));
        $fiber = new \Fiber(static fn () => $consumer->flush());
        $fiber->start();

        $consumer->enqueue(['properties' => ['data' => str_repeat('x', 1024 * 1024)]] + $this->message('huge'));
        $this->assertFalse($consumer->flush());
        $consumer->enqueue($this->message('later'));
        $fiber->resume();

        $this->assertFalse($fiber->getReturn());
        $this->assertSame([['a', 'b']], $httpClient->batches);
        $this->assertSame(['Dropped an event larger than 1024KB'], $errors);
        $this->assertSame(['later'], array_column($this->queuedItems($consumer), 'event'));
    }

    public function testRetryableFlushFailureKeepsBatchQueued(): void
    {
        $first = $this->message('first');
        $second = $this->message('second');
        $consumer = new QueueConsumerTestConsumer(
            [QueueConsumerTestConsumer::retryableFailure()],
            ['batch_size' => 2]
        );

        $this->assertTrue($consumer->enqueue($first));
        $this->assertFalse($consumer->enqueue($second));

        $this->assertSame([[$first, $second]], $consumer->flushedBatches);
        $this->assertSame([$first, $second], $consumer->queuedItems());
    }

    public function testNonRetryableFlushFailureDropsBatch(): void
    {
        $first = $this->message('first');
        $second = $this->message('second');
        $consumer = new QueueConsumerTestConsumer(
            [QueueConsumerTestConsumer::nonRetryableFailure()],
            ['batch_size' => 2]
        );

        $this->assertTrue($consumer->enqueue($first));
        $this->assertFalse($consumer->enqueue($second));

        $this->assertSame([[$first, $second]], $consumer->flushedBatches);
        $this->assertSame([], $consumer->queuedItems());
    }

    public function testFalseFlushBatchResultStillDropsBatchForCompatibility(): void
    {
        $first = $this->message('first');
        $second = $this->message('second');
        $consumer = new QueueConsumerTestConsumer([false], ['batch_size' => 2]);

        $this->assertTrue($consumer->enqueue($first));
        $this->assertFalse($consumer->enqueue($second));

        $this->assertSame([], $consumer->queuedItems());
    }

    public function testSocketConnectionFailureDropsBatch(): void
    {
        $message = $this->message('socket-connection-failure');
        $consumer = new Socket(
            'test-key',
            [
                'batch_size' => 1,
                'host' => 'invalid.invalid',
                'ssl' => false,
                'timeout' => 0.01,
            ]
        );

        $this->assertFalse($consumer->capture($message));

        $this->assertSame([], $this->queuedItems($consumer));
    }

    public static function retainedBatchRetryCases(): array
    {
        return [
            'automatic flush waits for cooldown' => [0, false, false],
            'automatic flush resumes after cooldown' => [10, false, true],
            'explicit flush ignores cooldown' => [0, true, true],
        ];
    }

    #[DataProvider('retainedBatchRetryCases')]
    public function testRetainedBatchRetry(int $secondsLater, bool $explicitFlush, bool $retried): void
    {
        $first = $this->message('first');
        $second = $this->message('second');
        $third = $this->message('third');
        $consumer = new QueueConsumerTestConsumer(
            [QueueConsumerTestConsumer::retryableFailure(), true, true],
            ['batch_size' => 2]
        );
        $clock = new MockClock();
        $previousClock = Clock::get();
        Clock::set($clock);

        try {
            $this->assertTrue($consumer->enqueue($first));
            $this->assertFalse($consumer->enqueue($second));
            $clock->sleep($secondsLater);
            $this->assertTrue($consumer->enqueue($third));
            if ($explicitFlush) {
                $this->assertTrue($consumer->flush());
            }
        } finally {
            Clock::set($previousClock);
        }

        $this->assertSame(
            $retried ? [[$first, $second], [$first, $second], [$third]] : [[$first, $second]],
            $consumer->flushedBatches
        );
        $this->assertSame($retried ? [] : [$first, $second, $third], $consumer->queuedItems());
    }

    public static function fullQueueAfterRetryableFailureCases(): array
    {
        return [
            'full queue rejects during cooldown' => [0, false],
            'full queue flushes after cooldown' => [10, true],
        ];
    }

    #[DataProvider('fullQueueAfterRetryableFailureCases')]
    public function testFullQueueAfterRetryableFailure(int $secondsLater, bool $recovered): void
    {
        $first = $this->message('first');
        $second = $this->message('second');
        $third = $this->message('third');
        $consumer = new QueueConsumerTestConsumer(
            [QueueConsumerTestConsumer::retryableFailure(), true],
            ['batch_size' => 2, 'max_queue_size' => 2]
        );
        $clock = new MockClock();
        $previousClock = Clock::get();
        Clock::set($clock);

        try {
            $this->assertTrue($consumer->enqueue($first));
            $this->assertFalse($consumer->enqueue($second));
            $clock->sleep($secondsLater);
            $this->assertSame($recovered, $consumer->enqueue($third));
        } finally {
            Clock::set($previousClock);
        }

        $this->assertSame(
            $recovered ? [[$first, $second], [$first, $second]] : [[$first, $second]],
            $consumer->flushedBatches
        );
        $this->assertSame($recovered ? [$third] : [$first, $second], $consumer->queuedItems());
    }

    #[DataProvider('libCurlFailureQueueBehaviorCases')]
    public function testLibCurlFailureQueueBehavior(
        string $event,
        $batchEndpointResponse,
        int $batchEndpointResponseCode,
        int $batchEndpointCurlErrno,
        bool $shouldKeepQueued
    ): void {
        $message = $this->message($event);
        $httpClient = new MockedHttpClient(
            'app.posthog.com',
            batchEndpointResponse: $batchEndpointResponse,
            batchEndpointResponseCode: $batchEndpointResponseCode,
            batchEndpointCurlErrno: $batchEndpointCurlErrno
        );
        $consumer = new LibCurl('test-key', ['batch_size' => 1], $httpClient);

        $this->assertFalse($consumer->capture($message));

        $this->assertSame($shouldKeepQueued ? [$message] : [], $this->queuedItems($consumer));
    }

    public static function libCurlFailureQueueBehaviorCases(): array
    {
        return [
            'network failure keeps batch queued' => ['network-failure', false, 0, 28, true],
            'server error keeps batch queued' => ['server-error', '{"status":0}', 500, 0, true],
            'rate limit keeps batch queued' => ['rate-limit', '{"status":0}', 429, 0, true],
            'bad request drops batch' => ['bad-request', '{"status":0}', 400, 0, false],
            'payload too large drops batch' => ['payload-too-large', '{"status":0}', 413, 0, false],
        ];
    }

    public static function destructDuringCooldownCases(): array
    {
        return [
            'destructor waits for cooldown' => [0, 1],
            'destructor retries once cooldown elapses' => [1, 2],
        ];
    }

    #[DataProvider('destructDuringCooldownCases')]
    public function testDestructDoesNotRepeatRetryWithinCooldown(int $secondsLater, int $expectedCalls): void
    {
        $message = $this->message('persistent-failure');
        $httpClient = new MockedHttpClient(
            'app.posthog.com',
            batchEndpointResponse: '{"status":0}',
            batchEndpointResponseCode: 503
        );
        $consumer = new LibCurl('test-key', ['batch_size' => 1, 'maximum_backoff_duration' => 100], $httpClient);
        $clock = new MockClock();
        $previousClock = Clock::get();
        Clock::set($clock);

        try {
            $this->assertFalse($consumer->capture($message));
            $clock->sleep($secondsLater);
            // Call the real destructor logic directly (as Client::shutdown() and PHP's own
            // garbage collector both do) without destroying the test's reference to $consumer.
            $consumer->__destruct();
        } finally {
            Clock::set($previousClock);
        }

        $this->assertCount($expectedCalls, $httpClient->calls);
        $this->assertSame([$message], $this->queuedItems($consumer));
    }

    public static function errorHandlerReentryCases(): array
    {
        return [
            'error handler captures' => ['capture'],
            'error handler flushes' => ['flush'],
        ];
    }

    #[DataProvider('errorHandlerReentryCases')]
    public function testErrorHandlerDuringFailingFlushDoesNotStartNestedFlush(string $handlerCall): void
    {
        $consumer = null;
        $nestedResult = null;
        $reported = $this->message('error-reported');
        $httpClient = $this->reentrantHttpClient(
            static function () use (&$consumer, &$nestedResult, $handlerCall, $reported): void {
                $nestedResult = 'capture' === $handlerCall ? $consumer->capture($reported) : $consumer->flush();
            },
            503
        );
        $consumer = new LibCurl('test-key', ['batch_size' => 1], $httpClient);
        $message = $this->message('first');

        $this->assertFalse($consumer->capture($message));

        $this->assertSame('capture' === $handlerCall, $nestedResult);
        $this->assertSame(1, $httpClient->attempts);
        $this->assertSame(
            'capture' === $handlerCall ? [$message, $reported] : [$message],
            $this->queuedItems($consumer)
        );
    }

    public function testEventsCapturedDuringSuccessfulFlushWaitForTheNextFlush(): void
    {
        $consumer = null;
        $reported = $this->message('error-reported');
        $httpClient = $this->reentrantHttpClient(
            static function () use (&$consumer, $reported): void {
                $consumer->capture($reported);
            },
            200
        );
        $consumer = new LibCurl('test-key', ['batch_size' => 1], $httpClient);

        $this->assertTrue($consumer->capture($this->message('first')));

        $this->assertSame(1, $httpClient->attempts);
        $this->assertSame([$reported], $this->queuedItems($consumer));
    }

    public function testFlushSuspendedInAFiberStopsWhenAnotherFlushDrainsTheQueue(): void
    {
        $consumer = new class ([], ['batch_size' => 1]) extends QueueConsumerTestConsumer {
            public function flushBatch($batch)
            {
                $result = parent::flushBatch($batch);
                if (null !== \Fiber::getCurrent() && 1 === count($this->flushedBatches)) {
                    \Fiber::suspend();
                }

                return $result;
            }
        };
        (new \ReflectionProperty(QueueConsumer::class, 'queue'))
            ->setValue($consumer, [$this->message('first'), $this->message('second')]);

        $fiber = new \Fiber(static fn () => $consumer->flush());
        $fiber->start();
        $this->assertTrue($consumer->flush());
        $fiber->resume();

        $this->assertTrue($fiber->getReturn());
        $this->assertSame([], $consumer->queuedItems());
        $this->assertNotContains([], $consumer->flushedBatches);
    }

    public static function overlappingFlushCases(): array
    {
        return [
            'first flush succeeds' => [200, false, ['d']],
            'first flush is rejected' => [400, false, ['d']],
            'first flush fails and can be retried' => [503, false, ['a', 'b', 'd']],
            'first flush throws' => [200, true, ['a', 'b', 'd']],
        ];
    }

    #[DataProvider('overlappingFlushCases')]
    public function testOverlappingFlushesNeitherLoseNorRepeatEvents(int $status, bool $throws, array $queued): void
    {
        $httpClient = $this->scriptedHttpClient([$status], static function (int $sent) use ($throws): void {
            if (1 === $sent) {
                \Fiber::suspend();
                if ($throws) {
                    throw new RuntimeException('send failed');
                }
            }
        });
        $consumer = new LibCurl('test-key', [], $httpClient);
        $consumer->enqueue($this->message('a'));
        $consumer->enqueue($this->message('b'));
        $fiber = new \Fiber(static function () use ($consumer): bool {
            try {
                return $consumer->flush();
            } catch (RuntimeException) {
                return false;
            }
        });
        $fiber->start();

        $consumer->enqueue($this->message('c'));
        $this->assertTrue($consumer->flush());
        $consumer->enqueue($this->message('d'));
        $fiber->resume();

        $this->assertSame(200 === $status && !$throws, $fiber->getReturn());
        $this->assertSame($queued, array_column($this->queuedItems($consumer), 'event'));
        $this->assertTrue($consumer->flush());
        $this->assertSame([['a', 'b'], ['c'], $queued], $httpClient->batches);
        $this->assertSame([], $this->queuedItems($consumer));
    }

    public function testOverlappingFlushDoesNotDisturbASplitBatch(): void
    {
        $httpClient = $this->scriptedHttpClient([], static function (int $sent): void {
            if (1 === $sent) {
                \Fiber::suspend();
            }
        });
        $consumer = $this->consumerWithOversizedBatch($httpClient);
        $fiber = new \Fiber(static fn () => $consumer->flush());
        $fiber->start();

        $consumer->enqueue($this->message('e'));
        $this->assertTrue($consumer->flush());
        $fiber->resume();

        $this->assertTrue($fiber->getReturn());
        $this->assertSame([['a', 'b'], ['e'], ['c', 'd']], $httpClient->batches);
        $this->assertSame([], $this->queuedItems($consumer));
    }

    public function testCapturesDuringASuspendedFlushWaitForTheirOwnBatchOrInterval(): void
    {
        $previousClock = Clock::get();
        $clock = new MockClock();
        Clock::set($clock);

        try {
            $httpClient = $this->scriptedHttpClient([], static function (int $sent): void {
                if (1 === $sent) {
                    \Fiber::suspend();
                }
            });
            $consumer = new LibCurl('test-key', ['batch_size' => 3, 'flush_interval_seconds' => 5], $httpClient);
            $consumer->enqueue($this->message('a'));
            $clock->sleep(6);
            $fiber = new \Fiber(fn () => $consumer->enqueue($this->message('b')));
            $fiber->start();
            $this->assertSame([['a', 'b']], $httpClient->batches);

            foreach (['c', 'd', 'e', 'f'] as $event) {
                $consumer->enqueue($this->message($event));
            }
            $this->assertSame([['a', 'b'], ['c', 'd', 'e']], $httpClient->batches);

            $clock->sleep(6);
            $consumer->enqueue($this->message('g'));
            $fiber->resume();

            $this->assertSame([['a', 'b'], ['c', 'd', 'e'], ['f', 'g']], $httpClient->batches);
            $this->assertSame([], $this->queuedItems($consumer));
        } finally {
            Clock::set($previousClock);
        }
    }

    public static function flushIntervalDuringOverlapCases(): array
    {
        return [
            'capture after a slow flush gets a full interval' => [6, 4, 1, false, ['b', 'c']],
            'finished flush does not restart the interval' => [1, 3, 2, false, ['b', 'c']],
            'events of a flush that throws are sent with the waiting ones' => [1, 3, 2, true, ['a', 'b', 'c']],
        ];
    }

    #[DataProvider('flushIntervalDuringOverlapCases')]
    public function testFlushIntervalOnlyCountsEventsThatNoFlushHasClaimed(
        int $beforeCapture,
        int $beforeResume,
        int $afterResume,
        bool $throws,
        array $lastBatch
    ): void {
        $previousClock = Clock::get();
        $clock = new MockClock();
        Clock::set($clock);

        try {
            $httpClient = $this->scriptedHttpClient([], static function (int $sent) use ($throws): void {
                if (1 === $sent) {
                    \Fiber::suspend();
                    if ($throws) {
                        throw new RuntimeException('send failed');
                    }
                }
            });
            $consumer = new LibCurl('test-key', ['flush_interval_seconds' => 5], $httpClient);
            $consumer->enqueue($this->message('a'));
            $fiber = new \Fiber(static function () use ($consumer): void {
                try {
                    $consumer->flush();
                } catch (RuntimeException) {
                }
            });
            $fiber->start();

            $clock->sleep($beforeCapture);
            $consumer->enqueue($this->message('b'));
            $clock->sleep($beforeResume);
            $fiber->resume();
            $this->assertSame([['a']], $httpClient->batches);

            $clock->sleep($afterResume);
            $consumer->enqueue($this->message('c'));
            $this->assertSame([['a'], $lastBatch], $httpClient->batches);
        } finally {
            Clock::set($previousClock);
        }
    }

    public function testEventsOfAFlushThatThrowsAreSentAfterTheNextInterval(): void
    {
        $previousClock = Clock::get();
        $clock = new MockClock();
        Clock::set($clock);

        try {
            $httpClient = $this->scriptedHttpClient([], static function (int $sent): void {
                if (1 === $sent) {
                    throw new RuntimeException('send failed');
                }
            });
            $consumer = new LibCurl('test-key', ['flush_interval_seconds' => 5], $httpClient);
            $consumer->enqueue($this->message('a'));
            try {
                $consumer->flush();
                $this->fail('The error should reach the caller.');
            } catch (RuntimeException) {
            }

            $clock->sleep(5);
            $consumer->enqueue($this->message('b'));
            $this->assertSame([['a'], ['a', 'b']], $httpClient->batches);
        } finally {
            Clock::set($previousClock);
        }
    }

    public function testRejectedFlushDoesNotEndARetryCooldownStartedByAnother(): void
    {
        $httpClient = $this->scriptedHttpClient([400, 503], static function (int $sent): void {
            if (1 === $sent) {
                \Fiber::suspend();
            }
        });
        $consumer = new LibCurl('test-key', ['batch_size' => 1], $httpClient);
        $fiber = new \Fiber(fn () => $consumer->enqueue($this->message('a')));
        $fiber->start();
        $consumer->enqueue($this->message('b'));
        $fiber->resume();

        $consumer->enqueue($this->message('c'));

        $this->assertSame([['a'], ['b']], $httpClient->batches);
        $this->assertSame(['b', 'c'], array_column($this->queuedItems($consumer), 'event'));
    }

    public function testRejectedRetryEndsItsOwnCooldown(): void
    {
        $httpClient = $this->scriptedHttpClient([503, 400]);
        $consumer = new LibCurl('test-key', ['batch_size' => 1], $httpClient);
        $consumer->enqueue($this->message('a'));
        $consumer->flush();

        $consumer->enqueue($this->message('b'));

        $this->assertSame([['a'], ['a'], ['b']], $httpClient->batches);
    }

    public function testSubclassThatWrapsFlushCanStillOverlap(): void
    {
        $httpClient = $this->scriptedHttpClient([], static function (int $sent): void {
            if (1 === $sent) {
                \Fiber::suspend();
            }
        });
        $consumer = new class ('test-key', [], $httpClient) extends LibCurl {
            public function flush()
            {
                return parent::flush();
            }
        };
        $consumer->enqueue($this->message('a'));
        $fiber = new \Fiber(static fn () => $consumer->flush());
        $fiber->start();
        $consumer->enqueue($this->message('b'));

        $this->assertTrue($consumer->flush());
        $fiber->resume();

        $this->assertSame([['a'], ['b']], $httpClient->batches);
    }

    public function testEventsAlreadySentByASuspendedFlushDoNotDelayNewOnes(): void
    {
        $httpClient = $this->scriptedHttpClient([], static function (int $sent): void {
            if (2 === $sent) {
                \Fiber::suspend();
            }
        });
        $consumer = new LibCurl('test-key', ['batch_size' => 2], $httpClient);
        (new \ReflectionProperty(QueueConsumer::class, 'queue'))
            ->setValue($consumer, array_map($this->message(...), ['a', 'b', 'c', 'd']));
        $fiber = new \Fiber(static fn () => $consumer->flush());
        $fiber->start();

        $consumer->enqueue($this->message('e'));
        $this->assertSame([['a', 'b'], ['c', 'd']], $httpClient->batches);
        $consumer->enqueue($this->message('f'));
        $this->assertSame([['a', 'b'], ['c', 'd'], ['e', 'f']], $httpClient->batches);
        $fiber->resume();

        $this->assertSame([], $this->queuedItems($consumer));
    }

    public function testFlushResumedAfterTheDestructorLeavesTheQueueAlone(): void
    {
        $httpClient = $this->scriptedHttpClient([], static function (int $sent): void {
            if (1 === $sent) {
                \Fiber::suspend();
            }
        });
        $consumer = $this->consumerWithOversizedBatch($httpClient);
        $fiber = new \Fiber(static fn () => $consumer->flush());
        $fiber->start();

        $consumer->__destruct();
        $consumer->enqueue($this->message('later'));
        $fiber->resume();

        $this->assertSame([['a', 'b'], ['a', 'b'], ['c', 'd']], $httpClient->batches);
        $this->assertSame(['later'], array_column($this->queuedItems($consumer), 'event'));
    }

    public static function abandonedFlushCases(): array
    {
        return [
            'still suspended at shutdown' => ['suspend', ['first', 'first']],
            'exit during a send' => ['exit', ['first', 'first']],
            'fatal error during a send' => ['fatal', ['first', 'first,$exception']],
            'fatal error that frees nothing' => ['fatal-in-place', ['first', 'first,$exception']],
            'fatal user error during a send' => ['user-error', ['first', 'first,$exception']],
            'fatal user error while suspended' => ['suspend-user-error', ['first', 'first']],
        ];
    }

    #[DataProvider('abandonedFlushCases')]
    public function testFlushCutShortByExitOrFatalErrorDoesNotBlockTheShutdownFlush(
        string $mode,
        array $expectedBatches
    ): void {
        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fixtures/abandoned-flush.php') . ' '
                . $mode . ' 2>/dev/null',
            $output
        );

        $this->assertSame($expectedBatches, array_values(array_filter(
            $output,
            static fn (string $line): bool => str_starts_with($line, 'first')
        )));
    }

    private function reentrantHttpClient(Closure $duringSend, int $status): HttpClient
    {
        return new class ($duringSend, $status) extends HttpClient {
            public int $attempts = 0;

            public function __construct(private Closure $duringSend, private int $status)
            {
            }

            public function sendRequest(
                string $path,
                ?string $payload,
                array $extraHeaders = [],
                array $requestOptions = []
            ): HttpResponse {
                if (++$this->attempts > 20) {
                    throw new RuntimeException('flush() kept sending events queued during the flush');
                }
                ($this->duringSend)();

                return new HttpResponse(200 === $this->status ? '{"status":1}' : '{"status":0}', $this->status);
            }
        };
    }

    /** Answers with each status in turn, then with 200. */
    private function scriptedHttpClient(array $statuses, ?Closure $duringSend = null): HttpClient
    {
        return new class ($statuses, $duringSend) extends HttpClient {
            public array $batches = [];

            public function __construct(private array $statuses, private ?Closure $duringSend)
            {
            }

            public function sendRequest(
                string $path,
                ?string $payload,
                array $extraHeaders = [],
                array $requestOptions = []
            ): HttpResponse {
                $this->batches[] = array_column(json_decode($payload, true)['batch'], 'event');
                $status = array_shift($this->statuses) ?? 200;
                if (null !== $this->duringSend) {
                    ($this->duringSend)(count($this->batches));
                }

                return new HttpResponse('{"status":1}', $status);
            }
        };
    }

    private function consumerWithOversizedBatch(HttpClient $httpClient): LibCurl
    {
        $consumer = new LibCurl('test-key', [], $httpClient);
        foreach (['a', 'b', 'c', 'd'] as $event) {
            $consumer->enqueue(['properties' => ['data' => str_repeat('x', 400_000)]] + $this->message($event));
        }

        return $consumer;
    }

    private function sentBatches(MockedHttpClient $httpClient): array
    {
        return array_map(
            static fn (array $call): array => array_column(json_decode($call['payload'], true)['batch'], 'event'),
            $httpClient->calls ?? []
        );
    }

    private function message(string $event): array
    {
        return [
            'event' => $event,
            'library' => 'posthog-php',
            'library_version' => 'test',
        ];
    }

    private function queuedItems($consumer): array
    {
        $reflection = new \ReflectionClass(QueueConsumer::class);
        $queueProperty = $reflection->getProperty('queue');

        return $queueProperty->getValue($consumer);
    }
}
