#!/usr/bin/env bash
# Abdeckungsmatrix (M6, M8, B2, N2, R2, MD2, E1, L1a, L1b) je Version einzeln auf den DDEV-Testinstanzen; Ergebnis docs/abdeckung.tsv.
# Aufruf: tests/live/run.sh              beide Versionen nacheinander, dann zusammenführen
#         tests/live/run.sh 5.3          nur diese Version (Zwischenstand in $ACLI_WORK, Standard /tmp/acli-matrix-work)
#         tests/live/run.sh merge        vorhandene Zwischenstände zu docs/abdeckung.tsv zusammenführen
# Lang (je Version 45 bis 90 Minuten, seit L1b ca. 45 bis 50): nie zwei Läufe gleichzeitig, nie parallel zu Schreibtests auf derselben Instanz.
# ACLI_SEGMENTS="tl_content,tl_module tl_page,tl_form"  Segmente (Leerzeichen getrennt, je Segment eine ACLI_ONLY-Liste, disjunkt);
#         jedes Segment ist ein eigener Prozess mit eigener Ausgabe; merge.php führt sie nach Zeilenschlüssel zusammen und meldet
#         Überlappungen. Ohne Angabe: ein Lauf mit allem.
#
# Ausgangszustand je Version: Member-Directory-Dateien über md-reset.sh, danach DB auf den Snapshot acli-c5x-prod (Prod-Stand mit
# Booking-, RSCE-, Member-Directory-, eigenen Bundles, opengraph3, Leads), Cache leer, files/acli-test nur .public und g.
# (md-reset.sh spielt zuerst den älteren DB-Snapshot -md ein; der Prod-Snapshot danach überschreibt ihn.)
#
# Harter Abbruch (kill -9, Stromausfall, Terminal zu): coverage.php räumt per register_shutdown_function selbst auf, außer bei
# SIGKILL. Rückweg: je Instanz `ddev snapshot restore acli-c5x-prod`, danach `ls -A files/acli-test` (nur .public und g; Reste
# nach /tmp verschieben, nicht löschen), `tests/live/md-reset.sh <instanz>` und noch einmal den Snapshot acli-c5x-prod.
# Der nächste Lauf macht das selbst: Snapshot, Dateirest-Prüfung, und coverage.php räumt Reste mit Marker (Vorlauf-Sweep).
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$root"
work="${ACLI_WORK:-/tmp/acli-matrix-work}"
mkdir -p "$work"
read -r -a segments <<< "${ACLI_SEGMENTS:-}"
[ "${#segments[@]}" -gt 0 ] || segments=("")
args=("$@")
[ "${#args[@]}" -gt 0 ] || args=(5.3 5.7 merge)

label() { local l="${1:-alle}"; l="${l//,/+}"; echo "${l//[^A-Za-z0-9_+:.-]/_}"; }

# files/acli-test: nur .public und g. $2 = vorher (Reste nach /tmp verschieben, melden) oder nachher (Reste = Fehler).
files_check() {
    local dir="$1/files/acli-test" extra
    [ -d "$dir/g" ] && [ -e "$dir/.public" ] || { echo "files/acli-test ohne .public/g in $1" >&2; return 1; }
    extra="$(ls -A "$dir" | grep -vx -e .public -e g || true)"
    [ -z "$extra" ] && return 0
    echo "Dateireste in $dir: $(echo "$extra" | tr '\n' ' ')" >&2
    if [ "$2" = vorher ]; then
        local trash; trash="$(mktemp -d /tmp/acli-matrix-papierkorb-XXXXXX)"
        while read -r f; do mv "$dir/$f" "$trash/"; done <<< "$extra"
        echo "nach $trash verschoben" >&2
        return 0
    fi
    return 1
}

run_version() {
    local v="$1" n="${1/./}" inst="$HOME/ddev/agent-cli/acli-c${1/./}" failed=0 seg l t0
    [ -d "$inst/.ddev" ] || { echo "Instanz $inst fehlt" >&2; return 1; }
    echo "== $v: Ausgangszustand"
    tests/live/md-reset.sh "$inst"
    ( cd "$inst" && source "$root/tests/live/ddev-name.sh" \
        && ddev snapshot restore "acli-c$n-prod" >/dev/null && ddev exec contao-console cache:clear >/dev/null 2>&1 )
    files_check "$inst" vorher
    rm -f "$work/$v-"*.tsv "$work/$v-"*.err
    for seg in "${segments[@]}"; do
        l="$(label "$seg")"
        t0=$(date +%s)
        ACLI_ONLY="$seg" php tests/live/coverage.php "$inst" "$v" > "$work/$v-$l.tsv" 2> "$work/$v-$l.err" \
            || { echo "coverage.php $v Segment $l: Exit $?" >&2; failed=1; }
        echo "$v Segment $l: $(( ($(date +%s) - t0) / 60 )) min, $(wc -l < "$work/$v-$l.tsv") Zeilen"
    done
    files_check "$inst" nachher || failed=1
    return $failed
}

merge() {
    local files=() v seg
    for v in 5.3 5.7; do
        for seg in "${segments[@]}"; do files+=("$work/$v-$(label "$seg").tsv"); done
    done
    php tests/live/merge.php docs/abdeckung.tsv.tmp "${files[@]}"
    mv docs/abdeckung.tsv.tmp docs/abdeckung.tsv
    cut -f4,6 docs/abdeckung.tsv | tail -n +2 | sort | uniq -c
}

total=$(date +%s)
for a in "${args[@]}"; do
    case "$a" in
        5.3|5.7) run_version "$a" ;;
        merge) merge ;;
        *) echo "Aufruf: tests/live/run.sh [5.3] [5.7] [merge]" >&2; exit 2 ;;
    esac
done
echo "Gesamtzeit: $(( ($(date +%s) - total) / 60 )) min"
