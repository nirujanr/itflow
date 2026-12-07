# NiroGEN integrations - plan and status

One rule runs through all of them: **use what ITFlow already has, and plug new tools into ITFlow's own
extension points.** Every tool that has devices and alerts becomes an *RMM Providers kind*, so it gets client
linking, asset sync, online status and alert-to-ticket (with auto-resolve) from ITFlow's existing, tested
machinery, and appears in Admin > RMM Providers and Admin > Cron like everything else.

| Tool | How it joins ITFlow | Status |
|---|---|---|
| Pulseway (RMM) | `nirogen/rmm/pulseway.php` RMM kind | Connected to live TTR. Online status, hardware (make, model, serial, CPU, RAM, disks, OS, last boot, MAC, patches) and direct device links per device. |
| Huntress (security) | `nirogen/rmm/huntress.php` RMM kind | Built, mock-tested. Run the probe. |
| MSP360 (backup) | `nirogen/rmm/msp360.php` RMM kind | Built against real field names, mock-tested. Run the probe to confirm paths. |
| Local AI (Ollama) | Built in: Admin > AI Providers, kind "Ollama" | Configure only |
| Network | Built in: Admin > Network Platforms (UniFi controller / UniFi OS / UniFi cloud) | Configure if UniFi; another vendor = new kind |
| Warranty lookup (Lenovo, Dell) | `nirogen/warranty/warranty.php` + nightly job + Admin > Settings > Warranty Lookup | Built, tested end-to-end in dev against a mock. Needs Lenovo's ClientID and Dell TechDirect keys - shapes to confirm on the first real lookup. |
| Microsoft 365 (via CIPP) | `nirogen/rmm/cipp.php` RMM kind + `nirogen/cipp/sync.php` hourly job | Built, tested end-to-end on a real ITFlow database with a mock CIPP. Run the probe. |
| Billing / payments | Built in: Admin > Payment Providers > Stripe (card payments, saved cards, autopay) | Configure only. Wave on hold. |
| Policies (AI use, security) | ITFlow document templates + AI document drafting | Planned |
| IT portal | ITFlow client portal + `client/custom/nirogen_*` pages | Planned |
| Documentation | ITFlow docs, KB, credentials, assets - all built in | Use as-is |

---

## Pulseway, Huntress, MSP360 - turning them on

1. Deploy the `nirogen` branch.
2. On the server, check the field mapping against the live API once (keys from the environment, not the repo):
   `PROBE_URL=... PROBE_KEY=... PROBE_SECRET=... php nirogen/scripts/probe.php pulseway`
   Blank fields in the output mean a field name in `nirogen/rmm/<tool>.php` needs adjusting.
3. Admin > RMM Providers > Add, pick the kind, paste the keys (stored encrypted).
4. Link each tool's organizations/companies to ITFlow clients on that provider's Clients page.
5. Turn on "alerts open tickets" per provider and pick the ticket category (e.g. Security for Huntress,
   Backups for MSP360).

| | Pulseway | Huntress | MSP360 |
|---|---|---|---|
| Auth | Basic: Token ID / Secret | Basic: public / private key | Login -> Bearer token |
| Clients | Organizations | Organizations | Companies |
| Devices | /devices | /agents | /Computers |
| Alerts -> tickets | Critical/Elevated notifications | Incident reports (status sent) | Plans failed, warned or overdue |
| Auto-resolve when | Notification deleted in Pulseway | Report closed/dismissed | Plan's next run succeeds |

Several tools see the same PC. ITFlow matches an existing asset rather than making a duplicate, and a blank
from one tool never overwrites another's value. Pulseway is the richest source, so link it first.

**Keys:** make every key read-only where the vendor allows it (Huntress and MSP360 API logins can be scoped).

## Warranty lookup - turning it on

Fills each Lenovo and Dell asset's warranty date from its serial number (Pulseway brings the serials in).
Lenovo's support website turns automated lookups away, so both makers are asked through their official APIs:

1. **Lenovo:** ask your Lenovo partner representative or Lenovo support for warranty API access - they issue a
   ClientID (`supportapi.lenovo.com/v2.5/warranty`).
2. **Dell:** sign up at Dell TechDirect (https://tdm.dell.com/portal) and request API access for Warranty. Dell
   issues a client ID and secret, usually within a few days.
3. Admin > Settings > Warranty Lookup: paste the keys (stored encrypted), press Try, then Look up now.

It runs each night at 03:30 (Maintenance > Cron). A date typed in by hand is never overwritten; each asset is
asked again every 30 days. The first real lookup per maker is worth checking against the maker's own site -
the field names come from the makers' documentation, and only the dev mock has answered so far.

In the dev stack, `NIROGEN_WARRANTY_MOCK` points both makers at the mock (keys `dev-lenovo`, and `dev-dell` /
`dev-dell-secret`), which answers made-up dates. Remove it from `docker-compose.yml` to try real keys.

## Local AI - Ollama

ITFlow ships an Ollama provider (OpenAI-compatible, no key). Admin > AI Providers > Add > Ollama, address
`http://<ollama-server>:11434/v1/chat/completions`, then add models in Admin > AI Models. That switches on
ticket triage (`cron/ai_triage.php`), ticket summaries and reply drafts, document drafting and review, and
client briefings - all on NiroGEN hardware, so client data stays in-house. Keep the Ollama port reachable only
from the ITFlow server (firewall it - Ollama has no authentication).

Next NiroGEN steps for AI, in `nirogen/ai/`:
- Cross-tool client health summary: Pulseway + Huntress + MSP360 state for a client, summarized by Ollama on
  the client overview.
- Policy drafting from templates (below).

## Network

ITFlow's Network Platforms already sync UniFi sites, gateways, switches and APs as assets and open tickets
when devices go offline. If NiroGEN standardizes on another vendor, add it as a `'family' => 'network'` kind
in `nirogen/rmm/`, copying `functions/rmm_unifi.php`.

## Microsoft 365 via CIPP

CIPP stays the place NiroGEN manages tenants. ITFlow only reads from it.

| From CIPP | Into ITFlow |
|---|---|
| Tenants | RMM clients, linked to ITFlow clients on the CIPP provider's Clients page |
| Intune devices | Assets (make, model, serial, OS, last check-in, non-compliant shown as a failing check) - via ITFlow's RMM sync, every 15 minutes |
| Licensed users only | Contacts, matched by email or created; name, title, department, phone, mobile kept up to date |
| Paid licences (SKUs) | Software, type SaaS, seats = tenant total, seat holders = the contacts assigned it |
| Device's primary user | The asset's assigned contact |

"Licensed" means account enabled, not a guest, and holding at least one paid licence. Shared mailboxes,
rooms, service accounts and users with only free/trial SKUs never become contacts.

Rules that protect hand-made data:
- A field someone edits in ITFlow stops following Microsoft 365 from then on. A blank from M365 never blanks it.
- An existing contact matched by email only has its empty fields filled.
- Leavers (disabled, unlicensed or deleted) are archived with a dated note, never deleted, and lose their
  M365 licence seats. Rehired/relicensed users are restored. Only contacts the sync brought in are archived.
- If CIPP returns no licensed users, or at least 3 and half the tenant's synced users vanish at once, nothing
  is archived and no seats or owners change; the cron status says why.
- An asset's contact is only set when it has none, or has one the sync manages.

**Turning it on**
1. In CIPP: Settings > Integrations / API Clients - add an API client with a read-only role. Note the
   Application (client) ID, the secret, and the CIPP API (Function App) address.
2. On the ITFlow server:
   `PROBE_URL=<api address> PROBE_KEY=<partner-tenant-id>/<client-id> PROBE_SECRET=<secret> php nirogen/scripts/probe.php cipp`
   It prints counts and field names only.
3. Admin > RMM Providers > Add > CIPP (Microsoft 365). Link each tenant to its ITFlow client.
4. Maintenance > Cron > "Microsoft 365 people (CIPP)" - Run Now once, read the result, then leave it hourly.

Later: actions back into M365 (onboard/offboard a user from an ITFlow ticket through CIPP's API), building on
the onboarding/offboarding agent - only once the read sync is trusted.

## Billing

ITFlow invoices clients (tickets, time, recurring). Stripe is built in: Admin > Payment Providers > Stripe for
card payments on invoices, saved cards and autopay. A Wave (accounting) sync is on hold - if needed later,
Wave's GraphQL API can take invoices from ITFlow and payment status can be polled back (it has no webhooks).

## Policies

Each client gets policy documents (AI use, acceptable use, security, backup) from ITFlow document templates
under Admin > Document Templates, filled per client, versioned by ITFlow, and shared through the portal for
acknowledgement. The AI drafting (Ollama) personalizes a template from the client's profile.

## IT portal

ITFlow's client portal (`client/`) already gives clients tickets, invoices, quotes, documents and assets. NiroGEN
pages go in `client/custom/nirogen_*.php`: first a "Your IT health" page with backup status (MSP360), security
status (Huntress) and device status (Pulseway) for that client only.

## Documentation

ITFlow's documentation, KB, credentials vault, assets, networks and racks are NiroGEN's documentation system.
Migrate from Freshdesk solutions/knowledge base when ready (export -> ITFlow KB import).
