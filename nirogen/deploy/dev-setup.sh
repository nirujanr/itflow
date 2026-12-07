#!/usr/bin/env bash
# NiroGEN ITFlow - bring up the local DEVELOPMENT instance.
#
#   nirogen/deploy/dev-setup.sh
#
# Builds and starts the stack, installs ITFlow with its own CLI installer (scripts/setup_cli.php),
# then flags it as development in config.php:
#   $config_dev_mode = true    - red DEVELOPMENT badge; no email, texts, Stripe, AI triage or ticket mailbox
#   $config_https_only stays TRUE - the stack serves HTTPS itself, nothing is bypassed
#
# Sign in at https://localhost:8443 with the account printed at the end.
set -euo pipefail
# Git Bash on Windows rewrites /linux/paths in arguments before Docker sees them - not here
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
COMPOSE="docker compose -f docker-compose.yml"
ROOT="$(cd ../.. && pwd)"

if [ -f "$ROOT/config.php" ] && ! grep -q 'NIROGEN DEV' "$ROOT/config.php"; then
  echo "config.php already exists and isn't a NiroGEN dev config - refusing to touch it." >&2
  exit 1
fi

$COMPOSE up -d --build --wait

if [ ! -f "$ROOT/config.php" ]; then
  echo "Installing ITFlow..."
  DEV_PASSWORD="${ITFLOW_DEV_PASSWORD:-$(openssl rand -base64 18 | tr -d '/+=' | cut -c1-20)}"
  $COMPOSE exec -T \
    -e ITFLOW_SETUP_PASSWORD=itflow-dev \
    -e ITFLOW_SETUP_USER_PASSWORD="$DEV_PASSWORD" \
    web php scripts/setup_cli.php --non-interactive --skip-get-started \
      --host=db --username=itflow --database=itflow \
      --base-url=localhost:8443 --repo-branch=nirogen \
      --company-name="NiroGEN Inc (DEV)" --country="Canada" --timezone=America/Toronto \
      --user-name="NiroGEN Dev Admin" --user-email=dev@nirogen.local

  # Flag it as development, the way Admin > Backup does (functions/dev_mode.php)
  $COMPOSE exec -T web php -r '
    $f = "/var/www/html/config.php";
    $c = file_get_contents($f);
    $c = rtrim(preg_replace("/\?>\s*$/", "", $c)) . "\n\n// NIROGEN DEV - local Docker development instance (nirogen/deploy/dev-setup.sh)\n\$config_dev_mode = true;\n\$config_dev_mail_to = \"\";\n";
    file_put_contents($f, $c);'
  $COMPOSE exec -T web bash -c 'chown -R www-data:www-data /var/www/html/uploads'

  echo
  echo "ITFlow DEV is up:  https://localhost:8443"
  echo "  sign in:         dev@nirogen.local"
  echo "  password:        $DEV_PASSWORD   (shown once - save it)"
else
  echo "ITFlow DEV is up:  https://localhost:8443  (already installed)"
fi

$COMPOSE exec -T web php -r '
  require "/var/www/html/config.php";
  echo "  dev mode:        " . (!empty($config_dev_mode) ? "ON" : "OFF") . "\n";
  echo "  HTTPS-only:      " . (!empty($config_https_only) ? "ON" : "OFF") . "\n";'
echo "The browser will warn about the self-signed certificate once - see nirogen/deploy/README.md."
