sh <<'IDESK_DEPLOY'
__PRELUDE__
case "${HOME:-}" in /*) ;; *) fail 'An absolute HOME directory is required.' ;; esac
dir="$HOME/.config/idesk/relay-__UID__"
check_paths() {
    [ ! -L "$HOME" ] && [ ! -L "$HOME/.config" ] && [ ! -L "$HOME/.config/idesk" ] &&
        [ ! -L "$dir" ] && [ ! -L "$dir/compose.yaml" ] && [ ! -L "$dir/node_token" ] ||
        fail 'Refusing a symbolic link in the relay directory.'
}
check_paths
need_compose=yes
__DOCKER__
__INSTALL_DOCKER__

check_paths
mkdir -p "$dir"
cd "$dir"
chmod 700 .
[ ! -L ./compose.yaml ] && { [ ! -e ./compose.yaml ] || [ -f ./compose.yaml ]; } || fail 'Expected a regular compose.yaml file.'
reuse=__REUSE__
__INITIALIZE__
tmp=$(mktemp ./compose.yaml.XXXXXX)
cat <<'IDESK_COMPOSE' > "$tmp"
__COMPOSE__
IDESK_COMPOSE
[ ! -L ./compose.yaml ] && [ ! -d ./compose.yaml ] && mv -f "$tmp" ./compose.yaml || fail 'Cannot install compose.yaml.'
tmp=
$DOCKER_SUDO docker compose -f compose.yaml -p idesk-__UID__ up -d --force-recreate
IDESK_DEPLOY
