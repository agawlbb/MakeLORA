#!/usr/bin/env bash
set -euo pipefail
# Compatibility entrypoint for explicit activation of the event service.
# Prepare/start the tracked makelora-events Compose service first. Never build here.
dev ssh vps-admin 'sudo -n bash -s' <<'REMOTE'
set -euo pipefail
container=shared-frontend-makelora-events-1
docker exec "$container" php /run/site-private/makelora/app/bin/events.php --check
docker exec "$container" php -r '$s=stream_socket_client("tcp://127.0.0.1:8091",$code,$message,3); if (!$s) exit(1); fclose($s);'
if systemctl cat makelora-generation-retries.timer >/dev/null 2>&1; then
    systemctl disable --now makelora-generation-retries.timer
fi
# A running legacy oneshot may finish under the existing advisory job locks.
! systemctl is-active --quiet makelora-generation-retries.timer
echo 'MakeLORA event service is available; recurring retry timer is disabled.'
REMOTE
