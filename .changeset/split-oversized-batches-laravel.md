---
"posthog-laravel": patch
---

With queued delivery enabled, queue a batch over 1 MB as several smaller jobs instead of dropping all of its events
