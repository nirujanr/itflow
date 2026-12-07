# NiroGEN integrations - plan and status

One rule runs through all of them: **use what ITFlow already has, and plug new tools into ITFlow's own
extension points.** Every tool that has devices and alerts becomes an *RMM Providers kind*, so it gets client
linking, asset sync, online status and alert-to-ticket (with auto-resolve) from ITFlow's existing, tested
machinery, and appears in Admin > RMM Providers and Admin > Cron like everything else.

| Tool | How it joins ITFlow | Status |
|---|---|---|
| Pulseway (RMM) | `nirogen/rmm/pulseway.php` RMM kind | Built, mock-tested. Run the probe against the live tenant. |
| Huntress (security) | `nirogen/rmm/huntress.php` RMM kind | Built, mock-tested. Run the probe. |
| MSP360 (backup) | `nirogen/rmm/msp360.php` RMM kind | Built against real field names, mock-tested. Run the probe to confirm paths. |
| Local AI (Ollama) | Built in: Admin > AI Providers, kind "Ollama" | Configure only |
| Network | Built in: Admin > Network Platforms (UniFi controller / UniFi OS / UniFi cloud) | Configure if UniFi; another vendor = new kind |
| Microsoft 365 | Built in for mail (Graph). Tenant data: phase 2 | Planned |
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

## Microsoft 365 - phase 2

Already there: shared mailbox ticketing and sending via Graph (Admin > Mail).

Planned (`nirogen/m365/`): a multi-tenant Entra app with GDAP to each client tenant, pulling users ->
contacts, licenses -> software/licenses, Intune devices -> assets (as an RMM kind), and Secure Score / risky
sign-ins -> tickets. Reuse the onboarding/offboarding agent work here. Decide first whether to keep CIPP as
the M365 engine and call its API from ITFlow, or call Graph directly - CIPP already solves GDAP consent and
token handling.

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
