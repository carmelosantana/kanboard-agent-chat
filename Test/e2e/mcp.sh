#!/usr/bin/env bash
# AgentChat's MCP tools over HTTP on a throwaway Kanboard, and McpServer's chat and lease tools on top of it.
# Usage: bash Test/e2e/mcp.sh /path/to/McpServer /path/to/Agents [/path/to/an/older/AgentChat]
# With an older AgentChat the chat tools run on both, and what they publish and answer must be identical.
# KB_IMAGE, MCP_TEST_PORT and DOCKER_SUBNET are optional.
set -euo pipefail
cd "$(dirname "$0")/../.."
mcp=$(cd "${1:?Pass a McpServer checkout}" && pwd)
agents=$(cd "${2:?Pass an Agents checkout}" && pwd)
export MCP_TEST_PORT=${MCP_TEST_PORT:-18271}
name=kb-mcp-agentchat-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT

cat >"$work/entry.sh" <<'ENTRY'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
ENTRY
chmod -R a+rX "$work"
network=()
if [[ -n "${DOCKER_SUBNET:-}" ]]; then
    docker network create --subnet "$DOCKER_SUBNET" "$name" >/dev/null
    network=(--network "$name")
fi

# Starts a fresh Kanboard with the given AgentChat and writes its fixture to seed.json.
serve() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker run --pull=never -d --name "$name" "${network[@]}" -p "127.0.0.1:$MCP_TEST_PORT:80" -e LOG_DRIVER=stderr \
        --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 \
        -v "$mcp:/var/www/app/plugins/McpServer:ro" -v "$agents:/var/www/app/plugins/Agents:ro" \
        -v "$1:/var/www/app/plugins/AgentChat:ro" -v "$work/entry.sh:/tmp/entry.sh:ro" \
        --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
    for i in {1..60}; do
        if curl -fs "http://127.0.0.1:$MCP_TEST_PORT/mcp/health" | grep '"status":"ok"'; then break; fi
        if [[ $i == 60 ]]; then docker logs "$name" | tail -20 >&2; exit 1; fi
        sleep 1
    done
    (umask 077; docker exec -i -u nginx -e "APP_URL=http://127.0.0.1:$MCP_TEST_PORT/" "$name" php <Test/e2e/mcp-seed.php >"$work/seed.json")
}
quiet_log() {
    if docker logs "$name" 2>&1 | grep -E 'refused provider|PHP (Warning|Fatal|Deprecated)|failed with'; then
        echo 'Unexpected lines in the server log' >&2
        exit 1
    fi
}

if [[ -n "${3:-}" ]]; then
    serve "$(cd "$3" && pwd)"
    node Test/e2e/mcp.mjs chat "$work/seed.json" >"$work/before.json"
fi
serve "$PWD"
node Test/e2e/mcp.mjs chat "$work/seed.json" >"$work/after.json"
echo 'PASS the four chat tools are listed, and their seven functions work'
if [[ -n "${3:-}" ]]; then
    diff "$work/before.json" "$work/after.json"
    echo "PASS the chat tools publish and answer the same ($(wc -l <"$work/after.json") lines) on the older AgentChat"
fi
node Test/e2e/mcp.mjs knowledge "$work/seed.json"
quiet_log
echo 'PASS nothing refused and no PHP errors in the server log'
