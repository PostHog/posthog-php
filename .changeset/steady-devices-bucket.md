---
"posthog-php": minor
"posthog-laravel": minor
---

Flag evaluation methods take an optional `deviceId` argument. Local evaluation buckets the person conditions of a flag with `bucketing_identifier: "device_id"` by the device id instead of the distinct id, for rollout and variant, and so does the holdout of a person-level flag, like the flags service. Without a `deviceId`, a non-empty string `$device_id` person property is used. Group conditions keep bucketing by their group key. Without a device id, a device-bucketed person condition whose filters match is inconclusive with reason `missing_context` whatever its rollout or variants, and so is a person-level holdout above 0%, including 100%. The flag then falls back to `/flags` unless only local evaluation is allowed. A non-empty `deviceId` is sent to `/flags` as the top-level `device_id`.
