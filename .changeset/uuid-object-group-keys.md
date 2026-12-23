---
"posthog-php": patch
---

Fix local evaluation of group flags when the group key is an object that is sent as text, such as a Ramsey or Symfony UUID. Since 4.28.0 the key counted as missing, so the flag was `false` without a request. Until you upgrade, pass the key as a string.
