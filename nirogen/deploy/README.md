# Local development instance (Docker)

A throwaway ITFlow on your own machine, flagged as **development** in ITFlow's own way
(`$config_dev_mode = true` in `config.php`, see `functions/dev_mode.php`):

- a red **DEVELOPMENT** badge on every agent page
- no email is sent (no test inbox is set), texts wait in the queue, the ticket mailbox isn't read,
  AI triage doesn't run, Stripe refuses every call, telemetry and log forwarding are off
- the CIPP mock sign-in (`NIROGEN_CIPP_LOGIN`) is honoured only while dev mode is on

**HTTPS is not bypassed.** ITFlow's default `$config_https_only = TRUE` stays on. The container serves
ITFlow over HTTPS on https://localhost:8443 with a self-signed certificate made when the image is built;
http://localhost:8080 only redirects there.

## Run it

Needs Docker Desktop (running) and Git for Windows. The scripts are bash: PowerShell runs them through
Git's bash.

**Windows PowerShell** (one command per line - Windows PowerShell 5.1 has no `&&`):

```powershell
git clone https://github.com/nirujanr/itflow.git
cd itflow
git checkout nirogen
& "C:\Program Files\Git\bin\bash.exe" nirogen/deploy/dev-setup.sh
& "C:\Program Files\Git\bin\bash.exe" nirogen/deploy/dev-test.sh
```

**Git Bash, WSL, macOS or Linux:**

```bash
git clone https://github.com/nirujanr/itflow.git && cd itflow && git checkout nirogen
nirogen/deploy/dev-setup.sh     # build, start, install, flag as dev - prints the sign-in once
nirogen/deploy/dev-test.sh      # CIPP sync against the mock tenant, 3 scenarios, PASS/FAIL checks
```

Open https://localhost:8443 and sign in as `dev@nirogen.local` with the password `dev-setup.sh` printed.
To choose it yourself: `ITFLOW_DEV_PASSWORD='something long' nirogen/deploy/dev-setup.sh`.
Lost it? `nirogen/deploy/dev-password.sh` asks for a new one (from PowerShell:
`& "C:\Program Files\Git\bin\bash.exe" nirogen/deploy/dev-password.sh`).

The browser warns about the certificate once, because it was made locally rather than by a public
authority. Accept it for localhost, or, to get no warning at all, install [mkcert](https://github.com/FiloSottile/mkcert),
run `mkcert -install && mkcert localhost`, and mount the two files over `/etc/ssl/certs/itflow-dev.crt`
and `/etc/ssl/private/itflow-dev.key` in `docker-compose.yml`.

## What's in the stack

| Service | What |
|---|---|
| `web` | PHP 8.3 + Apache (HTTPS), your working copy mounted at `/var/www/html`, ITFlow's cron every minute |
| `db` | MariaDB 11 (`itflow` / `itflow-dev`), kept in the `itflow-dev_itflow-db` volume |
| `mock` | Stand-ins for Microsoft sign-in and CIPP's API with a made-up tenant (`contoso.onmicrosoft.com`) |

`dev-test.sh` switches the mock between scenarios: 1 first sync, 2 promotion + leaver + new hire,
3 CIPP returns nobody (nothing may be archived).

## Reset

```bash
docker compose -f nirogen/deploy/docker-compose.yml down -v   # drops the dev database
```

Then delete `config.php` in the repo root (it is the dev one - `dev-setup.sh` marks it `NIROGEN DEV`
and refuses to touch any other) and run `dev-setup.sh` again.

## Never

- Don't copy this `config.php`, image or compose file to a server. Production is set up with ITFlow's
  installer on a real domain with a real certificate.
- Don't point a dev instance at real CIPP/Pulseway/Huntress/MSP360 keys unless you mean to - dev mode
  stops email and payments, not API calls to those tools (they are read-only, but still real data).
