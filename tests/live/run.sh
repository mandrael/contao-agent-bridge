#!/usr/bin/env bash
# Abdeckungsmatrix (M6, M8, B2) auf beiden DDEV-Testinstanzen nacheinander (etwa 25 Minuten); Ergebnis docs/abdeckung.tsv.
# Ausgangszustand: Instanzen auf den Booking-Snapshots (acli-c53-booking-daten, acli-c57-booking-daten-v2); danach wieder dorthin zurück.
set -euo pipefail
cd "$(dirname "$0")/../.."

out=docs/abdeckung.tsv
printf 'tabelle\ttyp\toperation\tversion\trolle\tstatus\tnachweis\n' > "$out.tmp"

for version in 5.3 5.7; do
    php tests/live/coverage.php "$HOME/ddev/agent-cli/acli-c${version/./}" "$version" >> "$out.tmp"
done

mv "$out.tmp" "$out"
cut -f4,6 "$out" | tail -n +2 | sort | uniq -c
