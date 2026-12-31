---
"posthog-php": patch
---

Stop losing and resending events when flushes overlap, such as when Swoole coroutines or Fibers share one client
