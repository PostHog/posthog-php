#!/usr/bin/env bash
# Prints superseded=true only when a later release on MAIN consumed every intent pending at SOURCE.
set -euo pipefail

: "${SOURCE:?Source commit is required}"
: "${MAIN:?Main commit is required}"

intents() {
  git ls-tree --name-only "$1" .changeset/ | sed -n 's|^\.changeset/\(.*\)\.md$|\1|p'
}

released() {
  git show "$1:.changeset/ledger.yaml" | sed -n 's/^ *- \(.*\)$/\1/p'
}

not_superseded() {
  echo "$1" >&2
  echo 'superseded=false'
  exit 0
}

pending=$(intents "$SOURCE")
[ -n "$pending" ] || not_superseded "No intents were pending at $SOURCE"
git merge-base --is-ancestor "$SOURCE" "$MAIN" || not_superseded "$MAIN does not descend from $SOURCE"
remaining=$(intents "$MAIN")
released_before=$(released "$SOURCE")
released_after=$(released "$MAIN")

while IFS= read -r intent; do
  if grep -qxF "$intent" <<< "$remaining"; then
    not_superseded "Intent $intent is still pending on $MAIN"
  fi
  if grep -qxF "$intent" <<< "$released_before" || ! grep -qxF "$intent" <<< "$released_after"; then
    not_superseded "Intent $intent was not released between $SOURCE and $MAIN"
  fi
done <<< "$pending"

echo 'superseded=true'
