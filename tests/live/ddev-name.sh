# Nach dem Aufruf von `cd "$inst"` sourcen: ddev läuft dann als /tmp/acli-bin/ddev-<instanz> (Prozessliste zuordenbar).
_acli_ddev_real="$(command -v ddev)"
_acli_ddev_link="/tmp/acli-bin/ddev-$(basename "$PWD")"
mkdir -p /tmp/acli-bin
[ "$(readlink "$_acli_ddev_link" 2>/dev/null)" = "$_acli_ddev_real" ] || ln -sfn "$_acli_ddev_real" "$_acli_ddev_link"
ddev() { "$_acli_ddev_link" "$@"; }
