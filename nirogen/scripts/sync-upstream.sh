#!/usr/bin/env bash
# Bring the latest ITFlow release into the nirogen branch.
#   nirogen/scripts/sync-upstream.sh            merge upstream master
#   nirogen/scripts/sync-upstream.sh v26.12     merge a specific release tag
# Stops on conflicts and lists them; CUSTOMIZATIONS.md says what each NiroGEN core edit is for.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

REF="${1:-master}"
git remote get-url upstream >/dev/null 2>&1 || git remote add upstream https://github.com/itflow-org/itflow.git

if [ -n "$(git status --porcelain)" ]; then
  echo "Working tree has uncommitted changes - commit or stash them first." >&2
  exit 1
fi

git checkout nirogen
git fetch upstream "$REF" --tags
TARGET=$( [ "$REF" = master ] && echo upstream/master || echo "$REF" )

echo "Upstream changes to files NiroGEN also edits:"
for f in $(grep -oE '^\| `[^`]+`' CUSTOMIZATIONS.md | tr -d '|` '); do
  if ! git diff --quiet HEAD...$TARGET -- "$f" 2>/dev/null; then echo "  ! $f"; fi
done

BRANCH="upstream-sync/$(date +%Y%m%d)-${REF//\//-}"
git checkout -b "$BRANCH"
if git merge --no-ff "$TARGET" -m "Merge ITFlow $REF into nirogen"; then
  echo "Merged cleanly on $BRANCH."
else
  echo "Conflicts to resolve on $BRANCH:" >&2
  git diff --name-only --diff-filter=U >&2
  exit 2
fi

nirogen/scripts/check.sh
echo "Next: review, then push $BRANCH and open a PR into nirogen."
