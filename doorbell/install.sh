#!/usr/bin/env bash
set -euo pipefail

# Write one user service. Start it through systemd or BigBucket when switching the hooks.
# For several identities, assign distinct 127/8 addresses at port 4177 and set each hook's
# CHAT_URL to its identity's address. The token file contains only the personal token.
if (( $# < 3 || $# > 4 )); then
    echo "usage: $0 AGENT TOKEN_FILE KANBOARD_URL [LOOPBACK_ADDRESS]" >&2
    exit 2
fi

agent=$1
token_file=$(realpath -e -- "$2")
kanboard=${3%/}
host=${4:-127.0.0.1}
php_bin=$(command -v php)
entry=$(realpath -e -- "$(dirname -- "$0")/doorbell.php")

if [[ ! $agent =~ ^[A-Za-z0-9_.-]+$ || ! -f $token_file || ! -r $token_file ||
      ! $kanboard =~ ^https?://[^[:space:]?#]+$ ||
      ! $host =~ ^127\.([0-9]{1,3}\.){2}[0-9]{1,3}$ ]]; then
    echo "doorbell: supply an agent name, readable token file, Kanboard URL and IPv4 loopback address" >&2
    exit 2
fi
# shellcheck disable=SC2016
if ! "$php_bin" -r 'exit(extension_loaded("curl") && filter_var($argv[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 0 : 1);' "$host"; then
    echo "doorbell: need PHP cURL and a valid IPv4 loopback address" >&2
    exit 2
fi

systemd_quote() {
    local value=$1
    [[ ! $value =~ [[:cntrl:]] ]] || return 2
    value=${value//\\/\\\\}
    value=${value//\"/\\\"}
    value=${value//%/%%}
    printf '"%s"' "$value"
}

token_setting=$(systemd_quote "DOORBELL_TOKEN_FILE=$token_file")
board_setting=$(systemd_quote "DOORBELL_KANBOARD=$kanboard")
exec_php=$(systemd_quote "$php_bin")
exec_entry=$(systemd_quote "$entry")
unit_dir=${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user
mkdir -p -- "$unit_dir"
unit="$unit_dir/agentchat-doorbell@$agent.service"
temp=$(mktemp "$unit_dir/.agentchat-doorbell.XXXXXXXX")
trap 'rm -f -- "$temp"' EXIT
cat > "$temp" <<UNIT
[Unit]
Description=AgentChat doorbell for $agent

[Service]
Type=simple
ExecStart=:$exec_php $exec_entry
Environment=DOORBELL_AGENT=$agent
Environment=$token_setting
Environment=$board_setting
Environment=DOORBELL_HOST=$host
Environment=DOORBELL_PORT=4177
StateDirectory=agentchat-doorbell/$agent
UMask=0077
Restart=on-failure
RestartSec=2

[Install]
WantedBy=default.target
UNIT
mv -- "$temp" "$unit"
printf '%s\n' "$unit"
