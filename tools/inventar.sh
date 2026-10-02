#!/usr/bin/env bash
# Inventar einer DDEV-Instanz nach docs/inventar/<contao-minor>/ schreiben (sortiert, ohne Zeitstempel, diffbar).
#   tools/inventar.sh ~/ddev/agent-cli/acli-c53
# Danach mit zwei Ständen: tools/inventar.sh --diff 5.3 5.7
set -euo pipefail

repo="$(cd "$(dirname "$0")/.." && pwd)"
out="$repo/docs/inventar"

if [[ "${1:-}" == "--diff" ]]; then
    a="$out/$2" b="$out/$3"
    {
        echo "# Schlüsselpfade nur in $2 (<) bzw. nur in $3 (>)"
        for f in $(cd "$a" && find . -name '*.json' | sort); do
            [[ -f "$b/$f" ]] || { echo "nur $2: $f"; continue; }
            diff <(jq -r 'paths(scalars)|map(tostring)|join(".")' "$a/$f" | sed 's/\.[0-9][0-9]*\././g; s/\.[0-9][0-9]*$//' | sort -u) \
                 <(jq -r 'paths(scalars)|map(tostring)|join(".")' "$b/$f" | sed 's/\.[0-9][0-9]*\././g; s/\.[0-9][0-9]*$//' | sort -u) \
                | grep -E '^[<>]' | sed "s|^|$f |" || true
        done
        for f in $(cd "$b" && find . -name '*.json' | sort); do [[ -f "$a/$f" ]] || echo "nur $3: $f"; done
        # Listen (Befehle, Cronjobs) vergleichen ihre Namen, nicht ihre Positionen.
        for f in console.json cron.json; do
            diff <(jq -r '.[] | .name // .cronjob // .service // tostring' "$a/$f" | sort -u) \
                 <(jq -r '.[] | .name // .cronjob // .service // tostring' "$b/$f" | sort -u) \
                | grep -E '^[<>]' | sed "s|^|./$f name |" || true
        done
    } > "$out/diff-$2-$3.txt"
    wc -l "$out/diff-$2-$3.txt"
    exit 0
fi

instance="${1:?DDEV-Instanzordner angeben}"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

cd "$instance"
console() { ddev exec contao-console "$@" --no-ansi; }

console contao:agent:inventory > "$tmp/inventory.json"
jq -e '.status == "ok"' "$tmp/inventory.json" > /dev/null

version="$(jq -r '.meta.contao' "$tmp/inventory.json" | cut -d. -f1,2)"
target="$out/$version"
rm -rf "$target" && mkdir -p "$target/dca"

for section in meta globals pages fragments hooks callbacks; do
    jq -S ".$section" "$tmp/inventory.json" > "$target/$section.json"
done

for table in $(jq -r '.dca | keys[]' "$tmp/inventory.json"); do
    jq -S --arg t "$table" '.dca[$t]' "$tmp/inventory.json" > "$target/dca/$table.json"
done

# Eine Zeile je Tabelle: Treiber, Eltern-/Kindtabellen, Modus, Versionierung, Feld- und Callback-Anzahl.
jq -S '.dca | to_entries | map({key, value: {
    driver: (.value.config.dataContainer // null), ptable: (.value.config.ptable // null), ctable: (.value.config.ctable // null),
    dynamicPtable: (.value.config.dynamicPtable // false), mode: (.value.list.sorting.mode // null),
    versioning: (.value.config.enableVersioning // false), fields: ((.value.fields // {}) | length),
    loadError: (.value.loadError // null)}}) | from_entries' "$tmp/inventory.json" > "$target/tables.json"

# Symfony-Introspektion (nur Strukturen, keine Parameter oder Konfiguration mit möglichen Zugangsdaten)
console list --format=json | jq -S '[.commands[] | {name, description, hidden}] | sort_by(.name)' > "$target/console.json"
console contao:cron:list --format=json | jq -S '.' > "$target/cron.json"
console debug:router --format=json | jq -S 'with_entries(.value |= {path, method: .method, defaults: (.defaults | {_controller, _scope})})' > "$target/routes.json"

# Callback-Risiken (Heuristik): Quelltext jedes Callbacks nach Nebenwirkungen und Request-Abhängigkeiten durchsuchen.
# Treffer sind Hinweise, keine Befunde; Fehltreffer werden beim Testen aussortiert.
{
    printf 'tabelle\tstelle\tcallable\tquelle\tklassen\n'
    jq -r 'to_entries[] | .key as $t | .value | to_entries[] | .key as $p | .value[] | [$t, $p, (.callable | tostring), (.src // "")] | @tsv' "$target/callbacks.json" |
    while IFS=$'\t' read -r table path callable src; do
        file="${src%:*}" range="${src##*:}" classes=""
        if [[ -n "$src" && -f "$instance/$file" ]]; then
            code="$(sed -n "${range%-*},${range#*-}p" "$instance/$file")"
            grep -qE 'Input::files|\$_FILES|FileUpload' <<< "$code" && classes+="upload,"
            grep -qE 'Email|mailer|Notification|->send\(' <<< "$code" && classes+="mail,"
            grep -qE 'redirect\(|reload\(|ResponseException' <<< "$code" && classes+="response,"
            grep -qE 'getSession|Session' <<< "$code" && classes+="session,"
            grep -qE 'BackendUser::getInstance|FrontendUser|getUser\(' <<< "$code" && classes+="user,"
            grep -qE 'Files::|Folder|unlink|file_put_contents|filesystem' <<< "$code" && classes+="files,"
            grep -qE 'Input::get|getCurrentRequest|getMainRequest' <<< "$code" && classes+="request,"
        fi
        printf '%s\t%s\t%s\t%s\t%s\n' "$table" "$path" "$callable" "$src" "${classes%,}"
    done
} > "$target/callback-risiken.tsv"

echo "$target: $(ls "$target/dca" | wc -l | tr -d ' ') Tabellen, $(($(wc -l < "$target/callback-risiken.tsv") - 1)) Callbacks"
