---
"posthog-laravel": patch
---

Events captured through the Laravel integration no longer include `$active_feature_flags`, which PostHog does not store, when using a `flags` snapshot or `send_feature_flags`. `$feature/<key>` properties and caller-supplied event properties are unchanged.
