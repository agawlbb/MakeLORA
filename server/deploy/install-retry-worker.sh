#!/usr/bin/env bash
set -euo pipefail
# Source must already be deployed. Run this from the VM development container.
ssh vps-admin 'sudo -n bash -s' <<'REMOTE'
set -euo pipefail
app=/opt/services/shared-frontend/private/makelora/app/deploy
install -d -m 0700 -o 33 -g 33 /opt/services/shared-frontend/data/makelora/private/work
install -D -m 0755 "$app/pending-work.py" /usr/local/libexec/makelora-pending-work
install -m 0644 "$app/makelora-pending-work.path" /etc/systemd/system/
install -m 0644 "$app/makelora-pending-work.service" /etc/systemd/system/
systemctl daemon-reload
systemctl enable makelora-pending-work.service
systemctl enable --now makelora-pending-work.path
systemctl start makelora-pending-work.service
REMOTE
