---
"posthog-php": minor
---

Local evaluation now handles early access feature flags (`feature_enrollment`) like the flags service. The person property `$feature_enrollment/<flag key>` decides the flag before its holdout and release conditions, also for group flags: `true` or `"true"` enables it and any other value disables it. Without that property the flag falls back to `/flags`, or stays unresolved with `onlyEvaluateLocally`, unless the key is listed as known absent.
