---
"posthog-php": minor
"posthog-laravel": minor
---

Flag evaluation methods take optional `personPropertyKeysKnownAbsent` and `groupPropertyKeysKnownAbsent` arguments listing property keys known to be absent. Local evaluation resolves a listed key without falling back to `/flags`: `is_not_set`, `is_not` and the `not_*` string operators match, and every other operator doesn't. An operator the SDK doesn't implement locally, such as `icontains_multi` or `between`, and an omitted or null condition value still fall back to `/flags`. A remote request carries the keys. A list over 1000 keys throws `InvalidArgumentException`. Remote `/flags` evaluation honors the keys on PostHog Cloud and on self-hosted PostHog from 2026-11-18 or later; older self-hosted servers ignore them, so their result can differ from local evaluation.
