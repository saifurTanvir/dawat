#!/usr/bin/env bash
# F134: one-time setup of the road router (OSRM) for office rounds — free, on this server.
# Run as root after setup-server.sh:
#
#   curl -fsSL https://raw.githubusercontent.com/saifurTanvir/dawat/main/deploy/setup-osrm.sh | sudo bash
#
# What it does (safe to run again):
#   * installs Docker (Ubuntu's docker.io package);
#   * adds a 2 GB swap file if the server has none, so a busy moment cannot run it out of memory;
#   * makes /var/www/dawat/shared/osrm, owned by the deploy user — the "Build road map" GitHub
#     workflow copies the Dhaka road map there (the map is built on GitHub, not here);
#   * runs OSRM in Docker on 127.0.0.1:5055 only (never open to the internet), capped at 900 MB,
#     and restarts it by itself whenever a new map arrives.
# Production and staging both use this one router.
set -euo pipefail

DEPLOY_USER=deploy
DIR=/var/www/dawat/shared/osrm
IMAGE=ghcr.io/project-osrm/osrm-backend:v5.27.1

log() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
[ "$(id -u)" -eq 0 ] || { echo "Run as root (sudo bash ...)" >&2; exit 1; }
id "$DEPLOY_USER" >/dev/null 2>&1 || { echo "Run setup-server.sh first (no '$DEPLOY_USER' user)." >&2; exit 1; }

log "Docker"
if ! command -v docker >/dev/null 2>&1; then
    apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq docker.io
fi
systemctl enable --now docker >/dev/null

log "Swap"
if [ "$(swapon --noheadings | wc -l)" -eq 0 ]; then
    fallocate -l 2G /swapfile 2>/dev/null || dd if=/dev/zero of=/swapfile bs=1M count=2048 status=none
    chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
    sysctl -q vm.swappiness=10 && echo 'vm.swappiness=10' > /etc/sysctl.d/90-dawat-swap.conf
    echo "added a 2 GB swap file"
else
    echo "swap already on"
fi

log "Folder for the road map ($DIR)"
install -d -o "$DEPLOY_USER" -g www-data -m 775 "$DIR"

log "Router service"
if ss -ltn 2>/dev/null | grep -q '127.0.0.1:5055 \|0.0.0.0:5055 \|\[::\]:5055 ' && ! docker ps --format '{{.Names}}' | grep -qx dawat-osrm; then
    echo "Port 5055 is already used by something else on this server; tell Claude." >&2; exit 1
fi
docker pull -q "$IMAGE" >/dev/null
cat > /etc/systemd/system/dawat-osrm.service <<UNIT
[Unit]
Description=Dawat road router (OSRM) for office rounds
After=docker.service
Requires=docker.service
ConditionPathExists=$DIR/current/dhaka.osrm.mldgr

[Service]
Restart=always
RestartSec=10
ExecStartPre=-/usr/bin/docker rm -f dawat-osrm
ExecStart=/usr/bin/docker run --rm --name dawat-osrm --memory 900m -p 127.0.0.1:5055:5000 -v $DIR/current:/data:ro $IMAGE osrm-routed --algorithm mld --max-table-size 200 /data/dhaka.osrm
ExecStop=/usr/bin/docker stop dawat-osrm

[Install]
WantedBy=multi-user.target
UNIT
# A new map from the workflow touches READY: restart the router on it.
cat > /etc/systemd/system/dawat-osrm-reload.path <<UNIT
[Unit]
Description=Restart the Dawat road router when a new map arrives

[Path]
PathChanged=$DIR/READY

[Install]
WantedBy=multi-user.target
UNIT
cat > /etc/systemd/system/dawat-osrm-reload.service <<UNIT
[Unit]
Description=Restart the Dawat road router on a new map

[Service]
Type=oneshot
ExecStart=/bin/systemctl restart dawat-osrm.service
UNIT
systemctl daemon-reload
systemctl enable --now dawat-osrm-reload.path >/dev/null
systemctl enable dawat-osrm.service >/dev/null
if [ -e "$DIR/current/dhaka.osrm.mldgr" ]; then
    systemctl restart dawat-osrm.service
    echo "router started on the map already here"
else
    echo "No map yet: in GitHub run Actions → \"Build road map\" → Run workflow. The router starts when it arrives."
fi

log "Check"
for i in $(seq 1 20); do
    if curl -fsS "http://127.0.0.1:5055/table/v1/bike/90.4260,23.7850;90.4160,23.7810" >/dev/null 2>&1; then echo "router answers on 127.0.0.1:5055"; break; fi
    [ -e "$DIR/current/dhaka.osrm.mldgr" ] || break
    sleep 2
done

log "Done"
