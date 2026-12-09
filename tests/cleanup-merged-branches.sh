#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail

mode="$1"
repo="$2"
expected_main="${EXPECTED_MAIN:-}"
if [[ "$mode" != dry-run && "$mode" != delete ]]; then
    echo "Expected dry-run or delete." >&2
    exit 2
fi
main_sha="$(gh api "repos/$repo/branches/main" --jq '.commit.sha')"
[[ "$main_sha" =~ ^[0-9a-f]{40}$ ]]
if [[ "$mode" == delete && "$main_sha" != "$expected_main" ]]; then
    echo 'main moved after CI; refusing cleanup.' >&2
    exit 1
fi

candidates=(
    "ci/native-codeql"
    "chore/publish-v7.5.0"
    "chore/fix-merged-branch-cleanup"
    "chore/fix-cleanup-branch-context"
    "docs/prepare-7.5.0"
    "feat/http3-async-client"
    "feat/http3-async-migration"
    "feat/http3-async-streaming"
    "feat/http3-client-goaway"
    "feat/http3-client-pool"
    "feat/http3-listener-migration"
    "feat/http3-manual-response-credit"
    "feat/http3-native-client-handshake"
    "feat/http3-native-migration"
    "feat/http3-native-request-response"
    "feat/http3-request-cancellation"
    "feat/http3-streaming-download"
    "feat/http3-streaming-upload"
)

# Снимок имён, защищённости и SHA без подстановок gh api в URL.
# Используем только SHA в Compare API; при удалении lease защищает от гонки.
branches="$(gh api --paginate "repos/$repo/branches?per_page=100" | jq -sc 'add // []')"
pulls="$(gh api --paginate "repos/$repo/pulls?state=open&per_page=100" | jq -sc 'add // []')"

for branch in "${candidates[@]}"; do
    [[ "$branch" != main ]]
    if jq -e --arg b "$branch" 'any(.[]; .head.ref == $b or .base.ref == $b)' <<< "$pulls" >/dev/null; then
        printf 'retained: %s (open PR)\n' "$branch"
        continue
    fi
    info="$(jq -c --arg b "$branch" '.[] | select(.name == $b)' <<< "$branches")"
    if [[ -z "$info" ]]; then
        printf 'absent: %s\n' "$branch"
        continue
    fi
    if [[ "$(jq -r '.protected' <<< "$info")" != false ]]; then
        printf 'retained: %s (protected or unknown)\n' "$branch"
        continue
    fi
    tip="$(jq -r '.commit.sha' <<< "$info")"
    [[ "$tip" =~ ^[0-9a-f]{40}$ ]]
    comparison="$(gh api "repos/$repo/compare/$main_sha...$tip")"
    status="$(jq -r '.status' <<< "$comparison")"
    ahead="$(jq -r '.ahead_by' <<< "$comparison")"
    if [[ "$ahead" != 0 || ( "$status" != behind && "$status" != identical ) ]]; then
        printf 'retained: %s (%s, ahead=%s)\n' "$branch" "$status" "$ahead"
        continue
    fi
    if [[ "$mode" == dry-run ]]; then
        printf 'eligible: %s @ %s\n' "$branch" "$tip"
        continue
    fi
    [[ "$(gh api "repos/$repo/branches/main" --jq '.commit.sha')" == "$main_sha" ]]
    # Только указанный ref, только если его HEAD совпадает с проверенным SHA.
    git push --force-with-lease="refs/heads/$branch:$tip" origin ":refs/heads/$branch"
    printf 'deleted: %s @ %s\n' "$branch" "$tip"
done
