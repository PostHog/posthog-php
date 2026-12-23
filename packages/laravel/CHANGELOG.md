# posthog-laravel

## 0.8.5

### Patch Changes

- Updated dependencies:
  - posthog-php@4.33.3

## 0.8.4

### Patch Changes

- Updated dependencies:
  - posthog-php@4.33.2

## 0.8.3

### Patch Changes

- Updated dependencies:
  - posthog-php@4.33.1

## 0.8.2

### Patch Changes

- Updated dependencies:
  - posthog-php@4.33.0

## 0.8.1

### Patch Changes

- Updated dependencies:
  - posthog-php@4.32.1

## 0.8.0

### Minor Changes

- Add `PostHog::setDisabled()` and `PostHog::isDisabled()` to turn PostHog off and back on for the current request, job or command, and the `sdk.disabled` option to start disabled. While disabled, nothing is captured, autocapture and context collection stop, and flag evaluation returns defaults. `PostHog::fake()` records nothing while disabled.

### Patch Changes

- Updated dependencies:
  - posthog-php@4.32.0

## 0.7.3

### Patch Changes

- Updated dependencies:
  - posthog-php@4.31.0

## 0.7.2

### Patch Changes

- Updated dependencies:
  - posthog-php@4.30.1

## 0.7.1

### Patch Changes

- Updated dependencies:
  - posthog-php@4.30.0

## 0.7.0

### Minor Changes

- Flag evaluation methods take an optional `deviceId` argument. Local evaluation buckets the person conditions of a flag with `bucketing_identifier: "device_id"` by the device id instead of the distinct id, for rollout and variant, and so does the holdout of a person-level flag, like the flags service. Without a `deviceId`, a non-empty string `$device_id` person property is used. Group conditions keep bucketing by their group key. Without a device id, a device-bucketed person condition whose filters match is inconclusive with reason `missing_context` whatever its rollout or variants, and so is a person-level holdout above 0%, including 100%. The flag then falls back to `/flags` unless only local evaluation is allowed. A non-empty `deviceId` is sent to `/flags` as the top-level `device_id`.

### Patch Changes

- Updated dependencies:
  - posthog-php@4.29.0

## 0.6.0

### Minor Changes

- Flag evaluation methods take optional `personPropertyKeysKnownAbsent` and `groupPropertyKeysKnownAbsent` arguments listing property keys known to be absent. Local evaluation resolves a listed key without falling back to `/flags`: `is_not_set`, `is_not` and the `not_*` string operators match, and every other operator doesn't. An operator the SDK doesn't implement locally, such as `icontains_multi` or `between`, and an omitted or null condition value still fall back to `/flags`. A remote request carries the keys. A list over 1000 keys throws `InvalidArgumentException`. Remote `/flags` evaluation honors the keys on PostHog Cloud and on self-hosted PostHog from 2026-11-18 or later; older self-hosted servers ignore them, so their result can differ from local evaluation.

### Patch Changes

- Updated dependencies:
  - posthog-php@4.28.0

## 0.5.4

### Patch Changes

- Updated dependencies:
  - posthog-php@4.27.2

## 0.5.3

### Patch Changes

- Updated dependencies:
  - posthog-php@4.27.1

## 0.5.2

### Patch Changes

- Updated dependencies:
  - posthog-php@4.27.0

## 0.5.1

### Patch Changes

- Updated dependencies:
  - posthog-php@4.26.1

## 0.5.0

### Minor Changes

- The new `getRemoteConfigPayload()` reads the payload of a remote config feature flag by its key, with no distinct ID. It needs the `secretKey` the client was created with. It returns `null` and logs a warning on a failure. Laravel exposes it through the `PostHog` facade.

### Patch Changes

- Updated dependencies:
  - posthog-php@4.26.0

## 0.4.4

### Patch Changes

- Updated dependencies:
  - posthog-php@4.25.1

## 0.4.3

### Patch Changes

- Updated dependencies:
  - posthog-php@4.25.0

## 0.4.2

### Patch Changes

- Updated dependencies:
  - posthog-php@4.24.0

## 0.4.1

### Patch Changes

- Updated dependencies:
  - posthog-php@4.23.1

## 0.4.0

### Minor Changes

- Read the project token from `POSTHOG_PROJECT_TOKEN`. `POSTHOG_API_KEY` still works as a fallback, and the Laravel config gains a `project_token` key. The `api_key` key is deprecated and still read when `project_token` is blank.

### Patch Changes

- Updated dependencies:
  - posthog-php@4.23.0

## 0.3.1

### Patch Changes

- Suppress definition-load warnings for client-only flags. Preserve PHP's fresh-response-only warning policy to avoid per-request log spam from shared-cache readers, while reconciling warning history on cache loads so flags warn again after returning from client-only runtime.

- Updated dependencies:
  - posthog-php@4.22.1

## 0.3.0

### Minor Changes

- Add opt-in Laravel queued event delivery with prepared batches, verified worker delivery, and framework-managed retries.

## 0.2.1

### Patch Changes

- Updated dependencies:
  - posthog-php@4.22.0

## 0.2.0

### Minor Changes

- Collect Laravel request IPs through trusted-proxy-aware request context, with an opt-out and GeoIP still disabled by default.

- Add environment mappings for SDK transport and flag-request settings, with explicit timeout units and unchanged SDK defaults.

### Patch Changes

- Updated dependencies:
  - posthog-php@4.21.0

## 0.1.3

### Patch Changes

- Add Laravel package authors, keywords, homepage, and support links

## 0.1.2

### Patch Changes

- Capture Laravel automatic events without an identity as personless events with a fresh UUID per event.

## 0.1.1

### Patch Changes

- Test the release process

- Updated dependencies:
  - posthog-php@4.20.2

## 0.1.0

### Minor Changes

- Initial Laravel package
