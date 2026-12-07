---
description: Bring a new ITFlow release into the nirogen branch and fix what it breaks
argument-hint: "[release tag, e.g. v26.12 - default: upstream master]"
---

Bring ITFlow upstream ($ARGUMENTS, or master if empty) into NiroGEN's build.

1. Run `nirogen/scripts/sync-upstream.sh $ARGUMENTS`. Read its warning list: those are core files NiroGEN edits
   that upstream also changed.
2. If it stopped on conflicts: resolve each one keeping upstream's version and re-applying only the NiroGEN
   edit described in `CUSTOMIZATIONS.md`. Never drop upstream changes to keep ours.
3. Read the upstream diff for `functions/rmm.php` and `functions/rmm_tactical.php`
   (`git diff HEAD~1 -- functions/rmm.php functions/rmm_tactical.php`). If the RMM kind contract changed
   (new required keys, renamed device or alert fields), update every kind in `nirogen/rmm/` to match.
4. Run `nirogen/scripts/check.sh` until it passes.
5. Summarize for me: the upstream version, what changed that matters to NiroGEN, what you adjusted, and any
   new database update in `admin/database_updates/` (ITFlow applies those itself on deploy - just tell me).
6. Commit, push the `upstream-sync/*` branch and open a PR into `nirogen`. Don't merge it.
