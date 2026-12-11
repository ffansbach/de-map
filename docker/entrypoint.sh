#!/bin/sh
# Start of the container: config files from the environment, the volume ready for www-data, and a first
# parse in the background if the map has no data yet. Then the web server (CMD).
set -eu

php /app/docker/setup.php
chown -R www-data:www-data /data
chown www-data:www-data /app/config/*.local.json 2>/dev/null || true
chmod 640 /app/config/*.local.json 2>/dev/null || true

if [ ! -f /data/cache/result_routers.json ] && [ "${FFK_PARSE_ON_START:-1}" = 1 ]; then
    echo "ffk-entrypoint: no result files yet, starting a first parse in the background"
    ffk-parse &
fi

exec "$@"
