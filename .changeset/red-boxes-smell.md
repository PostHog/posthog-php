---
"posthog-php": patch
---

Report a group filter without a group type index in a person condition as an unsupported definition when flag definitions load, so the unresolved reason no longer depends on condition order.
