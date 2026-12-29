tmp=
saved_tty=
cleanup() {
    if [ -n "$saved_tty" ]; then stty "$saved_tty" </dev/tty || :; fi
    if [ -n "$tmp" ]; then rm -f "$tmp"; fi
}
trap cleanup 0
trap 'exit 1' HUP INT TERM

[ ! -L ./node_token ] && { [ ! -e ./node_token ] || [ -f ./node_token ]; } || fail 'Expected a regular node_token file.'
if [ "$reuse" = yes ] && [ -s ./node_token ]; then
    [ -r ./node_token ] || fail 'Cannot read node_token.'
    chmod u-s,g-s,a-t,u-x,go-rwx ./node_token
    printf '%s\n' 'Keeping existing node_token.'
else
    tmp=$(mktemp ./node_token.XXXXXX)
__WRITE__
    chmod 600 "$tmp"
    [ ! -L ./node_token ] && [ ! -d ./node_token ] && mv -f "$tmp" ./node_token || fail 'Cannot install node_token.'
    tmp=
fi
