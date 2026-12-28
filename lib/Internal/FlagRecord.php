<?php

namespace PostHog\Internal;

use PostHog\EvaluatedFlagRecord;
use stdClass;
use WeakMap;

/**
 * One flag record of a `/flags` response, as this SDK read it.
 *
 * A `/flags?v=4` record carries one typed `value` instead of `enabled` and `variant`, plus a
 * structured reason and rule metadata. A record without `value` comes from an older server: its
 * value is `variant`, or `enabled` when there is no variant, and its config version is 1.
 *
 * `$enabled`, `$variant` and `$payload` are the legacy rendering of the value, which the existing
 * getters and events use. The typed fields are kept for later use and are not public API.
 *
 * @internal
 */
final class FlagRecord
{
    /** @var WeakMap<EvaluatedFlagRecord, self>|null */
    private static ?WeakMap $kept = null;

    /**
     * @param bool|string|int|float|stdClass|null $value Typed value. Null when the flag has none,
     *     failed at v4, or could not be read.
     * @param mixed $payload Payload as sent, or a number or object value encoded as JSON.
     * @param bool $failed Whether the flag failed to evaluate, or its record could not be read.
     * @param string|null $unreadableField Wire path of the field with the wrong JSON type that made
     *     the record unreadable, such as `metadata.id`. Null for a readable record.
     */
    private function __construct(
        public readonly string $key,
        public readonly bool $enabled = false,
        public readonly ?string $variant = null,
        public readonly mixed $payload = null,
        public readonly bool|string|int|float|stdClass|null $value = null,
        public readonly bool $failed = false,
        public readonly ?string $unreadableField = null,
        public readonly ?string $reasonCode = null,
        public readonly ?int $conditionIndex = null,
        public readonly ?string $reasonDescription = null,
        public readonly ?int $id = null,
        public readonly ?int $version = null,
        public readonly ?string $description = null,
        public readonly ?bool $hasExperiment = null,
        public readonly ?int $configVersion = null,
        public readonly ?string $ruleType = null,
        public readonly ?string $ruleId = null,
        public readonly ?string $variantKey = null,
        public readonly ?bool $forcedVariant = null,
    ) {
    }

    /**
     * Read one record. A known field with the wrong JSON type makes only this record unreadable:
     * it reads as a disabled flag. Unknown fields are ignored, and a null field reads as absent.
     *
     * @param string $key The record's map key, which is the flag key.
     * @param mixed $raw The record, decoded with JSON objects as stdClass so that `{}` and `[]` differ.
     */
    public static function read(string $key, mixed $raw): self
    {
        try {
            return self::parse($key, $raw);
        } catch (UnreadableFieldException $e) {
            return new self($key, failed: true, unreadableField: $e->getMessage());
        }
    }

    /**
     * Keep the record a snapshot entry was read from. It is kept beside the entry, not on it, so
     * that the entry's constructor and properties stay as they are.
     */
    public static function keepFor(EvaluatedFlagRecord $entry, self $record): void
    {
        self::$kept ??= new WeakMap();
        self::$kept[$entry] = $record;
    }

    /** The record a snapshot entry was read from, or null for a locally evaluated flag. */
    public static function keptFor(EvaluatedFlagRecord $entry): ?self
    {
        return self::$kept[$entry] ?? null;
    }

    /** Whether a raw record comes from a server that does not send typed values. */
    public static function isUntyped(mixed $raw): bool
    {
        return $raw instanceof stdClass && !property_exists($raw, 'value');
    }

    /** Whether the server reported that it could not evaluate the flag. */
    public function failedOnServer(): bool
    {
        return $this->failed && $this->unreadableField === null;
    }

    /** The value the existing getters return. */
    public function legacyValue(): bool|string
    {
        return $this->variant ?? $this->enabled;
    }

    /**
     * The record in the shape responses had before `/flags?v=4`. An unreadable record is a plain
     * disabled flag there.
     *
     * @return array<string, mixed>
     */
    public function toLegacyArray(): array
    {
        $detail = [
            'key' => $this->key,
            'enabled' => $this->enabled,
            'variant' => $this->variant,
            'reason' => [
                'code' => $this->reasonCode,
                'condition_index' => $this->conditionIndex,
                'description' => $this->reasonDescription,
            ],
            'metadata' => [
                'id' => $this->id,
                'version' => $this->version,
                'description' => $this->description,
                'payload' => $this->payload,
            ],
        ];
        if ($this->hasExperiment !== null) {
            $detail['metadata']['has_experiment'] = $this->hasExperiment;
        }
        if ($this->failedOnServer()) {
            $detail['failed'] = true;
        }

        return $detail;
    }

    private static function parse(string $key, mixed $raw): self
    {
        if (!$raw instanceof stdClass) {
            throw new UnreadableFieldException('record');
        }

        // The map key is the flag key, so a different string here is ignored.
        self::string($raw, 'key');
        $failed = self::bool($raw, 'failed') === true;
        $reason = self::object($raw, 'reason');
        $metadata = self::object($raw, 'metadata');
        $payload = FlagsResponse::toArray($metadata->payload ?? null);
        $typed = !self::isUntyped($raw);

        if ($typed) {
            $value = self::value($raw->value);
            if ($failed) {
                // A failed record has no value or payload, whatever it carries.
                $value = null;
                $payload = null;
            }
            $variant = is_string($value) ? $value : null;
            $enabled = $value !== null && $value !== false;
            if ($value instanceof stdClass || is_int($value) || is_float($value)) {
                // A number or object is its own payload; one sent with it is ignored.
                $payload = json_encode(
                    $value,
                    JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                if ($payload === false) {
                    // A number such as 1e999 decodes to INF, which has no JSON encoding.
                    throw new UnreadableFieldException('value');
                }
            }
            // Checked like every known field, but not kept.
            self::int($metadata, 'experiment_id', 'metadata.');
        } else {
            $variant = self::string($raw, 'variant');
            $enabled = self::bool($raw, 'enabled') ?? false;
            $value = $variant ?? $enabled;
        }

        return new self(
            key: $key,
            enabled: $enabled,
            variant: $variant,
            payload: $payload,
            value: $value,
            failed: $failed,
            reasonCode: self::string($reason, 'code', 'reason.'),
            conditionIndex: self::int($reason, 'condition_index', 'reason.'),
            reasonDescription: self::string($reason, 'description', 'reason.'),
            id: self::int($metadata, 'id', 'metadata.'),
            version: self::int($metadata, 'version', 'metadata.'),
            description: self::string($metadata, 'description', 'metadata.'),
            hasExperiment: self::bool($metadata, 'has_experiment', 'metadata.'),
            // An older record has config version 1, and any rule context in it is ignored.
            configVersion: $typed ? self::int($metadata, 'config_version', 'metadata.') : 1,
            ruleType: $typed ? self::string($metadata, 'rule_type', 'metadata.') : null,
            ruleId: $typed ? self::string($metadata, 'rule_id', 'metadata.') : null,
            variantKey: $typed ? self::string($metadata, 'variant_key', 'metadata.') : null,
            forcedVariant: $typed ? self::bool($metadata, 'forced_variant', 'metadata.') : null,
        );
    }

    private static function value(mixed $value): bool|string|int|float|stdClass|null
    {
        if (is_array($value)) {
            throw new UnreadableFieldException('value');
        }

        return $value;
    }

    private static function string(?stdClass $parent, string $name, string $path = ''): ?string
    {
        $value = $parent->$name ?? null;
        if ($value !== null && !is_string($value)) {
            throw new UnreadableFieldException($path . $name);
        }

        return $value;
    }

    private static function bool(?stdClass $parent, string $name, string $path = ''): ?bool
    {
        $value = $parent->$name ?? null;
        if ($value !== null && !is_bool($value)) {
            throw new UnreadableFieldException($path . $name);
        }

        return $value;
    }

    private static function int(?stdClass $parent, string $name, string $path = ''): ?int
    {
        $value = $parent->$name ?? null;
        // JSON has one number type, so 2.0 is an integer. Beyond 2^53 a float no longer names one.
        if (is_float($value) && floor($value) === $value && abs($value) <= 2 ** 53) {
            $value = (int) $value;
        }
        if ($value !== null && !is_int($value)) {
            throw new UnreadableFieldException($path . $name);
        }

        return $value;
    }

    private static function object(stdClass $parent, string $name): ?stdClass
    {
        $value = $parent->$name ?? null;
        if ($value !== null && !$value instanceof stdClass) {
            throw new UnreadableFieldException($name);
        }

        return $value;
    }
}
