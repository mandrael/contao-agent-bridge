#!/usr/bin/env bash
# E1: Testdaten für die eigenen Bundles (contao-autolink 0.5.3, contao-event-tags 0.2.0, contao-maplibre 0.2.0) in einer
# DDEV-Testinstanz (Contao 5.3 oder 5.7). Aufruf: tests/live/eigene-testdaten.sh ~/ddev/agent-cli/acli-c57
# Voraussetzung: Bundles installiert, contao:migrate gelaufen, Nominatim-Attrappe aktiv (HTTPS-Host in .ddev/apache,
# docs/recherche/eigene-bundles-messung-2026-10-04.md), keine Testdaten vorhanden (sonst Abbruch).
# Alles über die Bridge (Operator claude). Standorte mit Koordinaten von Hand: kein Geocoding, kein Netz (geprüft).
# Drei Seiten unter der Wurzel 1 (Cache 86400): A Karte nach ID [L1] + Text, B Karte nach Kategorie acli-kat-a + Text,
# C Karte nach Kategorie acli-kat-b + Veranstaltungsliste mit Tag-Filter [T1]. Ergebnis: tests/live/eigene-fixture-<5.x>.json.
set -euo pipefail

inst="${1:?Instanzpfad angeben, z. B. ~/ddev/agent-cli/acli-c57}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$inst"
source "$here/ddev-name.sh"
version="$(ddev composer show contao/core-bundle 2>/dev/null | awk '/^versions/ {gsub(/[^0-9.]/, "", $4); split($4, v, "."); print v[1] "." v[2]}')"
op=--operator=claude

sql() { ddev mysql -N -B -e "$1"; }
br() {
    local out
    out="$(ddev exec contao-console "$@" "$op")" || { echo "FEHLER bei $*: $out" >&2; exit 1; }
    jq -e '.status == "ok" and ((.http_requests // {}) == {})' <<<"$out" >/dev/null || { echo "FEHLER (oder Netzanfrage) bei $*: $out" >&2; exit 1; }
    echo "$out"
}
create() { br agent:record:create "$@" | jq -r '.id'; }

[ "$(sql "SELECT COUNT(*) FROM tl_page WHERE alias LIKE 'eigene-test-%'")" = 0 ] || { echo "Testdaten schon vorhanden, Abbruch" >&2; exit 1; }
calendar="$(sql "SELECT id FROM tl_calendar WHERE title = 'Contao Example Events'")"
theme="$(sql "SELECT id FROM tl_theme ORDER BY id LIMIT 1")"

# --- Event-Tags und ein Termin mit Tag T1
t1="$(jq -nc '{title:"Acli Tag Eins"}' | create tl_event_tags)"
t2="$(jq -nc '{title:"Acli Tag Zwei"}' | create tl_event_tags)"
event="$(jq -nc --arg t "$t1" '{title:"Acli Termin mit Tag",alias:"acli-termin-mit-tag",startDate:1924988400,published:true,event_tags:[$t]}' | create tl_calendar_events --into="$calendar")"

# --- Standorte (Koordinaten von Hand, Fingerabdruck leer: kein Geocoding)
l1="$(jq -nc '{title:"Acli Standort Eins",category:"acli-kat-a",street:"Testgasse 1",postal:"5020",city:"Salzburg",country:"AT",latitude:"47.8",longitude:"13.04",icon:"college",published:true}' | create tl_maplibre_location)"
l2="$(jq -nc '{title:"Acli Standort Zwei",category:"acli-kat-b",street:"Probeweg 2",postal:"4020",city:"Linz",country:"AT",latitude:"48.3",longitude:"14.29",icon:"library",published:true}' | create tl_maplibre_location)"

# --- Autolink: drei Typen, K2 nur auf Seite A (pages), mit cssID
# Seiten zuerst (K2/K3 verweisen darauf)
pa="$(jq -nc '{title:"Eigene Test A",alias:"eigene-test-a",type:"regular",published:true}' | create tl_page --into=1)"
pb="$(jq -nc '{title:"Eigene Test B",alias:"eigene-test-b",type:"regular",published:true}' | create tl_page --into=1)"
pc="$(jq -nc '{title:"Eigene Test C",alias:"eigene-test-c",type:"regular",published:true}' | create tl_page --into=1)"
# tl_autolink ist ein Baum (mode 5) ohne rootPaste: weder Backend noch Bridge legen auf der Wurzel an (Exit 3). K1 deshalb
# per SQL wie Altbestand (Altbestand aus Contao 4.13), danach über die Bridge gespeichert; K2/K3 als Kinder von K1.
sql "INSERT INTO tl_autolink (pid, sorting, tstamp, tag, type, published) VALUES (0, 128, UNIX_TIMESTAMP(), 'Acliwort-alt', 'none', '1')"
k1="$(sql "SELECT id FROM tl_autolink WHERE tag = 'Acliwort-alt'")"
jq -nc '{tag:"Acliwort",type:"none",published:true}' | br agent:record:update tl_autolink "$k1" >/dev/null
k2="$(jq -nc --arg p "$pa" '{tag:"Acliextern",type:"external",url:"https://example.org/acli",limitPages:true,pages:[$p],cssID:["acli-id","acli-klasse"],published:true}' | create tl_autolink --into="$k1")"
k3="$(jq -nc --arg p "$pb" '{tag:"Acliintern",type:"internal",page:$p,published:true}' | create tl_autolink --into="$k1")"
# Matrix: je Typ ein Beispiel mit pid > 0 (Kopien gehen nur unter einen Elternbegriff)
k4="$(jq -nc '{tag:"Aclikind",type:"none",published:true}' | create tl_autolink --into="$k1")"

# --- Artikel und Inhalte
# Contao legt zu jeder neuen Seite einen Artikel an (Auto-Artikel); den verwenden.
article() { local a; a="$(sql "SELECT MIN(id) FROM tl_article WHERE pid = $1")"; [ "$a" != "NULL" ] || { echo "Kein Auto-Artikel auf Seite $1" >&2; exit 1; }; echo "$a"; }
aa="$(article "$pa")"; ab="$(article "$pb")"; ac="$(article "$pc")"
jq -nc '{type:"text",text:"<p>Seite A: Acliwort, Acliextern, Acliintern.</p>"}' | create tl_content --into="$aa" >/dev/null
jq -nc '{type:"text",text:"<p>Seite B: Acliwort, Acliextern, Acliintern.</p>"}' | create tl_content --into="$ab" >/dev/null
ma="$(jq -nc --arg l "$l1" '{type:"maplibre_map",headline:{value:"Karte A",unit:"h2"},maplibre_locations:[$l],maplibre_default_icon:"marker",maplibre_category_colors:[{key:"acli-kat-a",value:"ff0000"},{key:"acli-kat-b",value:"0000ff"}]}' | create tl_content --into="$aa")"
mb="$(jq -nc '{type:"maplibre_map",headline:{value:"Karte B",unit:"h2"},maplibre_categories:["acli-kat-a"]}' | create tl_content --into="$ab")"
mc="$(jq -nc '{type:"maplibre_map",headline:{value:"Karte C",unit:"h2"},maplibre_categories:["acli-kat-b"]}' | create tl_content --into="$ac")"
module="$(jq -nc --arg c "$calendar" --arg t "$t1" '{name:"Acli Termine mit Tag",type:"eventlist",cal_calendar:[$c],cal_format:"cal_all",cal_order:"ascending",filter_event_tags:[$t],filter_event_tags_logic:"OR"}' | create tl_module --into="$theme")"
jq -nc --arg m "$module" '{type:"module",module:$m}' | create tl_content --into="$ac" >/dev/null

jq -n --arg t1 "$t1" --arg t2 "$t2" --arg ev "$event" --arg l1 "$l1" --arg l2 "$l2" --arg pa "$pa" --arg pb "$pb" --arg pc "$pc" \
    --arg k1 "$k1" --arg k2 "$k2" --arg k3 "$k3" --arg k4 "$k4" --arg ma "$ma" --arg mb "$mb" --arg mc "$mc" --arg mod "$module" \
    '{tags:[($t1|tonumber),($t2|tonumber)], event:($ev|tonumber), locations:[($l1|tonumber),($l2|tonumber)], pages:{a:($pa|tonumber),b:($pb|tonumber),c:($pc|tonumber)},
      autolink:[($k1|tonumber),($k2|tonumber),($k3|tonumber),($k4|tonumber)], maps:{a:($ma|tonumber),b:($mb|tonumber),c:($mc|tonumber)}, eventlist:($mod|tonumber)}' \
    > "$here/eigene-fixture-$version.json"
cat "$here/eigene-fixture-$version.json"
