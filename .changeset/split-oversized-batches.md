---
"posthog-php": patch
---

Send a batch over 1 MB as several smaller requests instead of dropping all of its events. A single event over 1 MB is still dropped, but the rest of its batch is sent and `error_handler` is told
