---
"posthog-php": minor
---

`emails()->send()` takes `headers` and `tags` on a `template_key` send. `headers` is an array of email header names to string values that PostHog puts on the email itself, and `tags` is an array of tag names to string values that PostHog adds to the email's events as `$email_tags`. The client checks only that each is an array of names to values, leaves an empty one out, and refuses either on a `template_id` send. PostHog checks the names, values, and limits.
