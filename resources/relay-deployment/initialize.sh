sh <<'IDESK_TOKEN'
__PRELUDE__
require_root
$SUDO sh <<'IDESK_TOKEN_INSTALL'
set +x
set -eu
umask 077
unset CDPATH
export LC_ALL=C
fail() {
    printf '%s\n' "$1" >&2
    exit 1
}
dir=/opt/idesk/relay-__UID__
[ ! -L /opt ] && [ ! -L /opt/idesk ] && [ ! -L "$dir" ] && [ ! -L "$dir/data" ] || fail 'Refusing a symbolic link in the relay directory.'
mkdir -p "$dir/data"
chmod 700 "$dir" "$dir/data"
cd "$dir"
reuse=no
__CONFIRM__
__INITIALIZE__
printf 'Token ready in %s/node_token\n' "$dir"
IDESK_TOKEN_INSTALL
IDESK_TOKEN
