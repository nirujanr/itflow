---
description: Run NiroGEN's checks and fix anything they find
---

Run `nirogen/scripts/check.sh`. Fix every failure (syntax, a missing core hook, an incomplete RMM kind, a
secret in the tree) and re-run until it passes. For a committed secret, stop and tell me first - it has to be
rotated at the vendor, not just deleted.
