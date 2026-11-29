---
"posthog-php": minor
---

Feature flags: `getAllFlagsAndPayloads()` on `PostHog\Client` and the `PostHog` facade returns every flag value and every flag payload for a distinct id from a single evaluation, as `['featureFlags' => [...], 'featureFlagPayloads' => [...]]`. Payloads come from the local definitions when a flag was evaluated locally and from the same `/flags` response otherwise, so there is no per-flag payload lookup. A flag with no payload configured stays out of the payload map, and a flag neither local nor remote evaluation could resolve contributes to neither map. The bulk read records no flag access and sends no `$feature_flag_called` events. The same two maps are available from an existing snapshot via `FeatureFlagEvaluations::getAllFlagsAndPayloads()`.
