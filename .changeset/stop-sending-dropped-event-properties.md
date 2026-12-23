---
"posthog-php": patch
---

Events no longer include properties PostHog does not store: `capture()` with a `flags` snapshot or `send_feature_flags` no longer adds `$active_feature_flags`. `FeatureFlagEvaluations::getEventProperties()` now returns only `$feature/<key>` entries (an empty array for an empty snapshot), so callers reading `$active_feature_flags` from it should derive enabled flags from the `$feature/<key>` entries instead. Caller-supplied event properties are unchanged.
