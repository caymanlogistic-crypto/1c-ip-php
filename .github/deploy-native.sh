#!/usr/bin/env bash
set -euo pipefail

project=$1
run=$2
attempt=$3
commit=$4
operation=${5:-release}
[[ "$project" =~ ^(lk|ip)$ && "$run" =~ ^[1-9][0-9]{0,17}$ &&
   "$attempt" =~ ^[1-9][0-9]{0,8}$ && "$commit" =~ ^[0-9a-f]{40}$ && $# -le 5 ]]
[[ "$operation" == release || ( "$project" == ip && "$operation" == release-production ) ]]
[[ "$DEPLOY_HOST" =~ ^[0-9.]+$ && "$DEPLOY_PORT" =~ ^[0-9]{1,5}$ ]]
read -r -a knock_ports <<< "$DEPLOY_KNOCK"
[[ ${#knock_ports[@]} -eq 3 ]]
for port in "${knock_ports[@]}"; do
    [[ "$port" =~ ^[0-9]{1,5}$ ]]
done

umask 077
ssh_dir=$(mktemp -d)
trap 'rm -rf -- "$ssh_dir"' EXIT
printf '%s\n' "$DEPLOY_KEY" > "$ssh_dir/key"
printf '%s\n' "$DEPLOY_KNOWN_HOSTS" > "$ssh_dir/known_hosts"
unset DEPLOY_KEY DEPLOY_KNOWN_HOSTS DEPLOY_KNOCK

for port in "${knock_ports[@]}"; do
    curl -4 --noproxy '*' --silent --output /dev/null --connect-timeout 0.6 \
        --max-time 0.8 --retry 0 "http://$DEPLOY_HOST:$port/" || true
done

ssh -4 -T -p "$DEPLOY_PORT" -i "$ssh_dir/key" \
    -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes \
    -o UserKnownHostsFile="$ssh_dir/known_hosts" -o GlobalKnownHostsFile=/dev/null \
    -o ConnectTimeout=12 -o ServerAliveInterval=20 -o ServerAliveCountMax=3 \
    "dltk-ci-$project@$DEPLOY_HOST" "$operation $run $attempt $commit"
