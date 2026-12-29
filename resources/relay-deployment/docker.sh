# Prefer an accessible local engine, including rootless Docker.
DOCKER_SUDO=
local_engine() {
    case "${DOCKER_HOST:-}" in ''|unix://*) ;; *) fail 'Select a local Docker host first.' ;; esac
    endpoint=$($DOCKER_SUDO docker context inspect --format '{{.Endpoints.docker.Host}}') || return 1
    case "$endpoint" in unix://*) ;; *) fail 'Select a local Docker context first.' ;; esac
    if [ "$need_compose" = yes ]; then
        $DOCKER_SUDO docker compose version >/dev/null 2>&1 || return 1
    fi
    $DOCKER_SUDO docker info >/dev/null 2>&1
}

select_engine() {
    DOCKER_SUDO=
    local_engine && return 0
    [ -n "$SUDO" ] || return 1
    DOCKER_SUDO=$SUDO
    local_engine
}
