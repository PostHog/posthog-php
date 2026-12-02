---
"posthog-php": patch
---

Remove `category` from email sends with `template_key`. Emails sent from code are transactional, so the client no longer accepts or sends a message category.
