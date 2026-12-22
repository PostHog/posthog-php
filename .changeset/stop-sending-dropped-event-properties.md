---
"posthog-php": patch
---

Events no longer include properties PostHog does not store: `capture()` with a `flags` snapshot or `send_feature_flags` no longer adds `$active_feature_flags`. `$feature/<key>` properties and caller-supplied values are unchanged.
