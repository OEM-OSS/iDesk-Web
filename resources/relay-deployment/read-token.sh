    unset token
    saved_tty=$(stty -g </dev/tty)
    printf 'Node Token: ' >/dev/tty
    stty -echo </dev/tty
    IFS= read -r token </dev/tty
    stty "$saved_tty" </dev/tty
    saved_tty=
    printf '\n' >/dev/tty
    case "$token" in ''|*[!a-zA-Z0-9_-]*) fail 'Invalid Node Token.' ;; esac
    [ "${#token}" -ge 32 ] && [ "${#token}" -le 256 ] || fail 'Invalid Node Token.'
    printf '%s\n' "$token" > "$tmp"
    unset token
