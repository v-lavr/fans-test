#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
tmp=$(mktemp -d)
trap 'rm -f "$tmp/RefreshProfile.php" "$tmp/RefreshProfileJob.php" "$tmp/bootstrap.php"; rmdir "$tmp"' EXIT
patch -s -o "$tmp/RefreshProfile.php" app/Profiles/Actions/RefreshProfile.php < evidence/incident.patch
patch -s -o "$tmp/RefreshProfileJob.php" app/Jobs/RefreshProfileJob.php < evidence/incident-job.patch
cat > "$tmp/bootstrap.php" <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
require __DIR__.'/RefreshProfile.php';
require __DIR__.'/RefreshProfileJob.php';
PHP
INCIDENT_MODE=broken INCIDENT_REPORT=1 php -d auto_prepend_file="$tmp/bootstrap.php" vendor/bin/phpunit "${1:-tests/Incident/QueueIncidentTest.php}"
