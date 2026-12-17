---
"posthog-php": patch
---

Fix `flush()` recursing until PHP runs out of memory when `error_handler` calls `capture()` or `flush()` while sends fail
