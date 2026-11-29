<?php

namespace PostHog;

/**
 * Snapshot of feature flag evaluations for a single distinct id.
 *
 * Created by Client::evaluateFlags(), this object lets callers read flag values, check enablement,
 * and pull payloads without paying additional /flags requests. Reads via isEnabled() and getFlag()
 * record access and trigger a deduped $feature_flag_called event; getFlagPayload() is silent.
 */
class FeatureFlagEvaluations
{
    /** @var array<string, bool> */
    private array $accessed;

    /**
     * Create a feature flag evaluation snapshot.
     *
     * @param string $distinctId Distinct ID the snapshot was evaluated for.
     * @param array<string, EvaluatedFlagRecord> $flags Evaluated flags keyed by flag key.
     * @param array<string, mixed> $groups Group identifiers used for evaluation.
     * @param FeatureFlagEvaluationsHost $host Owning host used to emit access events and warnings.
     * @param string|null $requestId Remote /flags request ID, when available.
     * @param int|null $evaluatedAt Remote evaluation timestamp, when available.
     * @param array<string, bool>|null $accessed Flags already accessed on this snapshot.
     * @param bool $errorsWhileComputing Whether the remote response reported computation errors.
     * @param bool $quotaLimited Whether the remote response was quota limited.
     * @param bool|null $disableGeoip Override GeoIP enrichment on access events; null uses the client setting.
     * @param array<string, string> $unresolvedFlags Flags local evaluation could not resolve, mapped to an
     *     UnresolvedFlagReason value.
     */
    public function __construct(
        private readonly string $distinctId,
        private readonly array $flags,
        private readonly array $groups,
        private readonly FeatureFlagEvaluationsHost $host,
        private readonly ?string $requestId = null,
        private readonly ?int $evaluatedAt = null,
        ?array $accessed = null,
        private readonly bool $errorsWhileComputing = false,
        private readonly bool $quotaLimited = false,
        private readonly ?bool $disableGeoip = null,
        private readonly array $unresolvedFlags = [],
    ) {
        $this->accessed = $accessed ?? [];
    }

    /**
     * Get the keys of all flags included in this snapshot.
     *
     * @return list<string>
     */
    public function getKeys(): array
    {
        return array_keys($this->flags);
    }

    /**
     * Flags that have a loaded local definition but that neither local evaluation nor a remote
     * fallback resolved, mapped to the reason local evaluation was inconclusive (an
     * UnresolvedFlagReason value). These flags are absent from getKeys(), and their accessors
     * return the missing-flag results. Reading this does not record access or fire an event.
     *
     * Always empty on snapshots returned by only() and onlyAccessed().
     *
     * @return array<string, string>
     */
    public function getUnresolvedFlags(): array
    {
        return $this->unresolvedFlags;
    }

    /**
     * Whether the flag is enabled for the snapshot's distinct id. Returns $defaultValue for keys
     * the snapshot holds no value for.
     *
     * @param string $key Feature flag key.
     * @param bool $defaultValue Returned when the snapshot has no value for $key: the flag is
     *     unknown, the flags request failed, or local evaluation stayed unresolved. A flag that
     *     has a value — including false — always wins over this default.
     * @return bool
     */
    public function isEnabled(string $key, bool $defaultValue = false): bool
    {
        $record = $this->flags[$key] ?? null;
        $this->recordAccess($key, $record);

        return $record?->enabled ?? $defaultValue;
    }

    /**
     * Returns the variant (string), enabled state (bool), or null for unknown keys.
     *
     * @param string $key Feature flag key.
     * @return bool|string|null
     */
    public function getFlag(string $key): bool|string|null
    {
        $record = $this->flags[$key] ?? null;
        $this->recordAccess($key, $record);

        if ($record === null) {
            return null;
        }

        return $record->getValue();
    }

    /**
     * Returns the decoded payload for a flag without recording access or firing a $feature_flag_called event.
     * Returns null for unknown keys or flags without a payload.
     * A remote config flag with an encrypted payload is not in the snapshot; use
     * `Client::getRemoteConfigPayload()` for it.
     *
     * @param string $key Feature flag key.
     * @return mixed
     */
    public function getFlagPayload(string $key): mixed
    {
        return $this->flags[$key]->payload ?? null;
    }

    /**
     * Returns every flag value and every decoded payload in this snapshot as two maps, without
     * recording access or firing $feature_flag_called events — this is a bulk read, not a
     * per-flag exposure.
     *
     * Values are variant strings for multivariate flags and booleans otherwise. A flag the
     * project configured no payload for is absent from the payload map rather than carrying
     * null, so the two maps can hold different key sets.
     *
     * @return array{featureFlags: array<string, bool|string>, featureFlagPayloads: array<string, mixed>}
     */
    public function getAllFlagsAndPayloads(): array
    {
        $featureFlags = [];
        $featureFlagPayloads = [];
        foreach ($this->flags as $key => $record) {
            $featureFlags[$key] = $record->getValue();
            if ($record->payload !== null) {
                $featureFlagPayloads[$key] = $record->payload;
            }
        }

        return [
            'featureFlags' => $featureFlags,
            'featureFlagPayloads' => $featureFlagPayloads,
        ];
    }

    /**
     * Returns a clone of this snapshot containing only flags that were previously accessed via
     * isEnabled() or getFlag(). Order-dependent: if nothing has been accessed yet, the returned
     * snapshot is empty. The method honors its name — pre-access if you want a populated result.
     *
     * @return self
     */
    public function onlyAccessed(): self
    {
        $filtered = [];
        foreach ($this->accessed as $key => $_) {
            if (isset($this->flags[$key])) {
                $filtered[$key] = $this->flags[$key];
            }
        }

        return $this->cloneWith($filtered);
    }

    /**
     * Returns a clone of this snapshot filtered to the given keys. Unknown keys are dropped with a
     * warning so silent typos don't slip into captured events.
     *
     * @param list<string> $keys Feature flag keys to keep.
     * @return self
     */
    public function only(array $keys): self
    {
        $filtered = [];
        foreach ($keys as $key) {
            if (isset($this->flags[$key])) {
                $filtered[$key] = $this->flags[$key];
            } else {
                $this->host->logWarning(
                    sprintf('FeatureFlagEvaluations::only() dropped unknown flag key "%s".', $key)
                );
            }
        }

        return $this->cloneWith($filtered);
    }

    /**
     * Properties to merge onto a captured event when it carries this snapshot. Adds $feature/<key>
     * for every flag and a sorted $active_feature_flags list for enabled flags.
     *
     * @return array<string, mixed>
     */
    public function getEventProperties(): array
    {
        $properties = [];
        $active = [];
        foreach ($this->flags as $key => $record) {
            $properties['$feature/' . $key] = $record->getValue();
            if ($record->enabled) {
                $active[] = $key;
            }
        }
        sort($active);
        $properties['$active_feature_flags'] = $active;

        return $properties;
    }

    /**
     * Records that $key was accessed and fires a deduped $feature_flag_called event when the
     * snapshot is bound to a real distinct id. Empty distinct ids short-circuit so we never leak
     * events with an empty actor.
     */
    private function recordAccess(string $key, ?EvaluatedFlagRecord $record): void
    {
        $this->accessed[$key] = true;

        if ($this->distinctId === '') {
            return;
        }

        $response = $record?->getValue();
        $properties = [
            '$feature_flag' => $key,
            // Missing flags get a null response (not false), matching the legacy single-flag path
            // so consumers can distinguish "flag exists and is disabled" from "flag not found".
            '$feature_flag_response' => $response,
            // Always set explicitly so consumers don't have to infer "missing key means remote".
            'locally_evaluated' => $record?->locallyEvaluated ?? false,
        ];

        // Server-reported signal for whether the flag is linked to an experiment. Only sent
        // when the server explicitly reported it; omitted when unknown (older deployments,
        // missing metadata, missing flags).
        if ($record?->hasExperiment !== null) {
            $properties['$feature_flag_has_experiment'] = $record->hasExperiment;
        }

        if ($record !== null) {
            if ($record->id !== null) {
                $properties['$feature_flag_id'] = $record->id;
            }
            if ($record->version !== null) {
                $properties['$feature_flag_version'] = $record->version;
            }
            if ($record->reason !== null) {
                $properties['$feature_flag_reason'] = $record->reason;
            }
        }

        // request_id and evaluated_at are per /flags response; locally-evaluated records aren't
        // tied to a remote call so we omit them for those, matching the legacy single-flag path.
        $isLocal = $record?->locallyEvaluated ?? false;
        if ($this->requestId !== null && !$isLocal) {
            $properties['$feature_flag_request_id'] = $this->requestId;
        }
        if ($this->evaluatedAt !== null && !$isLocal) {
            $properties['$feature_flag_evaluated_at'] = $this->evaluatedAt;
        }

        // Build a comma-joined $feature_flag_error matching the single-flag path's granularity:
        // response-level errors combine with per-flag errors (flag-missing or
        // local-evaluation-inconclusive) so consumers can filter by type.
        $errors = [];
        if ($this->errorsWhileComputing) {
            $errors[] = FeatureFlagError::ERRORS_WHILE_COMPUTING_FLAGS;
        }
        if ($this->quotaLimited) {
            $errors[] = FeatureFlagError::QUOTA_LIMITED;
        }
        if ($record === null) {
            $errors[] = array_key_exists($key, $this->unresolvedFlags)
                ? FeatureFlagError::LOCAL_EVALUATION_INCONCLUSIVE
                : FeatureFlagError::FLAG_MISSING;
        }
        if (!empty($errors)) {
            $properties['$feature_flag_error'] = implode(',', $errors);
        }

        $this->host->captureFlagCalledIfNeeded(
            $this->distinctId,
            $key,
            $response,
            $properties,
            $this->groups,
            $this->disableGeoip
        );
    }

    /**
     * @param array<string, EvaluatedFlagRecord> $flags
     */
    private function cloneWith(array $flags): self
    {
        // Filtered views start with an empty access set so reads on the child don't propagate back
        // into the parent's view. PHP's value-copy semantics on arrays already give us isolation.
        // Unresolved flags are left out on purpose: filtered views carry no unresolved entries.
        return new self(
            $this->distinctId,
            $flags,
            $this->groups,
            $this->host,
            $this->requestId,
            $this->evaluatedAt,
            [],
            $this->errorsWhileComputing,
            $this->quotaLimited,
            $this->disableGeoip,
        );
    }
}
