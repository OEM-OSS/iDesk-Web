compose_available() {
    command -v docker >/dev/null 2>&1 || return 1
    docker compose version >/dev/null 2>&1 ||
        { [ -n "$SUDO" ] && $SUDO docker compose version >/dev/null 2>&1; }
}

start_docker() {
    require_root
    if command -v rc-service >/dev/null 2>&1; then
        $SUDO rc-update add docker default
        $SUDO rc-service docker start
    elif command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
        $SUDO systemctl enable --now docker
    elif command -v service >/dev/null 2>&1; then
        $SUDO service docker start
    else
        fail 'Start the Docker service and run this command again.'
    fi
}

wait_engine() {
    attempt=0
    while [ "$attempt" -lt 10 ]; do
        sleep 1
        if select_engine; then return 0; fi
        attempt=$((attempt + 1))
    done
    fail 'Cannot access the local Docker service and Compose plugin after 10 checks. Check permissions.'
}

download() {
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --connect-timeout 15 --max-time 120 "$1"
    elif command -v wget >/dev/null 2>&1; then
        wget -qO- "$1"
    else
        fail 'Install curl or wget to download Docker.'
    fi
}

aliyun_apt() {
    distro=$ID
    suite=${VERSION_CODENAME:-}
    case "$suite" in ''|*[!a-z0-9.-]*) fail 'Missing or invalid VERSION_CODENAME in /etc/os-release.' ;; esac
    base=https://mirrors.aliyun.com/docker-ce/linux/$distro
    download "$base/gpg" > "$work/docker.asc"
    grep -q '^-----BEGIN PGP PUBLIC KEY BLOCK-----' "$work/docker.asc" || fail 'Invalid Docker repository key.'
    key=/etc/apt/keyrings/idesk-docker.asc
    repo=/etc/apt/sources.list.d/idesk-docker.list
    $SUDO mkdir -p -m 755 /etc/apt/keyrings
    printf 'deb [arch=%s signed-by=%s] %s %s stable\n' "$(dpkg --print-architecture)" "$key" "$base" "$suite" > "$work/docker.list"
    $SUDO cp "$work/docker.asc" "$key"
    $SUDO cp "$work/docker.list" "$repo"
    $SUDO chmod 644 "$key" "$repo"
    $SUDO apt-get update
    $SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin
}

install_rpm() {
    base=https://download.docker.com
    if [ "$source_id" = 2 ]; then base=https://mirrors.aliyun.com/docker-ce; fi
    case "$ID" in
        fedora) url=$base/linux/fedora/docker-ce.repo ;;
        *) url=$base/linux/centos/docker-ce.repo ;;
    esac
    download "$url" > "$work/docker.repo"
    grep -q '^\[docker-ce-stable\]' "$work/docker.repo" || fail 'Invalid Docker repository file.'
    sed "s|https://download[.]docker[.]com|$base|g" "$work/docker.repo" > "$work/docker-ce.repo"
    $SUDO cp "$work/docker-ce.repo" /etc/yum.repos.d/docker-ce.repo
    $SUDO chmod 644 /etc/yum.repos.d/docker-ce.repo
    if command -v dnf >/dev/null 2>&1; then
        $SUDO dnf install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin
    else
        $SUDO yum install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin
    fi
}

install_docker() (
    # The package manager must create system files with normal read permissions.
    umask 022
    work=$(mktemp -d /tmp/idesk-docker.XXXXXX)
    trap 'rm -f "$work"/*; rmdir "$work"' 0
    trap 'exit 1' HUP INT TERM
    if command -v apk >/dev/null 2>&1; then
        release=$(sed -n '1p' /etc/alpine-release 2>/dev/null || :)
        if [ "$source_id" = 2 ] && printf '%s\n' "$release" | grep -Eq '^[0-9]+\.[0-9]+(\.[0-9]+)?$'; then
            release=$(printf '%s\n' "$release" | cut -d. -f1,2)
            base=https://mirrors.aliyun.com/alpine/v$release
            printf '%s\n' "$base/main" "$base/community" > "$work/repositories"
            $SUDO apk --repositories-file "$work/repositories" add --no-cache docker docker-cli-compose
        else
            $SUDO apk add --no-cache docker docker-cli-compose
        fi
    elif command -v pacman >/dev/null 2>&1; then
        $SUDO pacman -Sy --noconfirm docker docker-compose
    else
        ID=
        if [ -r /etc/os-release ]; then . /etc/os-release; fi
        if ! command -v curl >/dev/null 2>&1 && ! command -v wget >/dev/null 2>&1; then
            if command -v apt-get >/dev/null 2>&1; then
                $SUDO apt-get update
                $SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl
            elif command -v dnf >/dev/null 2>&1; then
                $SUDO dnf install -y ca-certificates curl
            elif command -v yum >/dev/null 2>&1; then
                $SUDO yum install -y ca-certificates curl
            elif command -v zypper >/dev/null 2>&1; then
                $SUDO zypper --non-interactive install ca-certificates curl
            fi
        fi
        # Use the selected mirror directly where we know the repository layout.
        if [ "$source_id" = 2 ]; then
            case "$ID" in
                debian|ubuntu) aliyun_apt; exit ;;
                centos|rhel|rocky|almalinux|fedora) install_rpm; exit ;;
            esac
        fi
        if download https://get.docker.com > "$work/install.sh" && grep -q '^#!/bin/sh' "$work/install.sh"; then
            if [ "$source_id" = 2 ]; then
                if $SUDO sh "$work/install.sh" --mirror Aliyun; then exit 0; fi
            elif $SUDO sh "$work/install.sh"; then
                exit 0
            fi
        fi
        case "$ID" in
            opensuse*)
                printf '%s\n' 'Using openSUSE distribution packages.'
                $SUDO zypper --non-interactive install docker docker-compose
                ;;
            centos|rhel|rocky|almalinux|fedora) install_rpm ;;
            debian|ubuntu) fail 'Docker official installation failed. Check connectivity or select Aliyun.' ;;
            *) fail 'Install Docker and the Compose plugin for this distribution, then retry.' ;;
        esac
    fi
)

needs_start=no
if ! compose_available; then
    printf 'Install the latest Docker and Compose plugin? [y/N] ' >/dev/tty
    IFS= read -r consent </dev/tty
    case "$consent" in y|Y|yes|YES) ;; *) exit 0 ;; esac
    require_root
    printf '%s\n' '1) Official (international)' '2) Aliyun (mainland China)' >/dev/tty
    printf 'Docker installation source [1]: ' >/dev/tty
    IFS= read -r source_id </dev/tty
    case "$source_id" in ''|1) source_id=1 ;; 2) ;; *) fail 'Unknown installation source.' ;; esac
    install_docker </dev/null
    compose_available || fail 'Docker or its Compose plugin is unavailable after installation.'
    needs_start=yes
elif ! select_engine; then
    needs_start=yes
fi
if [ "$needs_start" = yes ]; then
    start_docker
    wait_engine
fi
