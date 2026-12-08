#!/usr/bin/env bash
# Prints superseded=true only when published version commits between SOURCE and MAIN released
# every intent pending at SOURCE, unchanged. Anything else, including any lookup failure, is not superseded.
set -euo pipefail
shopt -s inherit_errexit

: "${SOURCE:?Source commit is required}"
: "${MAIN:?Main commit is required}"
: "${SOURCE_REPOSITORY:?Source repository is required}"
: "${DISTRIBUTION_REPOSITORY:?Distribution repository is required}"

not_superseded() {
  echo "$1" >&2
  echo 'superseded=false'
  exit 0
}

# Prints "<blob> <intent>" for each pending intent file. Runs in command substitutions,
# so it fails the whole script on unexpected entries instead of calling not_superseded.
unexpected() {
  echo "$1" >&2
  exit 1
}

intents() {
  local entries blob name
  entries=$(git ls-tree "$1" -- .changeset/) || return 1
  while IFS= read -r entry; do
    [ -n "$entry" ] || continue
    [[ "$entry" =~ ^100644\ blob\ ([0-9a-f]+)$'\t'\.changeset/(.+)$ ]] || unexpected "Unexpected changeset entry at $1"
    blob=${BASH_REMATCH[1]}
    name=${BASH_REMATCH[2]}
    case $name in
      ledger.yaml) ;;
      *.md)
        [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9_-]*\.md$ ]] || unexpected "Unsupported intent name at $1"
        echo "$blob ${name%.md}" ;;
      *) unexpected "Unexpected changeset file at $1" ;;
    esac
  done <<< "$entries"
}

# pnpm writes the ledger in block style. Anything else could hide an intent that a later rewrite
# would then show as newly released.
released() {
  local ledger
  ledger=$(git show "$1:.changeset/ledger.yaml") || return 1
  if grep -qEv '^(posthog-(php|laravel)@[0-9]+\.[0-9]+\.[0-9]+:|  dir: (""|packages/laravel)|  intents:|    - [A-Za-z0-9][A-Za-z0-9_-]*)$' <<< "$ledger"; then
    unexpected "Unexpected ledger format at $1"
  fi
  sed -n 's/^    - //p' <<< "$ledger"
}

version() {
  local value
  value=$(git show "$1:$2" | python3 -c 'import json, sys; print(json.load(sys.stdin)["version"])') || return 1
  if [[ ! "$value" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Unexpected version in $1:$2" >&2
    return 1
  fi
  echo "$value"
}

published() {
  local repository=$1 tag=$2 commit=${3:-}
  [ "$(gh api "repos/$repository/releases/tags/$tag" --jq '.draft')" = false ] || return 1
  [ -z "$commit" ] || [ "$(gh api "repos/$repository/git/ref/tags/$tag" --jq '"\(.object.type) \(.object.sha)"')" = "commit $commit" ]
}

pending=$(intents "$SOURCE")
[ -n "$pending" ] || not_superseded "No intents were pending at $SOURCE"
git merge-base --is-ancestor "$SOURCE" "$MAIN" || not_superseded "$MAIN does not descend from $SOURCE"
remaining=$(intents "$MAIN" | cut -d ' ' -f 2)
commits=$(git rev-list --reverse --ancestry-path "$SOURCE..$MAIN" -- .changeset/ledger.yaml)

# The ledger changes in the version commit before publication, so only a version commit whose
# releases all exist can cover an intent. Others are skipped, since a failed bump may be reverted.
release_published() {
  local commit=$1 core previous_core laravel previous_laravel distribution_commit
  core=$(version "$commit" package.json) || return 1
  previous_core=$(version "$commit^" package.json) || return 1
  laravel=$(version "$commit" packages/laravel/package.json) || return 1
  previous_laravel=$(version "$commit^" packages/laravel/package.json) || return 1
  if [ "$laravel" = "$previous_laravel" ]; then
    echo "$commit records intents without a Laravel release" >&2
    return 1
  fi
  if [ "$core" != "$previous_core" ] && ! published "$SOURCE_REPOSITORY" "$core" "$commit"; then
    echo "posthog-php $core is not published from $commit" >&2
    return 1
  fi
  if ! published "$SOURCE_REPOSITORY" "posthog-laravel-v$laravel" "$commit"; then
    echo "posthog-laravel-v$laravel is not published from $commit" >&2
    return 1
  fi
  # The source release notes record the distribution commit, and the distribution records the
  # commit its release was prepared from, which is the version commit's parent.
  distribution_commit=$(gh api "repos/$SOURCE_REPOSITORY/releases/tags/posthog-laravel-v$laravel" --jq '.body' |
    sed -n "s|^Distribution: $DISTRIBUTION_REPOSITORY@\([0-9a-f]\{40\}\)\$|\1|p") || return 1
  if [[ ! "$distribution_commit" =~ ^[0-9a-f]{40}$ ]] ||
    ! published "$DISTRIBUTION_REPOSITORY" "$laravel" "$distribution_commit" ||
    [ "$(gh api "repos/$DISTRIBUTION_REPOSITORY/contents/posthog-source.json?ref=$distribution_commit" --jq '.content' | base64 --decode | jq -r '"\(.repository) \(.tag) \(.commit)"')" != "$SOURCE_REPOSITORY posthog-laravel-v$laravel $(git rev-parse "$commit^")" ]; then
    echo "$DISTRIBUTION_REPOSITORY $laravel is not published from $commit^" >&2
    return 1
  fi
}

covered=
for commit in $commits; do
  before=$(released "$commit^")
  after=$(released "$commit")
  parent_intents=$(intents "$commit^")
  relevant=
  while IFS=' ' read -r blob intent; do
    if grep -qxF -- "$intent" <<< "$after" && ! grep -qxF -- "$intent" <<< "$before" &&
      grep -qxF -- "$blob $intent" <<< "$parent_intents"; then
      relevant+="$intent"$'\n'
    fi
  done <<< "$pending"
  if [ -n "$relevant" ] && release_published "$commit"; then
    covered+="$relevant"
  fi
done

while IFS=' ' read -r _ intent; do
  if grep -qxF -- "$intent" <<< "$remaining"; then
    not_superseded "Intent $intent is still pending on $MAIN"
  fi
  grep -qxF -- "$intent" <<< "$covered" || not_superseded "Intent $intent was not released between $SOURCE and $MAIN"
done <<< "$pending"

echo 'superseded=true'
