#!/usr/bin/env bash

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"

supervisor_status=""
if command -v supervisorctl >/dev/null 2>&1; then
    supervisor_status="$(sudo supervisorctl status frankenphp 2>&1 || true)"
    if [[ ! "$supervisor_status" =~ ^frankenphp[[:space:]] ]] \
        && [[ "$supervisor_status" != *"ERROR (no such process)"* ]]; then
        echo "Unable to verify the Supervisor configuration; refusing to restart another service." >&2
        exit 1
    fi
fi

if [[ "$supervisor_status" =~ ^frankenphp[[:space:]] ]]; then
    echo "Restarting the Supervisor-managed CBT web server..."
    sudo supervisorctl restart frankenphp
    supervisor_status="$(sudo supervisorctl status frankenphp)"
    if [[ ! "$supervisor_status" =~ ^frankenphp[[:space:]]+RUNNING[[:space:]] ]]; then
        echo "The CBT web server did not reach RUNNING state." >&2
        exit 1
    fi
else
    echo "Restarting the systemd-managed CBT web server..."
    sudo systemctl restart frankenphp
    sleep 2
    sudo systemctl is-active --quiet frankenphp
fi

http_status="$(curl -fsS --max-time 10 --retry 5 --retry-delay 2 --retry-connrefused \
    --output /dev/null --write-out '%{http_code}' \
    "${CBT_HEALTH_CHECK_URL:-http://127.0.0.1:7000/login}")"
if [[ "$http_status" != "200" ]]; then
    echo "The CBT login health check returned HTTP $http_status instead of 200." >&2
    exit 1
fi

php artisan queue:restart
