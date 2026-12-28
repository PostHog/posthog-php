<?php

namespace PostHog\Internal;

use stdClass;

/**
 * A decoded `/flags` response: the values the SDK's getters return, and the flag records they were
 * read from.
 *
 * @internal
 */
final class FlagsResponse
{
    /**
     * @param array<string, mixed> $body Response body. `featureFlags` and `featureFlagPayloads` have
     *     the shape they had before `/flags?v=4`. `flags` is empty here: see `legacyBody()`.
     * @param array<array-key, FlagRecord> $records Flag records by flag key.
     * @param bool $withoutTypedValues Whether a record has no typed value, so the server may not
     *     support `/flags?v=4`.
     * @param array<array-key, mixed> $rawFlags Flag records as decoded, by flag key.
     */
    private function __construct(
        public readonly array $body,
        public readonly array $records = [],
        public readonly bool $withoutTypedValues = false,
        private readonly array $rawFlags = [],
    ) {
    }

    /** The response of a request that was not sent or failed. */
    public static function empty(): self
    {
        return new self(['featureFlags' => [], 'featureFlagPayloads' => [], 'flags' => []]);
    }

    /** Read a response body, or return null when it is not a JSON object or array. */
    public static function fromJson(string $json): ?self
    {
        $body = json_decode($json);
        if ($body instanceof stdClass) {
            $body = get_object_vars($body);
        }
        if (!is_array($body)) {
            return null;
        }

        $rawFlags = $body['flags'] ?? null;
        $rawFlags = $rawFlags instanceof stdClass ? get_object_vars($rawFlags) : [];
        if ($rawFlags === []) {
            $body = self::toArray($body);
            return new self($body, withoutTypedValues: !empty($body['featureFlags']));
        }

        $records = [];
        $withoutTypedValues = false;
        $values = [];
        $payloads = [];
        foreach ($rawFlags as $key => $raw) {
            $record = FlagRecord::read((string) $key, $raw);
            $records[$key] = $record;
            $withoutTypedValues = $withoutTypedValues || FlagRecord::isUntyped($raw);

            // Flags the server failed to evaluate have no value.
            if ($record->failed) {
                continue;
            }
            $values[$key] = $record->legacyValue();
            if ($record->payload !== null) {
                $payloads[$key] = $record->payload;
            }
        }

        $body['flags'] = [];
        $body['featureFlags'] = $values;
        $body['featureFlagPayloads'] = $payloads;

        return new self(self::toArray($body), $records, $withoutTypedValues, $rawFlags);
    }

    /**
     * The body with its `flags` in the shape they had before `/flags?v=4`. Only `Client::flags()`
     * returns them, so they are built on demand.
     *
     * @return array<string, mixed>
     */
    public function legacyBody(): array
    {
        $body = $this->body;
        foreach ($this->records as $key => $record) {
            $raw = $this->rawFlags[$key];
            // A readable older record already has that shape, so it is returned as sent.
            $body['flags'][$key] = FlagRecord::isUntyped($raw) && !$record->isUnreadable()
                ? self::toArray($raw)
                : $record->toLegacyArray();
        }

        return $body;
    }

    /** Convert decoded JSON objects to associative arrays, as `json_decode($json, true)` does. */
    public static function toArray(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            if ($item instanceof stdClass || is_array($item)) {
                $value[$key] = self::toArray($item);
            }
        }

        return $value;
    }
}
