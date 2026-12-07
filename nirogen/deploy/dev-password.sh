#!/usr/bin/env bash
# NiroGEN DEV - set a new password for the local dev sign-in (dev@nirogen.local), when the one
# dev-setup.sh printed is lost. Asks for it without showing it. Only works on the dev stack:
# config.php must be the dev one (dev mode on).
#
#   nirogen/deploy/dev-password.sh
#   & "C:\Program Files\Git\bin\bash.exe" nirogen/deploy/dev-password.sh      (Windows PowerShell)
set -euo pipefail

CONTAINER="${ITFLOW_DEV_CONTAINER:-itflow-dev-web-1}"
EMAIL="${ITFLOW_DEV_EMAIL:-dev@nirogen.local}"

docker inspect "$CONTAINER" >/dev/null 2>&1 || { echo "The dev container ($CONTAINER) isn't running - start it with dev-setup.sh."; exit 1; }

read -rsp "New password for $EMAIL (at least 8 characters): " pw1; echo
read -rsp "Type it again: " pw2; echo
[ "$pw1" = "$pw2" ] || { echo "They don't match - nothing changed."; exit 1; }
[ "${#pw1}" -ge 8 ] || { echo "Too short - nothing changed."; exit 1; }

# The password goes in on stdin, never on a command line
printf '%s' "$pw1" | MSYS_NO_PATHCONV=1 docker exec -i -e DEV_EMAIL="$EMAIL" "$CONTAINER" php -r '
chdir("/var/www/html");
require "config.php";
require "functions.php";
if (!function_exists("devModeOn") || !devModeOn()) { fwrite(STDERR, "Not a dev ITFlow (dev mode is off) - nothing changed.\n"); exit(1); }
$email = escapeSql(getenv("DEV_EMAIL"));
$row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_email = \"$email\" AND user_archived_at IS NULL"));
if (!$row) { fwrite(STDERR, "No active user $email - nothing changed.\n"); exit(1); }
userSetPassword($row["user_id"], stream_get_contents(STDIN));
echo "Password set for " . getenv("DEV_EMAIL") . " - sign in at https://localhost:8443\n";
'
