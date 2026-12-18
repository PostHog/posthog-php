---
"posthog-php": patch
---

Stop `flush()` sending empty batches when another flush drains the queue while it is suspended in a Fiber
