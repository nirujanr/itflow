# nirogen/

NiroGEN Inc.'s additions to ITFlow. Start with `/CLAUDE.md` (how to work here), `/CUSTOMIZATIONS.md` (the few
core edits) and `docs/integrations.md` (each tool's plan and status).

```
nirogen/
  bootstrap.php        loaded by functions.php - registers everything below
  rmm/                 RMM Providers kinds: pulseway.php, huntress.php, msp360.php, cipp.php
  cipp/                Microsoft 365 users -> contacts, licences -> software, devices -> their users
  cron/                NiroGEN cron jobs, listed in Maintenance > Cron via nirogenCronJobs()
  scripts/             check.sh, sync-upstream.sh, probe.php
  deploy/              local dev stack (Docker)
  docs/                integrations.md
```

Web access to this folder is denied (`.htaccess`, `index.php`); everything in it only defines functions or
runs from the command line.
