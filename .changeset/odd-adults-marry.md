---
"posthog-php": minor
---

Add a `disabled` client option and `setDisabled()`/`isDisabled()` on `Client` and the `PostHog` facade, so a client can be built disabled (for example in tests) or turned off and back on at runtime. While disabled, capture, identify, alias, group identify and raw calls send nothing, flag evaluation returns defaults without a request, and no flag definitions, remote config or email are fetched or sent. Events already queued are still delivered. A client without a project API key stays disabled.
