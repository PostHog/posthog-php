<?php

namespace PostHog;

use PostHog\Internal\JsonEncoder;
use Symfony\Component\Clock\Clock;
use Throwable;
use WeakMap;

/**
 * Base class for consumers that batch messages before delivery.
 *
 * PHP has no portable in-process background timer, so flush_interval_seconds is enforced
 * opportunistically when another message is enqueued. Explicit flushes and
 * destruction still drain pending messages immediately.
 *
 * @internal
 */
abstract class QueueConsumer extends Consumer
{
    use HttpRetryPolicy;

    protected const MAX_BATCH_PAYLOAD_SIZE = 1024 * 1024; // 1MB
    protected const MAX_BATCH_PAYLOAD_SIZE_HUMAN = (self::MAX_BATCH_PAYLOAD_SIZE / 1024) . 'KB';

    // flushBatch() returns this when the batch may succeed later and should remain queued.
    protected const FLUSH_BATCH_RETRYABLE_FAILURE = 'retryable_failure';

    // flushBatch() returns this when retrying the same batch would block the queue.
    protected const FLUSH_BATCH_NON_RETRYABLE_FAILURE = 'non_retryable_failure';

    // flushBatch() returns this when the payload is over the size limit, so nothing was sent.
    protected const FLUSH_BATCH_PAYLOAD_TOO_LARGE = 'payload_too_large';

    protected $type = "QueueConsumer";

    protected $queue;
    protected $max_queue_size = 10000;
    protected $batch_size = 100;
    protected $flush_interval = 5.0;
    protected $flush_after = null;
    protected $retry_cooldown_until = null;

    /** @var WeakMap<object, array<int, mixed>> Queued events each running flush has claimed, by queue key. */
    private WeakMap $claims;

    protected $maximum_backoff_duration = 10000;    // Set maximum waiting limit to 10s
    protected $host = "us.i.posthog.com";
    protected $compress_request = false;

    /**
     * Store our api key and options as part of this consumer
     * @param string $apiKey
     * @param array $options Consumer options.
     */
    public function __construct($apiKey, $options = array())
    {
        parent::__construct($apiKey, $options);

        if (isset($options["max_queue_size"])) {
            $this->max_queue_size = $options["max_queue_size"];
        }

        if (isset($options["batch_size"]) && (int) $options["batch_size"] > 0) {
            $this->batch_size = (int) $options["batch_size"];
        }

        if (isset($options["flush_interval_seconds"])) {
            $flushInterval = $options["flush_interval_seconds"];
            if (is_int($flushInterval) || is_float($flushInterval)) {
                $flushInterval = (float) $flushInterval;
                if (is_finite($flushInterval) && $flushInterval >= 0) {
                    $this->flush_interval = $flushInterval;
                }
            }
        }

        if (isset($options["maximum_backoff_duration"])) {
            $this->maximum_backoff_duration = (int) $options["maximum_backoff_duration"];
        }

        if (isset($options["host"])) {
            $this->host = $options["host"];

            if ($this->host && preg_match("/^https?:\\/\\//i", $this->host)) {
                $this->options['ssl'] = substr($this->host, 0, 5) == 'https';
                $this->host = preg_replace("/^https?:\\/\\//i", "", $this->host);
            }
        }

        if (isset($options["compress_request"])) {
            $this->compress_request = is_bool($options["compress_request"])
                ? $options["compress_request"]
                : (bool) json_decode($options["compress_request"]);
        }

        $this->queue = array();
        $this->claims = new WeakMap();
    }

    /**
     * Flush queued messages when the consumer is destroyed.
     */
    public function __destruct()
    {
        if ($this->inRetryCooldown()) {
            return;
        }

        // A flush still suspended in a Fiber by now will not finish, so send its events here.
        $this->claims = new WeakMap();

        try {
            $this->flush();
        } catch (Throwable $throwable) {
            error_log('[PostHog][' . $this->type . '] Flush failed during destruction: ' . $throwable->getMessage());
        }
    }

    /**
     * Captures a user action
     *
     * @param array<string, mixed> $message Event payload.
     * @return bool Whether the capture call succeeded.
     */
    public function capture(array $message)
    {
        return $this->enqueue($message);
    }

    /**
     * Tags properties about the user.
     *
     * @param array<string, mixed> $message Identify payload.
     * @return bool Whether the identify call succeeded.
     */
    public function identify(array $message)
    {
        return $this->enqueue($message);
    }

    /**
     * Aliases from one user id to another
     *
     * @param array<string, mixed> $message Alias payload.
     * @return bool Whether the alias call succeeded.
     */
    public function alias(array $message)
    {
        return $this->enqueue($message);
    }

    /**
     * Flushes our queue of messages by batching them to the server.
     *
     * A batch over the payload size limit is sent as several smaller ones. An event that is over the
     * limit on its own is reported and dropped, and the events after it are still sent.
     *
     * Flushes can overlap when one is suspended in a Fiber or coroutine. Each one only sends the events
     * that no other flush has claimed.
     *
     * @return bool True when all batches claimed by this flush were sent successfully.
     */
    public function flush()
    {
        if ($this->flushRunning()) {
            return false;
        }

        if ($this->fatalErrorRaised()) {
            // It ends every flush, without running `finally` and maybe without freeing $claim.
            $this->claims = new WeakMap();
        }

        // Events stay in the queue until they are sent, so exit() or a fatal error does not lose them.
        // exit() also skips `finally`, but it frees $claim, which removes the claim from the WeakMap.
        $claim = new \stdClass();
        $pending = $this->unclaimedEvents();
        $this->claims[$claim] = $pending;
        $this->flush_after = null;
        $cooldown = $this->retry_cooldown_until;

        try {
            $success = true;
            $droppedEvent = false;
            $splitSizes = [];

            while ($pending && $success) {
                $batch = array_slice($pending, 0, $splitSizes[0] ?? $this->batch_size, true);
                $result = $this->flushBatch(array_values($batch));
                if (!isset($this->claims[$claim])) {
                    return true === $result; // The destructor has taken over these events.
                }
                $tooLarge = self::FLUSH_BATCH_PAYLOAD_TOO_LARGE === $result;

                if ($tooLarge && count($batch) > 1) {
                    array_splice($splitSizes, 0, 1, $this->splitOversizedBatch($batch));
                    continue;
                }

                array_shift($splitSizes);
                $success = true === $result || $tooLarge;

                if (self::FLUSH_BATCH_RETRYABLE_FAILURE === $result) {
                    $this->retry_cooldown_until = $this->now() + $this->maximum_backoff_duration / 1000;
                } elseif (true === $result || $this->retry_cooldown_until === $cooldown) {
                    // Without a success, leave a cooldown that an overlapping flush has started.
                    $this->retry_cooldown_until = null;
                }

                if ($success || self::FLUSH_BATCH_RETRYABLE_FAILURE !== $result) {
                    foreach ($batch as $key => $message) {
                        unset($pending[$key], $this->queue[$key]);
                    }
                    $this->claims[$claim] = $pending;
                }

                if ($tooLarge) {
                    $droppedEvent = true;
                    $this->handleError(0, "Dropped an event larger than " . self::MAX_BATCH_PAYLOAD_SIZE_HUMAN);
                }
            }
        } finally {
            unset($this->claims[$claim]);
            if (count($this->claims) === 0) {
                $this->queue = array_values($this->queue);
            }
            if ($this->unclaimedCount() > 0) {
                $this->startFlushTimer();
            }
        }

        return $success && !$droppedEvent;
    }

    /**
     * Plan smaller batches for a batch that is over the payload size limit.
     *
     * Events are only measured here, so batches within the limit are still encoded just once.
     *
     * @param array<int, array<string, mixed>> $batch Batch of at least two messages.
     * @return array<int, int> Number of messages in each smaller batch, in order.
     */
    private function splitOversizedBatch(array $batch): array
    {
        $envelopeBytes = strlen((string) JsonEncoder::encode($this->payload([])));
        $sizes = [];
        $bytes = self::MAX_BATCH_PAYLOAD_SIZE;

        foreach ($batch as $message) {
            $messageBytes = strlen((string) JsonEncoder::encode($message)) + 1; // 1 for the comma
            if ($bytes + $messageBytes >= self::MAX_BATCH_PAYLOAD_SIZE) {
                $sizes[] = 0;
                $bytes = $envelopeBytes - 1; // The first message has no comma
            }
            $sizes[array_key_last($sizes)]++;
            $bytes += $messageBytes;
        }

        if (count($sizes) === 1) {
            // The JSON fits, but the transport made it larger. ForkCurl does when it escapes quotes.
            $half = intdiv(count($batch), 2);
            $sizes = [$half, count($batch) - $half];
        }

        if ($this->debug()) {
            error_log("[PostHog][" . $this->type . "] Splitting a batch larger than "
                . self::MAX_BATCH_PAYLOAD_SIZE_HUMAN . " into " . count($sizes) . " smaller batches");
        }

        return $sizes;
    }

    /**
     * Adds an item to our queue.
     * @param mixed $item Queue item to append.
     * @return bool Whether the call succeeded.
     */
    public function enqueue($item)
    {
        $count = count($this->queue);

        if ($count >= $this->max_queue_size && $this->retryCooldownExpired()) {
            $this->flush();
            $count = count($this->queue);
        }

        if ($count >= $this->max_queue_size) {
            return false;
        }

        $this->queue[] = $item;
        $this->startFlushTimer();

        if ($this->flushRunning() || $this->inRetryCooldown()) {
            return true;
        }

        if (
            $this->flush_interval === 0.0
            || $this->unclaimedCount() >= $this->batch_size
            || $this->flushIntervalElapsed()
        ) {
            return $this->flush(); // return ->flush() result: true on success
        }

        return true;
    }

    /** Start the interval for unclaimed events, unless it is already running. */
    private function startFlushTimer(): void
    {
        if ($this->flush_interval > 0) {
            $this->flush_after ??= $this->now() + $this->flush_interval;
        }
    }

    /** Captures run often, so this counts the unclaimed events without going through the queue. */
    private function unclaimedCount(): int
    {
        $count = count($this->queue);
        foreach ($this->claims as $claimed) {
            $count -= count($claimed);
        }

        return $count;
    }

    /** @return array<int, mixed> Queued events that no running flush has claimed, by queue key. */
    private function unclaimedEvents(): array
    {
        $claimed = [];
        foreach ($this->claims as $events) {
            $claimed += $events;
        }

        return $claimed ? array_diff_key($this->queue, $claimed) : $this->queue;
    }

    /** Whether this call comes from inside a flush, such as from `error_handler`. */
    private function flushRunning(): bool
    {
        if (count($this->claims) === 0) {
            return false;
        }

        // A claim can also belong to a flush suspended in another Fiber, which must not block this one.
        $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS);
        foreach (array_slice($frames, 2) as $frame) {
            if (
                ($frame['object'] ?? null) === $this
                && ($frame['class'] ?? null) === self::class // A subclass may wrap flush()
                && $frame['function'] === 'flush'
            ) {
                return true;
            }
        }

        return false;
    }

    private function fatalErrorRaised(): bool
    {
        $fatalErrors = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (in_array(error_get_last()['type'] ?? null, $fatalErrors, true)) {
            return true;
        }

        if (count($this->claims) === 0) {
            return false;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (
                ($frame['class'] ?? null) === ExceptionCapture::class
                && $frame['function'] === 'flushBeforeFatalError'
            ) {
                return true;
            }
        }

        return false;
    }

    private function flushIntervalElapsed(): bool
    {
        return $this->flush_after !== null && $this->now() >= $this->flush_after;
    }

    private function inRetryCooldown(): bool
    {
        return $this->retry_cooldown_until !== null && $this->now() < $this->retry_cooldown_until;
    }

    private function retryCooldownExpired(): bool
    {
        return $this->retry_cooldown_until !== null && !$this->inRetryCooldown();
    }

    private function now(): float
    {
        return (float) Clock::get()->now()->format('U.u');
    }

    /**
     * Encode a batch as the raw JSON request body.
     *
     * @param array<int, array<string, mixed>> $batch Batch of messages to encode.
     * @return string|false Encoded payload, or false when it cannot be encoded.
     */
    protected function encodeBatchPayload($batch)
    {
        $payload = JsonEncoder::encode($this->payload($batch));
        if (false === $payload) {
            $this->handleError(json_last_error(), "Failed to encode batch payload: " . json_last_error_msg());
            return false;
        }

        return $payload;
    }

    /**
     * Check a raw or transport-encoded payload against the batch size limit.
     *
     * @param string $payload Payload representation to measure.
     * @return bool Whether the payload reaches or exceeds the limit.
     */
    protected function payloadExceedsSizeLimit($payload)
    {
        return strlen($payload) >= self::MAX_BATCH_PAYLOAD_SIZE;
    }

    /**
     * Given a batch of messages the method returns
     * a valid payload.
     *
     * @param array<int, array<string, mixed>> $batch Batch of queued messages.
     * @return array{batch: array<int, array<string, mixed>>, api_key: string}
     */
    protected function payload($batch)
    {
        return array(
            "batch" => $batch,
            "api_key" => $this->apiKey,
        );
    }

    /**
     * Get the SDK user agent.
     *
     * @return string User agent in the form of {library_name}/{library_version}.
     */
    protected function userAgent(): string
    {
        return ($this->options['library_name'] ?? PostHog::LIBRARY)
            . '/' . ($this->options['library_version'] ?? PostHog::VERSION);
    }
}
