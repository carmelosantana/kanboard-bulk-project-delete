#!/usr/bin/env bash
# The MCP tools over real HTTP, and the web pages behind them: this checkout and McpServer on a throwaway Kanboard.
# Usage: PLAYWRIGHT=/path/to/node_modules/playwright bash Test/e2e/mcp.sh /path/to/McpServer
# Optional: KB_IMAGE, MCP_TEST_PORT, DOCKER_SUBNET, SHOTS (a folder for screenshots).
set -euo pipefail
cd "$(dirname "$0")/../.."
server=$(cd "${1:?Pass a McpServer checkout, 0.7.0 or later}" && pwd)
export MCP_TEST_PORT=${MCP_TEST_PORT:-18232}
name=kb-mcp-bulkprojectdelete-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT

cat >"$work/entry.sh" <<'SH'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
SH
chmod -R a+rX "$work"

docker network create ${DOCKER_SUBNET:+--subnet "$DOCKER_SUBNET"} "$name" >/dev/null
docker run --pull=never -d --name "$name" --network "$name" -p "127.0.0.1:$MCP_TEST_PORT:80" \
    --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 -e LOG_DRIVER=stderr \
    -v "$server:/var/www/app/plugins/McpServer:ro" -v "$PWD:/var/www/app/plugins/BulkProjectDelete:ro" \
    -v "$work/entry.sh:/tmp/entry.sh:ro" --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
for i in {1..45}; do
    if curl -fs "http://127.0.0.1:$MCP_TEST_PORT/mcp/health"; then echo; break; fi
    if [[ $i == 45 ]]; then docker logs "$name" 2>&1 | tail -20 >&2; exit 1; fi
    sleep 1
done

umask 077
docker exec -i -u nginx -e ORIGIN="http://127.0.0.1:$MCP_TEST_PORT/" "$name" php >"$work/seed.json" <Test/e2e/seed.php
node Test/e2e/mcp.mjs "$work/seed.json"

docker logs "$name" >"$work/log" 2>&1
if grep -E 'refused provider|PHP (Fatal|Warning|Deprecated)' "$work/log"; then echo 'Unexpected log lines' >&2; exit 1; fi
echo 'PASS no refused provider and no PHP error in the log'
