---
"posthog-php": minor
---

Request `/flags/?v=4` and read each flag's typed value, reason and rule metadata. They stay internal: no public method, option or type changes. Getters, payloads, snapshots, `flags()` and `$feature_flag_called` events return the same values as before, and a number or object value reads as `true` with the value as its payload. Servers that still send the older response keep working; a client with `debug` on logs that once.

Three things can differ. A flag record with a known field of the wrong JSON type now reads as `false` on its own, and a single-flag read of it reports `unknown_error`, instead of being read anyway. The reason text of a flag that uses the newer rules format is the one the server sends at v4. A flag that failed to evaluate has no payload in `flags()`.
