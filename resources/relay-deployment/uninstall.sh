sh <<'IDESK_UNINSTALL'
__PRELUDE__
set -f
project=idesk-__UID__
printf 'Remove %s, its data, volumes and token on this host? [y/N] ' "$project" >/dev/tty
IFS= read -r consent </dev/tty
case "$consent" in y|Y|yes|YES) ;; *) exit 0 ;; esac

case "${HOME:-}" in /*) ;; *) fail 'An absolute HOME directory is required.' ;; esac
home_dir="$HOME/.config/idesk/relay-__UID__"
panel_dir=/opt/idesk/relay-__UID__
check_paths() {
    [ ! -L "$HOME" ] && [ ! -L "$HOME/.config" ] && [ ! -L "$HOME/.config/idesk" ] &&
        [ ! -L "$home_dir" ] && [ ! -L "$home_dir/compose.yaml" ] || fail 'Unsafe relay home path.'
    [ ! -L /opt ] && [ ! -L /opt/idesk ] || fail 'Unsafe /opt path.'
    if [ "$panel_present" = yes ]; then
        $SUDO test ! -L "$panel_dir" && $SUDO test ! -L "$panel_dir/compose.yaml" || fail 'Unsafe 1Panel relay path.'
    fi
}
panel_present=no
check_paths
if [ -d /opt/idesk ] && { [ ! -x /opt/idesk ] || [ -e "$panel_dir" ] || [ -L "$panel_dir" ]; }; then
    require_root
    $SUDO test -d /opt/idesk || fail 'Cannot inspect /opt/idesk.'
    if $SUDO test -e "$panel_dir" || $SUDO test -L "$panel_dir"; then
        panel_present=yes
        check_paths
    fi
fi
need_compose=no
if [ -f "$home_dir/compose.yaml" ] || { [ "$panel_present" = yes ] && $SUDO test -f "$panel_dir/compose.yaml"; }; then
    need_compose=yes
fi
__DOCKER__
select_engine || fail 'Cannot access the local Docker service. No files removed.'
if [ "$panel_present" = yes ] && [ "$DOCKER_SUDO" != "$SUDO" ]; then
    # Never mix a user's rootless engine with the privileged 1Panel engine.
    engine=$(docker info --format '{{.ID}}')
    DOCKER_SUDO=$SUDO
    local_engine && [ -n "$engine" ] && [ "$engine" = "$($SUDO docker info --format '{{.ID}}')" ] ||
        fail 'Different Docker engines detected. Select the local 1Panel engine first.'
fi

# Never pass a file from a different project to Compose.
check_project() {
    file=$1
    shift
    if "$@" test -f "$file"; then
        "$@" grep -Fqx "name: $project" "$file" &&
            "$@" grep -Fq 'IDESK_NODE_UID: "__UID__"' "$file" || fail 'Unexpected Compose project. Check compose.yaml.'
    fi
}
check_project "$home_dir/compose.yaml"
if [ "$panel_present" = yes ]; then check_project "$panel_dir/compose.yaml" $SUDO; fi

if [ -f "$home_dir/compose.yaml" ]; then
    $DOCKER_SUDO docker compose -f "$home_dir/compose.yaml" -p "$project" down -v --remove-orphans
fi
if [ "$panel_present" = yes ] && $SUDO test -f "$panel_dir/compose.yaml"; then
    $SUDO docker compose -f "$panel_dir/compose.yaml" -p "$project" down -v --remove-orphans
fi

# 1Panel can keep its compose file outside both relay directories.
label="com.docker.compose.project=$project"
containers=$($DOCKER_SUDO docker ps -aq --no-trunc --filter "label=$label")
for container in $containers; do
    $DOCKER_SUDO docker stop "$container"
    $DOCKER_SUDO docker rm "$container"
done
networks=$($DOCKER_SUDO docker network ls -q --no-trunc --filter "label=$label")
for network in $networks; do
    $DOCKER_SUDO docker network rm "$network"
done
volumes=$($DOCKER_SUDO docker volume ls -q --filter "label=$label")
for volume in $volumes; do
    $DOCKER_SUDO docker volume rm "$volume"
done

check_paths
if [ -d "$home_dir" ]; then
    rm -rf "$home_dir"
    rmdir "$HOME/.config/idesk" 2>/dev/null || :
fi
if [ "$panel_present" = yes ] && $SUDO test -d "$panel_dir"; then
    $SUDO rm -rf "$panel_dir"
    $SUDO rmdir /opt/idesk 2>/dev/null || :
fi
printf 'Removed %s. Docker remains installed and running.\n' "$project"
printf '%s\n' 'If using 1Panel, remove its Compose record as well. Disable or delete the node in the iDesk console.'
IDESK_UNINSTALL
