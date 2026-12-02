---
"posthog-laravel": minor
---

Add `PostHog::setDisabled()` and `PostHog::isDisabled()` to turn PostHog off and back on for the current request, job or command, and the `sdk.disabled` option to start disabled. While disabled, nothing is captured, autocapture and context collection stop, and flag evaluation returns defaults. `PostHog::fake()` records nothing while disabled.
