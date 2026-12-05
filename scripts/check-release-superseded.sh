#!/usr/bin/env bash
# Prints superseded=true only when published version commits between SOURCE and MAIN released
# every intent pending at SOURCE. Anything else, including any lookup failure, is not superseded.
set -euo pipefail

: "${SOURCE:?Source commit is required}"
: "${MAIN:?Main commit is required}"
: "${SOURCE_REPOSITORY:?Source repository is required}"
: "${DISTRIBUTION_REPOSITORY:?Distribution repository is required}"

intents() {
  git ls-tree --name-only "$1" .changeset/ | sed -n 's|^\.changeset/\(.*\)\.md$|\1|p'
}

released() {
  git show "$1:.changeset/ledger.yaml" | sed -n 's/^ *- \(.*\)$/\1/p'
}

version() {
  git show "$1:$2" | python3 -c 'import json, sys; print(json.load(sys.stdin)["version"])'
}

not_superseded() {
  echo "$1" >&2
  echo 'superseded=false'
  exit 0
}

published() {
  local repository=$1 tag=$2 commit=${3:-}
  [ "$(gh api "repos/$repository/releases/tags/$tag" --jq '.draft')" = false ] || return 1
  [ -z "$commit" ] || [ "$(gh api "repos/$repository/git/ref/tags/$tag" --jq '"\(.object.type) \(.object.sha)"')" = "commit $commit" ]
}

pending=$(intents "$SOURCE")
[ -n "$pending" ] || not_superseded "No intents were pending at $SOURCE"
git merge-base --is-ancestor "$SOURCE" "$MAIN" || not_superseded "$MAIN does not descend from $SOURCE"
remaining=$(intents "$MAIN")
commits=$(git rev-list --reverse "$SOURCE..$MAIN" -- .changeset/ledger.yaml)

# The ledger changes in the version commit before publication, so each intent must be
# recorded by a version commit whose releases all exist.
covered=
for commit in $commits; do
  before=$(released "$commit^")
  after=$(released "$commit")
  added=$(grep -vxF -f <(printf '%s\n' "$before") <<< "$after" || true)
  [ -n "$added" ] || continue
  core=$(version "$commit" package.json)
  previous_core=$(version "$commit^" package.json)
  laravel=$(version "$commit" packages/laravel/package.json)
  previous_laravel=$(version "$commit^" packages/laravel/package.json)
  [ "$laravel" != "$previous_laravel" ] || not_superseded "$commit records intents without a Laravel release"
  if [ "$core" != "$previous_core" ]; then
    published "$SOURCE_REPOSITORY" "$core" "$commit" || not_superseded "posthog-php $core is not published from $commit"
  fi
  published "$SOURCE_REPOSITORY" "posthog-laravel-v$laravel" "$commit" || not_superseded "posthog-laravel-v$laravel is not published from $commit"
  published "$DISTRIBUTION_REPOSITORY" "$laravel" || not_superseded "$DISTRIBUTION_REPOSITORY $laravel is not published"
  covered+="$added"$'\n'
done

while IFS= read -r intent; do
  if grep -qxF "$intent" <<< "$remaining"; then
    not_superseded "Intent $intent is still pending on $MAIN"
  fi
  grep -qxF "$intent" <<< "$covered" || not_superseded "Intent $intent was not released between $SOURCE and $MAIN"
done <<< "$pending"

echo 'superseded=true'
