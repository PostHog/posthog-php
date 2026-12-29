---
"posthog-laravel": patch
---

With queued delivery enabled, put events back after a rollback or failed dispatch without renumbering the queue, so a running flush keeps track of its own events
