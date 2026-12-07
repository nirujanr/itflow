---
description: Add a new tool to ITFlow as an RMM Providers kind (devices -> assets, alerts -> tickets)
argument-hint: "<tool name> [API docs URL]"
---

Add $ARGUMENTS to NiroGEN's ITFlow.

1. Research the tool's current REST API: base URL, auth, how lists page, and endpoints for
   organizations/companies, devices/agents, and alerts/incidents (open list + get one by id).
2. Decide the mapping and tell me before writing code: what becomes an ITFlow client, a device, an alert,
   and when an alert counts as cleared. If the tool has no devices (e.g. billing, licensing), stop and
   propose another shape instead of forcing an RMM kind.
3. Write `nirogen/rmm/<tool>.php` copying the structure of `nirogen/rmm/pulseway.php`: kind array with
   `'seal' => true`, request helper via `rmmHttp()` and `rmmSecret()`, clients, devices, alerts, alert,
   dashboard, device_urls. Function names prefixed `nirogen<Tool>`.
4. Register it in `nirogenRmmKinds()` in `nirogen/bootstrap.php` and add it to the probe in
   `nirogen/scripts/probe.php`.
5. Test it against a local mock (`php -S` serving canned JSON in the vendor's documented shape) covering
   paging, a 401, an empty list and an alert that has cleared.
6. Add a row and a section to `nirogen/docs/integrations.md`. Run `nirogen/scripts/check.sh`.
7. Commit on a feature branch off `nirogen` and open a PR.
