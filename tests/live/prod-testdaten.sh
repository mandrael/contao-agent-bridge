#!/usr/bin/env bash
# P1: Testdaten für die Lücken gegenüber der Referenzinstallation (numero2/contao-opengraph3, terminal42/contao-leads) in einer DDEV-Testinstanz.
# Aufruf: tests/live/prod-testdaten.sh ~/ddev/agent-cli/acli-c53c
# Voraussetzung: beide Pakete installiert, contao:migrate gelaufen, Demo-Daten (Wurzelseite 1, Nachrichtenarchiv, Kalender
# „Contao Example Events“, FAQ-Kategorie), Instanz ohne diese Testdaten (sonst Abbruch).
# Datensätze legt die Bridge an (Operator claude); og_type und og_properties speichert das echte Backend (be-als.py, Admin
# aus .acli-rsce-user), die Einsendung das echte Frontend-Formular (curl, multipart mit Upload). Nur Adressen @example.test.
# Schreibt tests/live/prod-fixture-<5.x>.json.
set -euo pipefail

inst="${1:?Instanzpfad angeben, z. B. ~/ddev/agent-cli/acli-c53c}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$inst"
source "$here/ddev-name.sh"
version="$(ddev composer show contao/core-bundle 2>/dev/null | awk '/^versions/ {gsub(/[^0-9.]/, "", $4); split($4, v, "."); print v[1] "." v[2]}')"
base="$(ddev describe -j | jq -r '.raw.primary_url')"
op=--operator=claude

sql() { ddev mysql -N -B -e "$1"; }
br() {
    local out
    out="$(ddev exec contao-console "$@" "$op")" || { echo "FEHLER bei $*: $out" >&2; exit 1; }
    jq -e '.status == "ok"' <<<"$out" >/dev/null || { echo "FEHLER bei $*: $out" >&2; exit 1; }
    echo "$out"
}
create() { br agent:record:create "$@" | jq -r '.id'; }
# be <pfad> <werte-json>: Backend-Formular laden, Werte überschreiben, speichern (Exit != 0 bei Fehler)
be() {
    local out
    out="$(jq -nc --arg p "$1" --argjson v "$2" '{path:$p,values:$v}' | python3 "$here/be-als.py" "$inst" - edit)" || { echo "FEHLER Backend $1: $out" >&2; exit 1; }
}

[ "$(sql "SELECT COUNT(*) FROM tl_form WHERE alias = 'leads-test'")" = 0 ] || { echo "Testdaten schon vorhanden (Formular leads-test), Abbruch" >&2; exit 1; }
author="$(sql "SELECT id FROM tl_user WHERE username = 'agent'")"
archive="$(sql "SELECT id FROM tl_news_archive ORDER BY id LIMIT 1")"
calendar="$(sql "SELECT id FROM tl_calendar WHERE title = 'Contao Example Events'")"
faqcat="$(sql "SELECT id FROM tl_faq_category ORDER BY id LIMIT 1")"
v5=false; [ "$version" = 5.7 ] && v5=true

# --- opengraph3: Seiten (regular, root, rootfallback), Nachricht, Termin, FAQ
page_regular="$(echo '{"title":"OG Test","type":"regular","alias":"og-test","hide":true,"published":true}' | create tl_page --into=1)"
# Eigene Domains, damit die Demo-Wurzel 1 (leere Domain, en) das Routing behält; unveröffentlicht.
page_root="$(echo '{"title":"OG Root","type":"root","dns":"og-root.test","language":"de","fallback":false,"published":false}' | create tl_page)"
page_fallback="$(echo '{"title":"OG Fallback","type":"root","dns":"og-fallback.test","language":"de","fallback":true,"published":false}' | create tl_page)"
news="$(jq -nc --arg a "$author" '{headline:"OG Test Nachricht",alias:"og-test-nachricht",author:($a|tonumber),date:"2026-10-05",time:"10:00",published:false}' | create tl_news --into="$archive")"
event="$(jq -nc --arg a "$author" '{title:"OG Test Termin",alias:"og-test-termin",author:($a|tonumber),startDate:"2027-04-01",published:false}' | create tl_calendar_events --into="$calendar")"
faq="$(jq -nc --arg a "$author" '{question:"OG Test Frage?",alias:"og-test-frage",author:($a|tonumber),answer:"<p>Antwort</p>",published:false}' | create tl_faq --into="$faqcat")"

# og_properties-Zeilen als Backend-POST: v4 og_properties[i][0|1]; v5 zusätzlich og_properties[_rows][] je Zeile.
rows() { # rows <json-liste [[property, value], …]>
    jq -c --argjson v5 "$v5" '. as $r | (reduce range(0; $r|length) as $i ({}; . + {("og_properties[\($i)][0]"): $r[$i][0], ("og_properties[\($i)][1]"): $r[$i][1]}))
        + (if $v5 then {"og_properties[_rows][]": [range(0; $r|length) | "1"]} else {} end)' <<<"$1"
}
og() { # og <backend-query> <id> <og_type> <zeilen>
    be "/contao?$1&act=edit&id=$2" "$(jq -nc --arg t "$3" '{og_type:$t,og_title:"OG & Titel"}')"
    be "/contao?$1&act=edit&id=$2" "$(rows "$4")"
}
special='Ä&Ö <b>fett</b> "Zitat" '"'"'apo'"'"' #1 (x) = \\ 100%'
og do=page "$page_regular" website "$(jq -nc --arg s "$special" '[["og_locale","de_AT"],["og_site_name",$s],["og_description","Zeile eins &amp; mehr"]]')"
og do=page "$page_root" profile '[["og_profile_first_name","Zoë"],["og_profile_gender","female"],["og_description","Root Ä&Ö"]]'
og do=page "$page_fallback" article '[["og_article_author","Autorin Eins"],["og_article_author","Autor <Zwei>"],["og_article_section","Sektion"]]'
og "do=news&table=tl_news" "$news" article "$(jq -nc --arg s "$special" '[["og_description",$s],["og_article_author","A & B"],["og_article_author","A & B"]]')"
# Termine erlauben nur website, Nachrichten nur article (allowedOpenGraphTypes); Datum (book) an der FAQ.
og "do=calendar&table=tl_calendar_events" "$event" website '[["og_description","Termin & <mehr>"],["og_site_name","Test"],["og_site_name","Test"]]'
og "do=faq&table=tl_faq" "$faq" book '[["og_book_release_date","2026-10-05 14:30"],["og_book_tag","Tag & eins"],["og_book_tag","Tag \"zwei\""],["og_book_isbn","978-3-16-148410-0"]]'

# --- Leads: Upload-Ordner, Formular mit Leads-Speicherung, Seite mit Formular, eine Einsendung über das Frontend
br agent:file:mkdir files/leads-test >/dev/null
folder="$(sql "SELECT LOWER(INSERT(INSERT(INSERT(INSERT(HEX(uuid),9,0,'-'),14,0,'-'),19,0,'-'),24,0,'-')) FROM tl_files WHERE path = 'files/leads-test'")"
form="$(echo '{"title":"Leads Test","alias":"leads-test","leadEnabled":true,"leadMenuLabel":"Leads Test","leadLabel":"##name##"}' | create tl_form)"
field() { echo "$1" | create tl_form_field --into="$form"; }
f_name="$(field '{"type":"text","name":"name","label":"Name","mandatory":true,"leadStore":"1"}')"
f_email="$(field '{"type":"text","name":"email","label":"E-Mail","rgxp":"email","leadStore":"1"}')"
f_password="$(field '{"type":"password","name":"passwort","label":"Passwort","leadStore":"1"}')"
f_token="$(field '{"type":"text","name":"apiToken","label":"API-Schlüssel","leadStore":"1"}')"
f_channel="$(field '{"type":"checkbox","name":"kanal","label":"Kanal","options":[{"value":"mail","label":"E-Mail"},{"value":"tel","label":"Telefon"}],"leadStore":"1"}')"
f_message="$(field '{"type":"textarea","name":"nachricht","label":"Nachricht","leadStore":"1"}')"
f_upload="$(jq -nc --arg f "$folder" '{type:"upload",name:"datei",label:"Datei",extensions:"txt",storeFile:true,uploadFolder:$f,leadStore:"1"}' | create tl_form_field --into="$form")"
field '{"type":"submit","slabel":"Senden"}' >/dev/null

page_form="$(echo '{"title":"Leads Test","type":"regular","alias":"leads-test","hide":true,"published":true}' | create tl_page --into=1)"
article="$(jq -nc --arg a "$author" '{title:"Leads Test",author:($a|tonumber),inColumn:"main",published:true}' | create tl_article --into="$page_form")"
jq -nc --arg f "$form" '{type:"form",form:($f|tonumber)}' | create tl_content --into="$article" --ptable=tl_article >/dev/null

upload="$(mktemp -d)/leads-upload.txt"; printf 'Leads Upload Test\n' >"$upload"
jar="$(mktemp)"
html="$(curl -sk -c "$jar" -b "$jar" "$base/leads-test.html")"
token="$(grep -o 'name="REQUEST_TOKEN" value="[^"]*"' <<<"$html" | head -1 | sed 's/.*value="//;s/"$//')"
submit="$(grep -o 'name="FORM_SUBMIT" value="[^"]*"' <<<"$html" | head -1 | sed 's/.*value="//;s/"$//')"
[ -n "$token" ] && [ -n "$submit" ] || { echo "FEHLER: Formular auf leads-test nicht gefunden" >&2; exit 1; }
leads0="$(sql "SELECT COUNT(*) FROM tl_lead")"
code="$(curl -sk -o /dev/null -w '%{http_code}' -c "$jar" -b "$jar" "$base/leads-test.html" \
    -F "FORM_SUBMIT=$submit" -F "REQUEST_TOKEN=$token" -F "name=Erika Test" -F "email=erika@example.test" \
    -F "passwort=Geheim-Passwort-4711" -F "passwort_confirm=Geheim-Passwort-4711" -F "apiToken=acli-test-wert" \
    -F "kanal[]=mail" -F "kanal[]=tel" -F "nachricht=Freitext & <Klammern> mit pw=klartext" -F "datei=@$upload;type=text/plain")"
rm -f "$jar" "$upload"
[ "$code" = 303 ] || [ "$code" = 302 ] || [ "$code" = 200 ] || { echo "FEHLER: POST leads-test liefert $code" >&2; exit 1; }
lead="$(sql "SELECT MAX(id) FROM tl_lead WHERE form_id = $form")"
[ "$(sql "SELECT COUNT(*) FROM tl_lead")" -gt "$leads0" ] || { echo "FEHLER: keine Einsendung gespeichert" >&2; exit 1; }
upload_uuid="$(sql "SELECT value FROM tl_lead_data WHERE pid = $lead AND name = 'datei'")"
upload_path="$(sql "SELECT label FROM tl_lead_data WHERE pid = $lead AND name = 'datei'")"

jq -n --arg v "$version" --argjson pr "$page_regular" --argjson pt "$page_root" --argjson pf "$page_fallback" --argjson n "$news" \
    --argjson e "$event" --argjson q "$faq" --argjson f "$form" --argjson pg "$page_form" --argjson l "$lead" \
    --argjson fn "$f_name" --argjson fe "$f_email" --argjson fp "$f_password" --argjson ft "$f_token" --argjson fc "$f_channel" \
    --argjson fm "$f_message" --argjson fu "$f_upload" --arg uu "$upload_uuid" --arg up "$upload_path" \
    '{contao:$v,page:{regular:$pr,root:$pt,rootfallback:$pf},news:$n,event:$e,faq:$q,
      form:$f,form_page:$pg,lead:$l,field:{name:$fn,email:$fe,password:$fp,token:$ft,channel:$fc,message:$fm,upload:$fu},
      upload:{uuid:$uu,path:$up}}' > "$here/prod-fixture-$version.json"

echo "Fixture: $here/prod-fixture-$version.json"
sql "SELECT id, main_id, form_id, member_id FROM tl_lead WHERE id = $lead"
sql "SELECT name, LEFT(value, 60), LEFT(label, 60) FROM tl_lead_data WHERE pid = $lead ORDER BY sorting"
