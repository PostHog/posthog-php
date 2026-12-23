## 4.33.3

### Patch Changes

- Fix local evaluation of group flags when the group key is an object that is sent as text, such as a Ramsey or Symfony UUID. Since 4.28.0 the key counted as missing, so the flag was `false` without a request. Until you upgrade, pass the key as a string.

  Also fix local filters on a person or group property whose value is such an object or a backed enum. They now compare the value that is sent.

## 4.33.2

### Patch Changes

- Stop `flush()` sending empty batches when another flush drains the queue while it is suspended in a Fiber

## 4.33.1

### Patch Changes

- Fix `flush()` recursing until PHP runs out of memory when `error_handler` calls `capture()` or `flush()` while sends fail

## 4.33.0

### Minor Changes

- Transactional email: `emails()->batch()` sends the same email to many recipients, one email each, from a template with `template_data` per recipient or from content in your code. A call takes up to 100 recipients and sends one request. The client gives each recipient an idempotency key that every retry reuses, and returns a `SendBatchResult` with a `BatchEmailResult` per recipient: `queued`, `failed` or `unconfirmed`. A batch PostHog refuses as a whole, such as `content_too_large`, throws `EmailBatchError` with every recipient's result.

- Transactional email: `emails()->send()` takes `scheduled_at` to send an email up to 7 days later, on PostHog Cloud only. The result has `getStatus()` (`scheduled` or `queued`) and `getScheduledAt()`, `get()` can read `scheduled`, and `EmailError` has `getMessageId()` for an accepted email whose time PostHog didn't confirm, including one PostHog queued now for a time more than a minute ahead.

## 4.32.1

### Patch Changes

- Deprecate `category` on email sends. Code-sent emails are transactional only, so a send that sets `category` now throws `invalid_form` on `category` before any request, pointing marketing email to a PostHog workflow. The client never sends `category`; a null `category` still counts as left out.

## 4.32.0

### Minor Changes

- Add a `disabled` client option and `setDisabled()`/`isDisabled()` on `Client` and the `PostHog` facade, so a client can be built disabled (for example in tests) or turned off and back on at runtime. While disabled, capture, identify, alias, group identify and raw calls send nothing, flag evaluation returns defaults without a request, and no flag definitions, remote config or email are fetched or sent. Events already queued are still delivered. A client without a project API key stays disabled.

## 4.31.0

### Minor Changes

- `emails()->send()` takes `headers` and `tags` on a `template_key` send. `headers` is an array of email header names to string values that PostHog puts on the email itself, and `tags` is an array of tag names to string values that PostHog adds to the email's events as `$email_tags`. The client checks only that each is an array of names to values, leaves an empty one out, and refuses either on a `template_id` send. PostHog checks the names, values, and limits.

## 4.30.1

### Patch Changes

- Report a group filter without a group type index in a person condition as an unsupported definition when flag definitions load, so the unresolved reason no longer depends on condition order.

## 4.30.0

### Minor Changes

- A send with `template_key` takes a `category`: the key of one of the project's message categories, such as `newsletter`. The client sends it only when you set it.

## 4.29.0

### Minor Changes

- Local evaluation now handles early access feature flags (`feature_enrollment`) like the flags service. The person property `$feature_enrollment/<flag key>` decides the flag before its holdout and release conditions, also for group flags: `true` or `"true"` enables it and any other value disables it. Without that property the flag falls back to `/flags`, or stays unresolved with `onlyEvaluateLocally`, unless the key is listed as known absent.

- Flag evaluation methods take an optional `deviceId` argument. Local evaluation buckets the person conditions of a flag with `bucketing_identifier: "device_id"` by the device id instead of the distinct id, for rollout and variant, and so does the holdout of a person-level flag, like the flags service. Without a `deviceId`, a non-empty string `$device_id` person property is used. Group conditions keep bucketing by their group key. Without a device id, a device-bucketed person condition whose filters match is inconclusive with reason `missing_context` whatever its rollout or variants, and so is a person-level holdout above 0%, including 100%. The flag then falls back to `/flags` unless only local evaluation is allowed. A non-empty `deviceId` is sent to `/flags` as the top-level `device_id`.

## 4.28.0

### Minor Changes

- Flag evaluation methods take optional `personPropertyKeysKnownAbsent` and `groupPropertyKeysKnownAbsent` arguments listing property keys known to be absent. Local evaluation resolves a listed key without falling back to `/flags`: `is_not_set`, `is_not` and the `not_*` string operators match, and every other operator doesn't. An operator the SDK doesn't implement locally, such as `icontains_multi` or `between`, and an omitted or null condition value still fall back to `/flags`. A remote request carries the keys. A list over 1000 keys throws `InvalidArgumentException`. Remote `/flags` evaluation honors the keys on PostHog Cloud and on self-hosted PostHog from 2026-11-18 or later; older self-hosted servers ignore them, so their result can differ from local evaluation.

### Patch Changes

- Local evaluation now treats a group key that isn't a non-empty string or a number, such as `''`, `null`, a boolean or an array, as no key for its group type, like the flags service. A condition on that group type is skipped, and the key is never used for bucketing. This also fixes local results without known-absent keys.

- Local evaluation now skips a condition aggregated by a group without a usable key one condition at a time, like the flags service, instead of resolving the whole group flag to `false`. A person condition (`aggregation_group_type_index: null`) in a group flag still runs, also when the flag is a dependency. A group flag with a holdout above 0% and no usable group key is inconclusive with reason `missing_context`, so it falls back to `/flags` unless only local evaluation is allowed.

- Local evaluation now evaluates a flag dependency as if the referenced flag were evaluated directly with the same inputs, with its own aggregation, properties and bucketing identifier. A person flag that depends on a group flag reads the group's properties and hashes the group key. This also fixes local results without known-absent keys.

## 4.27.2

### Patch Changes

- Local flag evaluation treats a filter type it cannot evaluate, such as a cohort's `person_metadata` filter on first seen, as inconclusive instead of matching it against a person property with the same key. A later condition can still decide the flag, and otherwise it falls back to `/flags`.

## 4.27.1

### Patch Changes

- Email sends no longer trigger a PHP 8.5 deprecation notice when PostHog sends Retry-After as an HTTP date.

## 4.27.0

### Minor Changes

- FeatureFlagEvaluations::isEnabled() takes an optional defaultValue, returned when the snapshot holds no value for the flag; a flag that has a value, including false, still wins.

## 4.26.1

### Patch Changes

- Transactional email: send, attachment upload and status requests now use the key-scoped `/api/messaging/` routes instead of `/api/projects/@current/messaging/`. Needs PostHog Cloud, or a self-hosted PostHog from 2026-11-18 or later. Older self-hosted versions answer these calls with a 404.

## 4.26.0

### Minor Changes

- The new `getRemoteConfigPayload()` reads the payload of a remote config feature flag by its key, with no distinct ID. It needs the `secretKey` the client was created with. It returns `null` and logs a warning on a failure. Laravel exposes it through the `PostHog` facade.

## 4.25.1

### Patch Changes

- Report evaluation_failed instead of flag_missing for failed direct flag reads, including inconclusive local fallback, while retaining response-wide errors.

## 4.25.0

### Minor Changes

- Transactional email: a send with `template_key` also takes `cc`, `bcc` and `attachments`. An attachment's `content` is the file's bytes: the SDK hashes each file, uploads the ones PostHog doesn't have yet, then sends the email with references to them. An email takes at most 10 files and 40 MB after Base64 encoding, about 29 MB of files. Files upload only over https, unless the `app_host` is plain `http://` for local development, and an upload never follows a redirect. A failed upload throws `attachment_upload_failed`.

## 4.24.0

### Minor Changes

- A send with your own content (`template_key`) takes `sensitive` and `tracking`. Set `sensitive` to true when the email carries login links, reset tokens or codes: PostHog then keeps its links unchanged unless `tracking` turns clicks on, leaves its subject off engagement events, and keeps its content out of logs. Left out, the email takes the setting of the template made in PostHog whose key matches `template_key`, and is sensitive when no template matches. `tracking` chooses what PostHog tracks for the email. Left out, PostHog counts opens and captures engagement events, and tracks clicks only when the email isn't sensitive. `true` turns on opens, clicks and engagement events, and `false` turns them all off. An array such as `['clicks' => true]` sets `opens`, `clicks` and `engagement` one by one. `capture_engagement` is deprecated in favor of `tracking` with `engagement`; it still works, but a send can't set both. The client now sends it only when you set it; PostHog already reads a missing value as on. The client sends `sensitive` and `tracking` only when you set them. They need PostHog's API support for the fields, which is rolling out.

## 4.23.1

### Patch Changes

- Relative date filters in local flag evaluation no longer roll past the end of a shorter month. `1m` on March 31 now resolves to February 28 instead of March 3.

## 4.23.0

### Minor Changes

- Read the project token from `POSTHOG_PROJECT_TOKEN`. `POSTHOG_API_KEY` still works as a fallback, and the Laravel config gains a `project_token` key. The `api_key` key is deprecated and still read when `project_token` is blank.

## 4.22.1

### Patch Changes

- Suppress definition-load warnings for client-only flags. Preserve PHP's fresh-response-only warning policy to avoid per-request log spam from shared-cache readers, while reconciling warning history on cache loads so flags warn again after returning from client-only runtime.

## 4.22.0

### Minor Changes

- The new `emails()` sends transactional email from your PHP code and reads each email's delivery status.

  ```php
  PostHog::init('phc_...', ['host' => 'https://us.i.posthog.com'], secretKey: 'phs_...');

  $result = PostHog::emails()->send([
      'to' => 'user@example.com',
      'distinct_id' => 'user_123',
      'template_key' => 'password-reset',
      'subject' => 'Reset your password',
      'html' => $renderedHtml,
  ]);

  // 'delivered', 'bounced', ...
  $status = PostHog::emails()->get($result->getId())->getStatus();
  ```

  You can also send a template made in PostHog by its `template_id`.

  You need a project secret API key, the kind that starts with `phs_`. Create one under **Project secret API keys** in your project settings. Set its **Transactional email** scope to Write to send emails, or to Read for a key that only reads statuses. Pass it to the client as `secretKey`. Set the `app_host` option to your PostHog app URL when you self-host PostHog or send through a reverse proxy. The client also loads feature flags with this key when it starts, so give it **Feature flags: Read** too, or it logs an error each time a client starts.

  PostHog records each email's delivery, opens and clicks on the person with that `distinct_id`. It groups every email with the same `template_key`, so you see their metrics and logs in one place. The SDK retries a request that hits a network error, a rate limit or an outage twice by default. Every send carries an idempotency key, so a retry never sends the email twice. Pass your own `idempotency_key`, such as `welcome:user_123`, and your job runner's retries are safe too.

  A send with your own content also takes `from`, `reply_to` and `'capture_engagement' => false`. Set the `migrated_from` option to tell PostHog which email provider you moved from. A failed call throws a `PostHog\EmailError`. Its `getErrorCode()` returns PostHog's code, and `getStatusCode()` returns the HTTP status.

  Docs: [Send transactional emails with PHP](https://posthog.com/docs/workflows/transactional-emails/php) and the [transactional email overview](https://posthog.com/docs/workflows/transactional-emails).

## 4.21.0

### Minor Changes

- Separate socket delivery timeouts from SDK HTTP deadlines and add http_timeout_ms for explicit HTTP configuration.

## 4.20.2

### Patch Changes

- Test the release process

## 4.20.1

### Patch Changes

- Fix URL-style hosts for feature flag evaluation and definition requests.

## 4.20.0

### Minor Changes

- Add instance group identify, lifecycle context scopes, and framework exception metadata.

## 4.19.0

### Minor Changes

- Report the flags local evaluation could not resolve on `evaluateFlags()` snapshots. `FeatureFlagEvaluations::getUnresolvedFlags()` maps each such flag key to an `UnresolvedFlagReason` value: `experience_continuity`, `unsupported_definition`, `unresolved_dependency` or `missing_context`.

  Behavior changes:

  - A condition with a filter that local evaluation cannot check and a filter that does not match now resolves locally as no match. An inconclusive flag dependency in one condition no longer stops a later condition from resolving the flag. So a flag that went to the server before can now resolve locally. A dependency that needs server data, such as a static cohort, still sends the flag to the server.
  - An inactive flag with experience continuity enabled now resolves to `false` locally instead of going to the server.
  - A flag that depends on a flag with experience continuity enabled no longer resolves locally. It goes to the server, or stays unresolved with `onlyEvaluateLocally`.
  - A malformed date in a flag filter or a person property now makes its condition inconclusive, like other malformed values, instead of failing local evaluation of the whole flag.
  - `$feature_flag_called` events from snapshot reads of unresolved flags report `local_evaluation_inconclusive` instead of `flag_missing`.
  - When a fresh flag definitions response (HTTP 200) loads, the SDK logs a warning, also with `debug` off, that names the flags local evaluation can never resolve: flags with experience continuity, and flags that use a static cohort, an unknown operator, a malformed value, or a missing or circular dependency. Each flag is warned about once per client until its definition changes. Definitions from a cache provider or a 304 response do not log the warning. Without a `flag_definition_cache_provider`, each new client fetches fresh definitions, so under PHP-FPM the warning is logged on every request. Configure a cache provider to log it only when definitions are fetched.

## 4.18.2

### Patch Changes

- Retry transient HTTP responses and honor Retry-After in Socket and foreground ForkCurl consumers. Redirects and other unexpected responses count as transient; only 4xx client errors other than 408 and 429 drop the batch. When retries run out on a retryable response, all HTTP consumers now keep the batch queued instead of dropping it, and automatic flushes wait for the maximum backoff duration before they try again. A queue that fills during that wait flushes again once the wait ends.

- Stop the Socket consumer from resending a batch forever when the server answers with a redirect. Socket now retries redirects and other unexpected responses with backoff, and stops at the backoff limit.

## 4.18.1

### Patch Changes

- Normalize NaN and infinity to null in bounded data-only JSON payloads, while preserving native encoding for objects, references and out-of-budget payloads.

## 4.18.0

### Minor Changes

- Add an optional OpenTelemetry context processor for session and person IDs on application spans.

## 4.17.1

### Patch Changes

- Keep local regex evaluation compatible with the flags service by using strict end anchors and falling back for unsupported regex syntax.

## 4.17.0

### Minor Changes

- Honor experiment holdouts when evaluating feature flags locally, so a held-out identifier resolves to `holdout-<id>` instead of an ordinary variant.

## 4.16.3

### Patch Changes

- Fix socket retries failing after reconnecting or crashing when reconnection fails.

- Contain application failures during automatic SDK destruction without suppressing explicit shutdown retry exceptions, and finish cleanup after flush failures.

- Honor configured ingestion timeouts in the libcurl and forked curl transports, rounding positive fractional milliseconds up so they remain bounded.

## 4.16.2

### Patch Changes

- Cap Retry-After delays at maximum_backoff_duration to bound synchronous retry waits.

## 4.16.1

### Patch Changes

- Fix local feature flag `gt`, `gte`, `lt`, and `lte` comparisons to compare numeric strings numerically, which can change flag membership for numeric-string properties. Invalid property values no longer compare lexicographically; invalid numeric filters fall back to remote evaluation.

## 4.16.0

### Minor Changes

- Add the active OpenTelemetry trace and span IDs to captured exception events when the application provides OpenTelemetry.

## 4.15.0

### Minor Changes

- Add a client-wide disableGeoip option and per-call overrides for events and remote feature flag evaluation. Keep the default false for compatibility with existing PHP releases; set disableGeoip to true to opt into Node-style GeoIP behavior.

## 4.14.4

### Patch Changes

- Match `regex` and `not_regex` flag filters locally the way the flags service does. The filter value is now always used as the pattern itself, so patterns containing `/` (such as `^https://example\.com/`) or starting with a bracket (such as `[abc]`) no longer evaluate to `false`, and slash-wrapped values like `/abc/i` are matched literally. Property values are stringified like the other string operators (`null`, booleans, floats, and arrays included), so an array property no longer throws a `TypeError` out of `getFeatureFlag`. Patterns run in Unicode mode, and a regex execution failure is now inconclusive instead of silently making `not_regex` match.

## 4.14.3

### Patch Changes

- Allow shared flag definition cache providers to load and refresh local evaluation definitions without a secret key.

## 4.14.2

### Patch Changes

- Keep session-attribution properties on minimized `$feature_flag_called` events. `$referring_domain`, `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`, `utm_term`, `gad_source`, `mc_cid`, and the click-id params posthog-js keeps (`gclid`, `fbclid`, `msclkid`, `ttclid`, and the rest) now survive the minimal-event allowlist, so a minimized event that happens to be a session's first event no longer nulls out that session's attribution in web analytics. Full `$referrer` stays excluded.

## 4.14.1

### Patch Changes

- Preserve escaped characters in gzip-compressed fork-curl event payloads.

## 4.14.0

### Minor Changes

- Read the release id from the `POSTHOG_RELEASE_ID` environment variable and send it as `$release_id` on every event, including minimal `$feature_flag_called` events. On `$exception` events, error tracking uses it to link the exception to its release by a direct id lookup. Create the release and get its id with `posthog-cli release resolve`. An explicit `$release_id` in the event properties or in the request context wins over the environment variable. Under PHP-FPM, pass the variable through to workers (`clear_env = no` or an `env[POSTHOG_RELEASE_ID]` pool entry).

## 4.13.8

### Patch Changes

- Honor the definitions snapshot's `property_matching_version` during local feature flag evaluation, including group, cohort, and flag dependency conditions. Version 2 uses explicit boolean matching; missing or other versions retain legacy matching. Preserve the selector across external definition caches and reloads.

## 4.13.7

### Patch Changes

- Resolve feature flag payloads during local evaluation from the definition's `filters.payloads`, so `evaluateFlags()->getFlagPayload()` and `getFeatureFlagPayload()` no longer return null for locally evaluated flags.

## 4.13.6

### Patch Changes

- Match local feature flag boolean coercion, JSON stringification, numeric formatting, and string case handling with the flags service.

## 4.13.5

### Patch Changes

- Return false for the `is_not_set` operator during local evaluation when the property key is present.

## 4.13.4

### Patch Changes

- Return an empty feature flag snapshot without evaluation requests when the requested flag key list is empty.

## 4.13.3

### Patch Changes

- Apply batch payload size checks consistently before transport processing

## 4.13.2

### Patch Changes

- Normalize SDK timestamps to UTC before serialization.

## 4.13.1

### Patch Changes

- Preserve fractional seconds and emit event timestamps in UTC.

## 4.13.0

### Minor Changes

- Support the `starts_with`, `not_starts_with`, `ends_with`, and `not_ends_with` property filter operators in feature flag local evaluation. Matching is case-insensitive and mirrors `icontains`. Previously, local evaluation treated these operators as unrecognized and silently evaluated their conditions to `false`; they now match correctly.

  Operators local evaluation doesn't recognize now throw `InconclusiveMatchException`, deferring the flag to the `/flags` endpoint instead of producing a silently wrong `false` — so operators the server adds in the future degrade gracefully.

## 4.12.1

### Patch Changes

- test: release with new changeset management

## 4.12.0

### Minor Changes

- 45c1b23: Send minimal $feature_flag_called events when the server enables the minimal_flag_called_events gate and the flag is not linked to an experiment. Minimal events keep only an allowlisted set of flag evaluation properties; experiment-linked flags, ungated projects, and responses without the signal keep the full event shape. The gate is read from the top-level minimalFlagCalledEvents field of /flags responses and the top-level minimal_flag_called_events field of the local-evaluation flag definitions payload, and persists through external flag definition caches.

## 4.11.0

### Minor Changes

- a657369: Emit error tracking stack frames in the canonical bottom-up order: `stacktrace.frames[0]` is now the outermost/entry-point call and the last frame is the crash site. This aligns the PHP SDK with the cross-SDK stack frame ordering standard.

### Patch Changes

- 67f1b4a: Fix the default event queue capacity at 10,000 events.

## 4.10.0

### Minor Changes

- c6c637c: Add a $feature_flag_has_experiment boolean property to $feature_flag_called events, mirroring the server's has_experiment field. The property is only sent when the server explicitly reports has_experiment and is omitted when unknown (older deployments, missing metadata, missing flags).

## 4.9.0

### Minor Changes

- fa53311: Add a before_send callback for modifying or dropping fully enriched events.

## 4.8.10

### Patch Changes

- 3ab7c80: Stop duplicating `distinct_id` inside `/flags` person properties.

## 4.8.9

### Patch Changes

- 6db62ec: Retry remote feature flag requests after transient 502 and 504 responses.

## 4.8.8

### Patch Changes

- afa2dde: Harden the automated release workflow.

## 4.8.7

### Patch Changes

- b1a5645: Retry capture delivery on transient HTTP errors and respect Retry-After responses.

## 4.8.6

### Patch Changes

- 8974819: Fall back to uncompressed batch uploads when local gzip compression fails.

## 4.8.5

### Patch Changes

- 2f594df: Retry feature flag requests after transient network errors only. The feature flag request retry count defaults to 1 and can be set to 0 to disable retries.

## 4.8.4

### Patch Changes

- a6f28af: Dedupe feature flag called events by response value.

## 4.8.3

### Patch Changes

- 5ed7184: Validate top-level event UUIDs and replace invalid values with generated UUIDs.

## 4.8.2

### Patch Changes

- 21514df: Retain queued batches after network or timeout flush failures.

## 4.8.1

### Patch Changes

- 6e8b141: Copy capture `groups` input to the `$groups` event property so grouped events are associated correctly.

## 4.8.0

### Minor Changes

- fac3a93: Add an external flag definition cache provider for sharing local-evaluation definitions across PHP SDK instances.

## 4.7.0

### Minor Changes

- 3ff0479: Add configurable flush interval support for queued event batching.

## 4.6.1

### Patch Changes

- 0de18c8: Keep the default batch size when invalid non-positive values are configured.
- b7b6cf0: Stop sending deprecated, backend-ignored top-level batch event fields. SDK metadata now uses canonical event properties (`$lib`, `$lib_version`, `$lib_consumer`), while legacy top-level SDK metadata values remain supported as fallbacks when canonical values are absent. `type` is ignored, and `send_feature_flags` remains a deprecated capture option but is stripped from the outgoing `/batch/` payload.

## 4.6.0

### Minor Changes

- 4e0eb86: Support the `early_exit` flag filter in local evaluation. When a flag's `filters.early_exit` is `true` and a condition group's property filters match (or there are none) but the rollout percentage excludes the user, evaluation now stops and returns `false` immediately instead of falling through to later groups. Mirrors the server-side (Rust) evaluation engine. A property-filter mismatch still falls through as before, and behaviour is unchanged when `early_exit` is unset or `false`.

## 4.5.0

### Minor Changes

- aa10180: Add a configurable `$is_server` event property (default `true`) so PostHog can identify server-side events. Set `is_server` to `false` when using posthog-php as a client/CLI so the device OS is attributed normally.

## 4.4.4

### Patch Changes

- ccba73f: No-op facade and feature flag APIs when the SDK is uninitialized or non-operational.

## 4.4.3

### Patch Changes

- e26230c: Move const inside class to prevent memory leaks in worker mode

## 4.4.2

### Patch Changes

- 806dd0b: Initialize a disabled no-op client instead of throwing or sending requests when the API key is missing or blank.

## 4.4.1

### Patch Changes

- 83afee8: Include group context in the `$feature_flag_called` dedupe element so group-scoped flags fire a separate event for each group a user is evaluated under, instead of being dedup-ed against the first group context the same `(distinct_id, flag)` was seen under.

## 4.4.0

### Minor Changes

- 9adcdd6: Add request context helpers for propagating request metadata and optional PostHog tracing headers.
- 9adcdd6: Add an optional `distinctId`/`distinct_id` override for `groupIdentify()` events.

## 4.3.0 - 2026-05-01

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.2.4...4.3.0)

- feat(flags): Add `evaluateFlags()` API for single-call flag evaluation. Returns a
  `FeatureFlagEvaluations` snapshot you can read repeatedly without further `/flags` requests; pass
  it to `capture()` via the new `flags` key to attach `$feature/<key>` and `$active_feature_flags`
  on the captured event without an extra round trip.
- feat(flags): Deprecate `isFeatureEnabled()`, `getFeatureFlag()`, `getFeatureFlagResult()`,
  `getFeatureFlagPayload()`, and the `send_feature_flags` `capture()` option in favor of
  `evaluateFlags()`. Each emits an `E_USER_DEPRECATED` warning pointing at the new API; existing
  callers keep working unchanged until the next major version. `getAllFlags()` is intentionally
  _not_ deprecated — it returns an arbitrary key list the snapshot API doesn't yet cover.
- fix(flags): `SizeLimitedHash::contains()` and `add()` were storing entries on the outer map and
  comparing values to keys, so the per-distinct_id `$feature_flag_called` dedup never matched after
  the first event. Both helpers now operate on a per-key set as intended.

## 4.2.4 - 2026-04-28

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.2.3...4.2.4)

## 4.2.3 - 2026-04-28

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.2.2...4.2.3)

## 4.2.2 - 2026-04-21

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.2.1...4.2.2)

## 4.2.1 - 2026-04-21

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.2.0...4.2.1)

## 4.2.0 - 2026-04-06

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.1.1...4.2.0)

## 4.1.1 - 2026-03-30

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.1.0...4.1.1)

## 4.1.0 - 2026-03-30

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.0.4...4.1.0)

## 4.0.4 - 2026-03-30

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.0.3...4.0.4)

## 4.0.3 - 2026-03-19

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.0.2...4.0.3)

## 4.0.2 - 2026-03-05

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.0.1...4.0.2)

## 4.0.1 - 2026-02-06

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/4.0.0...4.0.1)

## 4.0.0 - 2026-01-09

- [Full Changelog](https://github.com/PostHog/posthog-php/compare/3.7.3...4.0.0)

  # 3.7.3 / 2025-12-04

- feat(flags): Add ETag support for local evaluation caching
- feat(flags): include `evaluated_at` properties in `$feature_flag_called` events

  # 3.7.2 / 2025-10-22

  - fix(flags): fallback to API for multi-condition flags with static cohorts (#86)

  # 3.7.1 / 2025-09-26

  - fix: don't sort condition sets with variant overrides to the top (#85)

  # 3.7.0 / 2025-08-26

  - feat(flags): Implement local evaluation of flag dependencies (#84)
  - fix: Ignore new `flag` filter type in local evaluation (#80)
  - chore: Add feature flags project board workflow (#79)

  # 3.6.0 / 2025-04-30

  - chore(flags): use new `/flags` endpoint instead of `/decide` (#76)

  # 3.5.0 / 2025-04-17

  - feat: Add request id, version, id, and evaluation reason to $feature_flag_called events (#75)
  - Bump version to 3.4.0 (#74)
    3.4.0 / 2025-04-15
    ==================

  - feat(flags): Add getFeatureFlagPayload method (#53)

  # 3.3.5 / 2025-03-26

  - Fix version updating in Makefile (#72)

  # 3.3.4 / 2025-03-11

  - Add support for 'verify_batch_events_request=>false' (#70)
  - Run GitHub actions on all supported PHP versions (#67)

  # 3.3.3 / 2025-02-28

  - Fix PHP 8.4 deprecation on Client.php constructor (Backwards Compatible) (#66)

  # 3.3.2 / 2024-04-03

  - Make the feature flag fetch optional on initialisation (#65)

  # 3.3.1 / 2024-03-22

  - fix(flags): Handle bool value matching (#64)
  - Fixes a bug with local evaluation where passing in true and false values for a property wouldn't match correctly.

  # 3.3.0 / 2024-03-13

  - feat(flags): Locally evaluate all cohorts (#63)

  # 3.2.2 / 2024-03-11

  - feat(flags): Add specific timeout for feature flags (#62)
  - Adds a new `feature_flag_request_timeout_ms` timeout parameter for feature flags which defaults to 3 seconds, updated from the default 10s for all other API calls.

  # 3.2.1 / 2024-01-26

  - fix(flags): Update relative date op names (#61)
  - Remove new relative date operators, combine into regular date operators

  # 3.2.0 / 2024-01-10

  - feat(flags): Add local props and flags to all calls (#60)
  - When local evaluation is enabled, we automatically add flag information to all events sent to PostHog, whenever possible. This makes it easier to use these events in experiments.

  # 3.1.0 / 2024-01-10

  - feat(flags): Add relative date operator and fix numeric ops (#58)
  - Numeric property handling for feature flags now does the expected: When passed in a number, we do a numeric comparison. When passed in a string, we do a string comparison. Previously, we always did a string comparison.
  - Add support for relative date operators for local evaluation.
  - Fixes issue with regex matching for local evaluation.

  # 3.0.8 / 2023-09-25

  - fix(flags): Safe access flags in decide v2 (#55)

  # 3.0.7 / 2023-08-31

  - PHP 8.1+ Support + Fix Errors When API/Internet Connection Down (#54)

  # 3.0.6 / 2023-07-04

  - Fix typehint (#52)

  # 3.0.5 / 2023-06-16

  - Prevent "Undefined array key" warning in isFeatureEnabled() (#51)

  # 3.0.4 / 2023-05-19

  - fix(flags): Handle no rollout percentage condition (#49)

  # 3.0.3 / 2023-03-21

  - Merge branch 'master' into groups-fix
  - Make timeout configurable (#44)
  - format
  - fix(groups): actually add groups support for capture

  # 3.0.2 / 2023-03-08

  - update version 3.0.2
  - Allow to configure the HttpClient maximumBackoffDuration (#33)

  # 3.0.1 / 2022-12-09

  - feat(flags): Add support for variant overrides (#39)
  - Update history (#37)

  # 3.0.0 / 2022-08-15

  - Requires posthog 1.38
  - Local Evaluation: isFeatureEnabled and getFeatureFlag accept group and person properties now which will evaluate relevant flags locally.
  - isFeatureEnabled and getFeatureFlag also have new parameters:
    onlyEvaluateLocally (bool) - turns on and off local evaluation
    sendFeatureFlagEvents (bool) - turns on and off $feature_flag_called events
  - Removes default parameter from isFeatureEnabled and getFeatureFlag. Returns null instead

  # 2.1.1 / 2022-01-21

  - more sensible default timeout for requests
  - Merge pull request #29 from PostHog/group-analytics-flags
  - Add groups feature flags support
  - Test default behavior
  - Release 2.1.0
  - Merge pull request #26 from PostHog/group-analytics-support
  - Add basic group analytics support
  - Fix bin/posthog help text
  - Allow bypassing ssl in bin/ command
  - Solve linter issues

  # 2.1.0 / 2021-10-28

  - Add basic group analytics support
  - Fix bin/posthog help text
  - Allow bypassing ssl in bin/ command

  # 2.0.6 / 2021-10-05

  - Separate timeout from maxBackoffDuration
  - Set the timeout config for HttpClient curl

  # 2.0.5 / 2021-07-13

  - Merge pull request #23 from joesaunderson/bugfix/send-user-agent
  - Send user agent with decide request

  # 2.0.5 / 2021-07-13

  # 2.0.4 / 2021-07-08

  - Release 2.0.3
  - Merge pull request #21 from joesaunderson/bugfix/optional-apikey
  - API key is optional
  - Merge pull request #20 from imhmdb/patch-1
  - Fix calling error handler Closure function stored in class properties

  # 2.0.3 / 2021-07-08

  - Merge pull request #21 from joesaunderson/bugfix/optional-apikey
  - API key is optional
  - Merge pull request #20 from imhmdb/patch-1
  - Fix calling error handler Closure function stored in class properties

  # 2.0.2 / 2021-07-08

  - Merge pull request #19 from PostHog/handle-host
  - fix tests for good
  - check if host exists before operating on it
  - undefined check
  - fix tests
  - Allow hosts with protocol specified
  - Merge pull request #18 from PostHog/feature-flags
  - remove useless comment
  - have env var as the secondary option
  - bump version
  - bring back destruct
  - remove feature flags
  - simplify everything
  - Cleanup isFeatureEnabled docblock
  - Fix user agent undefined array key
  - Merge pull request #17 from PostHog/releasing-update
  - Note `git-extras` in RELEASING.md
  - Add test case for isFeatureEnabled with the simple flag in the mocked response
  - Fix: make rolloutPercentage nullable in isSimpleFlagEnabled
  - Merge remote-tracking branch 'upstream/master'
  - Fix is_simple_flag tests by mocking response
  - Use LONG_SCALE const
  - Implement isSimpleFlagEnabled
  - Don't set payload on get requests
  - (WIP) Rework feature flags based on spec `https://github.com/PostHog/posthog.com/pull/1455`
  - Extract http client functionalities
  - Remove extra line
  - Change default host to app.posthog.com
  - Feature/support feature flags decide API
  - Upgrade phplint
    2.0.1 / 2021-06-11
    ==================

  - Allow for setup via environment variables POSTHOG_API_KEY and POSTHOG_HOST
  - Make code adhere to PSR-4 and PSR-12

  # 2.0.0 / 2021-05-22

  - fix sed command for macos
  - Merge pull request #9 from adrienbrault/psr-4
  - Finish psr-4 refactoring
  - PostHog/posthog-php#3: Update composer.json to support PSR-4
  - Update README.md
  - Merge pull request #6 from chuva-inc/document_property
  - Merge pull request #5 from chuva-inc/issue_4
  - Posthog/posthog-php#3: Document the customer property
  - PostHog/posthog-php#4: Removes
    from beginning of the file
  - Update README.md
  - fix infinite loop on error 0 from libcurl
  - fix error when including https:// in host
  - fix tests for php 7.1, phpunit 8.5
  - upgrade phpunit and switch php to >=7.1
  - Update README.md
  - make tests pass
  - first commit
