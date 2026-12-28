<?php

namespace PostHog;

use PostHog\Internal\JsonEncoder;
use Symfony\Component\Clock\Clock;
use Throwable;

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
    private $flushing = false;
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
    }

    /**
     * Flush queued messages when the consumer is destroyed.
     */
    public function __destruct()
    {
        if ($this->inRetryCooldown()) {
            return;
        }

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
     * @return bool True when all queued batches were sent successfully.
     */
    public function flush()
    {
        if ($this->flushRunning()) {
            return false;
        }

        $this->flushing = true;
        try {
            $remaining = count($this->queue);
            $success = true;
            $droppedEvent = false;
            $splitSizes = [];

            while ($remaining > 0 && $this->queue && $success) {
                $batchSize = min($splitSizes[0] ?? $this->batch_size, $remaining);
                $batch = array_slice($this->queue, 0, $batchSize);
                $result = $this->flushBatch($batch);
                $tooLarge = self::FLUSH_BATCH_PAYLOAD_TOO_LARGE === $result;

                if ($tooLarge && count($batch) > 1) {
                    array_splice($splitSizes, 0, 1, $this->splitOversizedBatch($batch));
                    continue;
                }

                array_shift($splitSizes);
                $success = true === $result || $tooLarge;

                $this->retry_cooldown_until = self::FLUSH_BATCH_RETRYABLE_FAILURE === $result
                    ? $this->now() + $this->maximum_backoff_duration / 1000
                    : null;

                if ($success || self::FLUSH_BATCH_RETRYABLE_FAILURE !== $result) {
                    array_splice($this->queue, 0, $batchSize);
                    $remaining -= $batchSize;
                }

                if ($tooLarge) {
                    $droppedEvent = true;
                    $this->handleError(0, "Dropped an event larger than " . self::MAX_BATCH_PAYLOAD_SIZE_HUMAN);
                }
            }
        } finally {
            $this->flushing = false;
        }

        $this->resetFlushTimer();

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

        $wasEmpty = $count === 0;
        $count = array_push($this->queue, $item);

        if ($wasEmpty) {
            $this->resetFlushTimer();
        }

        if ($this->flushRunning() || $this->inRetryCooldown()) {
            return true;
        }

        if ($this->flush_interval === 0.0 || $count >= $this->batch_size || $this->flushIntervalElapsed()) {
            return $this->flush(); // return ->flush() result: true on success
        }

        return true;
    }

    private function resetFlushTimer(): void
    {
        $this->flush_after = count($this->queue) > 0 && $this->flush_interval > 0
            ? $this->now() + $this->flush_interval
            : null;
    }

    private function flushRunning(): bool
    {
        if (!$this->flushing) {
            return false;
        }

        // PHP skips `finally` on exit() and fatal errors, so the flag can be stale.
        // Trust it only while a flush() on this consumer is still on the stack.
        $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS);
        foreach (array_slice($frames, 2) as $frame) {
            if (($frame['object'] ?? null) === $this && $frame['function'] === 'flush') {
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
