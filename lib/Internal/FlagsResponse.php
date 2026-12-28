<?php

namespace PostHog\Internal;

use stdClass;

/**
 * A decoded `/flags` response: the body in the shape the SDK's getters return, and the flag
 * records it was read from.
 *
 * @internal
 */
final class FlagsResponse
{
    /**
     * @param array<string, mixed> $body Response body. Its `flags`, `featureFlags` and
     *     `featureFlagPayloads` have the shape they had before `/flags?v=4`.
     * @param array<array-key, FlagRecord> $records Flag records by flag key.
     * @param bool $withoutTypedValues Whether a record has no typed value, so the server may not
     *     support `/flags?v=4`.
     */
    public function __construct(
        public readonly array $body,
        public readonly array $records = [],
        public readonly bool $withoutTypedValues = false,
    ) {
    }

    /** Read a response body, or return null when it is not a JSON object or array. */
    public static function fromJson(string $json): ?self
    {
        $decoded = json_decode($json);
        if ($decoded instanceof stdClass) {
            $decoded = get_object_vars($decoded);
        }
        if (!is_array($decoded)) {
            return null;
        }

        $rawFlags = $decoded['flags'] ?? null;
        $rawFlags = $rawFlags instanceof stdClass ? get_object_vars($rawFlags) : [];
        if ($rawFlags === []) {
            $body = self::toArray($decoded);
            return new self($body, withoutTypedValues: !empty($body['featureFlags']));
        }
        unset($decoded['flags']);
        $body = self::toArray($decoded);

        $records = [];
        $withoutTypedValues = false;
        $body['flags'] = [];
        $body['featureFlags'] = [];
        $body['featureFlagPayloads'] = [];
        foreach ($rawFlags as $key => $raw) {
            $record = FlagRecord::read((string) $key, $raw);
            $records[$key] = $record;

            // A readable older record already has the legacy shape, so it is kept as sent.
            $untyped = FlagRecord::isUntyped($raw);
            $withoutTypedValues = $withoutTypedValues || $untyped;
            $body['flags'][$key] = $untyped && $record->unreadableField === null
                ? self::toArray($raw)
                : $record->toLegacyArray();

            // Flags the server failed to evaluate have no value.
            if ($record->failedOnServer()) {
                continue;
            }
            $body['featureFlags'][$key] = $record->legacyValue();
            if ($record->payload !== null) {
                $body['featureFlagPayloads'][$key] = $record->payload;
            }
        }

        return new self($body, $records, $withoutTypedValues);
    }

    /** Convert decoded JSON objects to associative arrays, as `json_decode($json, true)` does. */
    public static function toArray(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::toArray(...), $value) : $value;
    }
}
