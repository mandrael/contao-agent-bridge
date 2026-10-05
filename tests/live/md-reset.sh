#!/usr/bin/env bash
# Setzt eine Instanz auf die MD-Testdaten zurück: DB-Snapshot acli-<instanz>-md und Dateien aus <instanz>/.acli-md-files.tar
# (Snapshots sichern nur die DB). Der alte Ordner files/member-directory wandert nach /tmp (kein rekursives Löschen).
# Prüft danach die Prüfsummen aus tests/live/md-fixture-<5.x>.json.
# Aufruf: tests/live/md-reset.sh ~/ddev/agent-cli/acli-c57
set -euo pipefail

inst="${1:?Instanzpfad angeben}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$inst"
source "$here/ddev-name.sh"
name="$(basename "$inst")"
version="$(ddev composer show contao/core-bundle 2>/dev/null | awk '/^versions/ {gsub(/[^0-9.]/, "", $4); split($4, v, "."); print v[1] "." v[2]}')"
fixture="$here/md-fixture-$version.json"

ddev snapshot restore "$name-md" >/dev/null
if [ -e files/member-directory ]; then
    trash="$(mktemp -d /tmp/acli-md-papierkorb-XXXXXX)"
    mv files/member-directory "$trash/"
fi
tar -xf .acli-md-files.tar
erika="$(jq -r .erika "$fixture")"
for f in $(jq -r '.sha256 | keys[]' "$fixture"); do
    [ "$(shasum -a 256 "files/member-directory/$erika/$f" | cut -d' ' -f1)" = "$(jq -r --arg f "$f" '.sha256[$f]' "$fixture")" ] || { echo "Prüfsumme $f falsch" >&2; exit 1; }
done
ddev exec contao-console cache:clear >/dev/null 2>&1
echo "zurückgesetzt: $name"
