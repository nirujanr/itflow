#!/usr/bin/env bash
# NiroGEN ITFlow - run the CIPP integration end to end against the mock, inside the DEV stack.
#
#   nirogen/deploy/dev-test.sh
#
# Adds a "Contoso (DEV)" client and a CIPP provider pointing at the mock, links the mock tenant,
# then runs ITFlow's real cron jobs through three scenarios and checks the results:
#   1 first sync   2 promotion + leaver + new hire   3 CIPP returns nobody (nothing may be archived)
# Refuses to run unless config.php has $config_dev_mode = true.
set -euo pipefail
# Git Bash on Windows rewrites /linux/paths in arguments before Docker sees them - not here
export MSYS_NO_PATHCONV=1
cd "$(dirname "$0")"
COMPOSE="docker compose -f docker-compose.yml"
SQL="$COMPOSE exec -T db mariadb -uitflow -pitflow-dev itflow"

$COMPOSE exec -T web php -r 'require "/var/www/html/config.php"; exit(empty($config_dev_mode) ? 1 : 0);' \
  || { echo "Not a development instance (no \$config_dev_mode) - refusing to run." >&2; exit 1; }

echo "== Seeding the test client and CIPP provider"
$SQL <<'EOF'
UPDATE settings SET config_enable_cron = 1 WHERE company_id = 1;
INSERT INTO clients (client_name, client_currency_code)
  SELECT 'Contoso (DEV)', 'CAD' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM clients WHERE client_name = 'Contoso (DEV)');
SET @client = (SELECT client_id FROM clients WHERE client_name = 'Contoso (DEV)');
INSERT INTO contacts (contact_name, contact_email, contact_title, contact_client_id)
  SELECT 'Bob B', 'Bob@Contoso.example', 'Owner', @client FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM contacts WHERE contact_client_id = @client AND contact_email = 'Bob@Contoso.example');
INSERT INTO rmm_providers (rmm_provider_kind, rmm_provider_name, rmm_provider_api_url, rmm_provider_api_key, rmm_provider_api_secret)
  SELECT 'cipp', 'CIPP (DEV mock)', 'http://mock:8099', 'dev-partner-tenant/dev-client', 'dev-secret' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM rmm_providers WHERE rmm_provider_name = 'CIPP (DEV mock)');
SET @provider = (SELECT rmm_provider_id FROM rmm_providers WHERE rmm_provider_name = 'CIPP (DEV mock)');
INSERT INTO rmm_clients (rmm_client_provider_id, rmm_client_remote_id, rmm_client_name, rmm_client_client_id)
  SELECT @provider, 'contoso.onmicrosoft.com', 'Contoso (DEV mock)', @client FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM rmm_clients WHERE rmm_client_provider_id = @provider);
EOF

show() {
  $SQL -t <<'EOF'
SET @client = (SELECT client_id FROM clients WHERE client_name = 'Contoso (DEV)');
SELECT contact_name AS contact, contact_email AS email, contact_title AS title, IFNULL(contact_mobile,'') AS mobile,
       IF(contact_archived_at IS NULL, 'active', 'ARCHIVED') AS status
  FROM contacts WHERE contact_client_id = @client ORDER BY contact_id;
SELECT software_name AS licence, software_seats AS seats,
       IFNULL((SELECT GROUP_CONCAT(contact_name ORDER BY contact_name SEPARATOR ', ') FROM software_contacts sc
               JOIN contacts c ON c.contact_id = sc.contact_id WHERE sc.software_id = software.software_id), '') AS held_by
  FROM software WHERE software_client_id = @client ORDER BY software_id;
SELECT asset_name AS device, CONCAT(asset_make, ' ', asset_model) AS model, asset_serial AS serial, IFNULL(contact_name, '-') AS user
  FROM assets LEFT JOIN contacts ON contact_id = asset_contact_id WHERE asset_client_id = @client ORDER BY asset_id;
EOF
}
run() {
  echo "== Scenario $1: $2"
  $COMPOSE exec -T mock sh -c "echo $1 > /tmp/nirogen_scenario"
  $COMPOSE exec -T -u www-data web php cron/rmm_sync.php | sed 's/^/   rmm_sync: /'
  $COMPOSE exec -T -u www-data web php nirogen/cron/cipp_sync.php | sed 's/^/   cipp_sync: /'
  show
}
check() {  # check <description> <SQL returning 1 when true>
  if [ "$($SQL -N -e "$2")" = "1" ]; then echo "   PASS  $1"; else echo "   FAIL  $1"; FAILED=1; fi
}
FAILED=0
C="(SELECT client_id FROM clients WHERE client_name = 'Contoso (DEV)')"

run 1 "first sync"
check "only the 2 licensed users are contacts" "SELECT COUNT(*) = 2 FROM contacts WHERE contact_client_id = $C AND contact_archived_at IS NULL"
check "Bob matched by email, hand-set title kept" "SELECT COUNT(*) = 1 FROM contacts WHERE contact_client_id = $C AND contact_title = 'Owner'"
check "free licence not brought in" "SELECT COUNT(*) = 2 FROM software WHERE software_client_id = $C"
check "both laptops are assets with their user" "SELECT COUNT(*) = 2 FROM assets WHERE asset_client_id = $C AND asset_contact_id > 0"

run 2 "Alice promoted, Bob leaves, Erin hired"
check "Alice's new title followed M365" "SELECT COUNT(*) = 1 FROM contacts WHERE contact_email = 'alice@contoso.example' AND contact_title = 'Senior Analyst'"
check "Bob archived, not deleted" "SELECT COUNT(*) = 1 FROM contacts WHERE contact_title = 'Owner' AND contact_archived_at IS NOT NULL"
check "Bob lost his licence seat" "SELECT COUNT(*) = 0 FROM software_contacts sc JOIN contacts c USING (contact_id) WHERE c.contact_title = 'Owner'"
check "Erin added with both licences" "SELECT COUNT(*) = 2 FROM software_contacts sc JOIN contacts c USING (contact_id) WHERE c.contact_email = 'erin@contoso.example'"

run 3 "CIPP returns nobody"
check "nobody else archived" "SELECT COUNT(*) = 2 FROM contacts WHERE contact_client_id = $C AND contact_archived_at IS NULL"
check "licence seats untouched" "SELECT COUNT(*) = 3 FROM software_contacts sc JOIN software s USING (software_id) WHERE s.software_client_id = $C"

$COMPOSE exec -T mock sh -c "echo 1 > /tmp/nirogen_scenario"
echo
[ $FAILED -eq 0 ] && echo "All CIPP checks passed. Open https://localhost:8443 > Contoso (DEV) to see it in ITFlow." || { echo "Some checks failed."; exit 1; }
