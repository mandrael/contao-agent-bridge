#!/usr/bin/env bash
# Abdeckungsmatrix (M6, M8, B2, N2, R2, MD2, E1) auf beiden DDEV-Testinstanzen nacheinander (etwa 40 Minuten); Ergebnis docs/abdeckung.tsv.
# Ausgangszustand: Instanzen auf den Snapshots acli-c53-eigene, acli-c57-eigene (Booking-, RSCE-, Member-Directory-Testdaten,
# eigene Bundles autolink/event-tags/maplibre mit tests/live/eigene-testdaten.sh, Nominatim-Attrappe auch per HTTPS);
# Dateien von Member Directory über tests/live/md-reset.sh. Danach wieder dorthin zurück (ddev snapshot restore).
set -euo pipefail
cd "$(dirname "$0")/../.."

out=docs/abdeckung.tsv
printf 'tabelle\ttyp\toperation\tversion\trolle\tstatus\tnachweis\n' > "$out.tmp"

for version in 5.3 5.7; do
    php tests/live/coverage.php "$HOME/ddev/agent-cli/acli-c${version/./}" "$version" >> "$out.tmp"
done

mv "$out.tmp" "$out"
cut -f4,6 "$out" | tail -n +2 | sort | uniq -c
