set +x
set -eu
umask 077
unset CDPATH
export LC_ALL=C PATH="$PATH:/usr/local/sbin:/usr/sbin:/sbin"

fail() {
    printf '%s\n' "$1" >&2
    exit 1
}

SUDO=
if [ "$(id -u)" -ne 0 ]; then
    if command -v sudo >/dev/null 2>&1; then
        SUDO=sudo
    elif command -v doas >/dev/null 2>&1; then
        SUDO=doas
    fi
fi
require_root() {
    [ "$(id -u)" -eq 0 ] || [ -n "$SUDO" ] || fail 'Run as root or install sudo or doas for this operation.'
}
