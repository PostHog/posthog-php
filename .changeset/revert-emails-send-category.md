---
"posthog-php": patch
---

Deprecate `category` on email sends. Code-sent emails are transactional only, so a send that sets `category` now throws `invalid_form` on `category` before any request, pointing marketing email to a PostHog workflow. The client never sends `category`; a null `category` still counts as left out.
