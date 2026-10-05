#!/usr/bin/env bash
# B0: Booking-Testdaten in einer DDEV-Testinstanz (Contao 5.3 oder 5.7) anlegen.
# Aufruf: tests/live/booking-testdaten.sh ~/ddev/agent-cli/acli-c53
# Voraussetzung: inspiredminds/contao-event-registration, terminal42/notification_center, terminal42/contao-node installiert,
# contao:migrate gelaufen, Demo-Daten (Seite 59 "Events"), Instanz ohne Booking-Testdaten (sonst Abbruch).
# Angelegt wird über die Bridge (agent:record:create, Operator claude); Anmeldungen nur über das echte Frontend-Formular
# (curl mit Cookie und Request-Token). Nur Adressen @example.test. Schreibt tests/live/booking-fixture-<5.x>.json.
set -euo pipefail

inst="${1:?Instanzpfad angeben, z. B. ~/ddev/agent-cli/acli-c53}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$inst"
source "$here/ddev-name.sh"
version="$(ddev composer show contao/core-bundle 2>/dev/null | awk '/^versions/ {gsub(/[^0-9.]/, "", $4); split($4, v, "."); print v[1] "." v[2]}')"
base="$(ddev describe -j | jq -r '.raw.primary_url')"
op=--operator=claude

sql() { ddev mysql -N -B -e "$1"; }

# br <befehl…>: JSON über stdin, bricht bei Fehler ab, gibt die Antwort aus
br() {
    local out
    out="$(ddev exec contao-console "$@" "$op")" || { echo "FEHLER bei $*: $out" >&2; exit 1; }
    jq -e '.status == "ok"' <<<"$out" >/dev/null || { echo "FEHLER bei $*: $out" >&2; exit 1; }
    echo "$out"
}
# create <tabelle> <optionen…> mit JSON auf stdin: gibt die neue ID aus
create() { br agent:record:create "$@" | jq -r '.id'; }

mailpit_total() { ddev exec curl -s http://localhost:8025/api/v1/messages | jq -r '.messages_count // .total'; }
queue_total() { sql "SELECT COUNT(*) FROM tl_message_queue"; }

[ "$(sql "SELECT COUNT(*) FROM tl_calendar WHERE title = 'Booking Test'")" = 0 ] || { echo "Testdaten schon vorhanden (Kalender 'Booking Test'), Abbruch" >&2; exit 1; }
author="$(sql "SELECT id FROM tl_user WHERE username = 'agent'")"
mail0="$(mailpit_total)"; queue0="$(queue_total)"

# --- Notification Center: Gateway, vier Benachrichtigungen mit je einer Nachricht und deutscher Fallback-Sprache
gateway="$(echo '{"title":"Mailer Test","type":"mailer"}' | create tl_nc_gateway)"

nc() { # nc <titel> <typ> <empfänger-token> <betreff> <text>
    set -e
    local n m
    n="$(jq -nc --arg t "$1" --arg y "$2" '{title:$t,type:$y}' | create tl_nc_notification)"
    m="$(jq -nc --arg t "$1" --arg g "$gateway" '{title:$t,gateway:$g,published:true}' | create tl_nc_message --into="$n")"
    jq -nc --arg r "$3" --arg s "$4" --arg x "$5" \
        '{language:"de",fallback:true,email_sender_name:"Booking Test",email_sender_address:"booking@example.test",recipients:$r,email_subject:$s,email_mode:"textOnly",email_text:$x}' \
        | create tl_nc_language --into="$m" >/dev/null
    echo "$n"
}
# Formular-Tokens heißen ##form_<feld>##, Anmelde-Tokens der Erweiterung ##reg_<feld>## (getSimpleTokens)
nc_form="$(nc 'Booking Test Formular' core_form '##form_email##' 'Anmeldung eingegangen' 'Danke ##form_firstname##.')"
nc_confirm="$(nc 'Booking Test Bestätigung' event_registration_confirm '##reg_email##' 'Anmeldung bestätigt' 'Bestätigt.')"
nc_cancel="$(nc 'Booking Test Storno' event_registration_cancel '##reg_email##' 'Anmeldung storniert' 'Storniert.')"
nc_advance="$(nc 'Booking Test Nachrücken' event_registration_waiting_list_advancement '##reg_email##' 'Platz frei geworden' 'Du bist nachgerückt.')"

# --- Formular „Anmeldung Test“ (Seite 12 = Demo-Seite „Your data has been saved“ als Weiterleitung)
form="$(jq -nc --arg n "$nc_form" '{title:"Anmeldung Test",alias:"anmeldung-test",jumpTo:12,nc_notification:$n}' | create tl_form)"
field() { echo "$2" | create tl_form_field --into="$form" >/dev/null; }
field 1 '{"type":"text","name":"firstname","label":"Vorname","mandatory":true}'
field 2 '{"type":"text","name":"lastname","label":"Nachname","mandatory":true}'
field 3 '{"type":"text","name":"email","label":"E-Mail","mandatory":true,"rgxp":"email"}'
field 4 '{"type":"submit","slabel":"Anmelden"}'

# --- Kalender mit Seiten: Leseseite (Termin-Leser + Anmeldeformular), Bestätigungs- und Stornoseite
calendar="$(echo '{"title":"Booking Test","jumpTo":70}' | create tl_calendar)"   # jumpTo wird unten auf die Leseseite gesetzt
page() { # page <titel> <alias>
    jq -nc --arg t "$1" --arg a "$2" '{title:$t,type:"regular",alias:$a,hide:true,published:true,includeLayout:true,layout:22}' | create tl_page --into=59
}
module() { # module <json>
    echo "$1" | create tl_module --into=1
}
article() { # article <seite> <titel>
    jq -nc --arg t "$2" --arg a "$author" '{title:$t,author:($a|tonumber),inColumn:"main",published:true}' | create tl_article --into="$1"
}
include() { # include <artikel> <modul>
    jq -nc --arg m "$2" '{type:"module",module:$m}' | create tl_content --into="$1" --ptable=tl_article >/dev/null
}

page_read="$(page 'Booking Test Termin' booking-test)"
page_confirm="$(page 'Booking Test Bestätigung' booking-test-bestaetigung)"
page_cancel="$(page 'Booking Test Storno' booking-test-storno)"

mod_reader="$(module "$(jq -nc --arg c "$calendar" '{name:"Booking Test - Event reader",type:"eventreader",cal_calendar:[$c],cal_template:"event_full"}')")"
mod_form="$(module '{"name":"Booking Test - Anmeldeformular","type":"event_registration_form"}')"
# Bestätigungs- und Stornomodul verlangen einen Node (terminal42/contao-node) als Seiteninhalt
# ponytail: Wurzel-Node per SQL (einzige SQL-Ausnahme): record:create kennt für Baumtabellen ohne Elternsatz keine Position
# (--into verlangt eine ID), und sonst gibt es in der Demo keinen Node. Die Inhalte darunter entstehen über die Bridge.
node() { # node <name> <text>
    set -e
    local n
    n="$(sql "INSERT INTO tl_node (pid, sorting, tstamp, name, type) VALUES (0, 128, UNIX_TIMESTAMP(), '$1', 'content'); SELECT LAST_INSERT_ID();")"
    jq -nc --arg x "$2" '{type:"text",text:$x}' | create tl_content --into="$n" --ptable=tl_node >/dev/null
    echo "$n"
}
node_confirm="$(node 'Booking Test Bestätigt' '<p>Deine Anmeldung ist bestätigt.</p>')"
node_cancel="$(node 'Booking Test Storniert' '<p>Deine Anmeldung ist storniert.</p>')"
mod_confirm="$(module "$(jq -nc --arg n "$nc_confirm" --arg k "$node_confirm" '{name:"Booking Test - Bestätigung",type:"event_registration_confirm",nodes:$k,nc_notification:$n}')")"
mod_cancel="$(module "$(jq -nc --arg n "$nc_cancel" --arg k "$node_cancel" '{name:"Booking Test - Storno",type:"event_registration_cancel",nodes:$k,nc_notification:$n}')")"

a="$(article "$page_read" 'Booking Test Termin')"; include "$a" "$mod_reader"; include "$a" "$mod_form"
a="$(article "$page_confirm" 'Booking Test Bestätigung')"; include "$a" "$mod_confirm"
a="$(article "$page_cancel" 'Booking Test Storno')"; include "$a" "$mod_cancel"

jq -nc --arg r "$page_read" --arg c "$page_confirm" --arg s "$page_cancel" \
    '{jumpTo:($r|tonumber),reg_confirm_page:($c|tonumber),reg_cancel_page:($s|tonumber)}' | br agent:record:update tl_calendar "$calendar" >/dev/null

# --- Termine: A ohne Limit, B mit reg_max=2 und Warteliste (reg_* samt Pflichtfeld reg_form in einer Nutzlast)
event_a="$(jq -nc --arg a "$author" --arg f "$form" '{title:"Booking Test Termin A",alias:"booking-test-a",author:($a|tonumber),startDate:"2027-03-10",published:true,reg_enable:true,reg_form:$f}' | create tl_calendar_events --into="$calendar")"
event_b="$(jq -nc --arg a "$author" --arg f "$form" --arg n "$nc_advance" \
    '{title:"Booking Test Termin B",alias:"booking-test-b",author:($a|tonumber),startDate:"2027-03-17",published:true,reg_enable:true,reg_form:$f,reg_max:"2",reg_enableWaitingList:true,reg_waitingListAdvancementNotification:$n}' \
    | create tl_calendar_events --into="$calendar")"

# --- Anmeldungen über das echte Frontend-Formular (Termin A: 1, Termin B: 3 → 2 belegt, 1 wartend)
register() { # register <termin-alias> <vorname>
    local jar html token submit code
    jar="$(mktemp)"
    html="$(curl -sk -c "$jar" -b "$jar" "$base/booking-test/$1.html")"
    token="$(grep -o 'name="REQUEST_TOKEN" value="[^"]*"' <<<"$html" | head -1 | sed 's/.*value="//;s/"$//')"
    submit="$(grep -o 'name="FORM_SUBMIT" value="[^"]*"' <<<"$html" | head -1 | sed 's/.*value="//;s/"$//')"
    [ -n "$token" ] && [ -n "$submit" ] || { echo "FEHLER: Formular auf $1 nicht gefunden" >&2; rm -f "$jar"; exit 1; }
    code="$(curl -sk -o /dev/null -w '%{http_code}' -c "$jar" -b "$jar" "$base/booking-test/$1.html" \
        --data-urlencode "FORM_SUBMIT=$submit" --data-urlencode "REQUEST_TOKEN=$token" \
        --data-urlencode "firstname=$2" --data-urlencode "lastname=Test" --data-urlencode "email=$(tr 'A-Z' 'a-z' <<<"$2")@example.test")"
    rm -f "$jar"
    [ "$code" = 303 ] || [ "$code" = 302 ] || [ "$code" = 200 ] || { echo "FEHLER: POST $1 liefert $code" >&2; exit 1; }
}
register booking-test-a Anna
register booking-test-b Berta
register booking-test-b Cora
register booking-test-b Dora

# --- Zustellung der eingereihten Mails erzwingen und Zähler (nur Anzahlen, nie Inhalte)
ddev exec contao-console messenger:consume contao_prio_high --limit=20 --time-limit=20 >/dev/null 2>&1 || true
mail1="$(mailpit_total)"; queue1="$(queue_total)"

jq -n --arg v "$version" --argjson g "$gateway" --argjson f "$form" --argjson cal "$calendar" --argjson ea "$event_a" --argjson eb "$event_b" \
    --argjson ncf "$nc_form" --argjson ncc "$nc_confirm" --argjson ncs "$nc_cancel" --argjson nca "$nc_advance" \
    --argjson pr "$page_read" --argjson pc "$page_confirm" --argjson ps "$page_cancel" \
    --argjson nk "$node_confirm" --argjson ns "$node_cancel" --argjson mr "$mod_reader" --argjson mf "$mod_form" --argjson mc "$mod_confirm" --argjson ms "$mod_cancel" \
    '{contao:$v,gateway:$g,form:$f,calendar:$cal,event_a:$ea,event_b:$eb,
      notification:{form:$ncf,confirm:$ncc,cancel:$ncs,advancement:$nca},
      page:{read:$pr,confirm:$pc,cancel:$ps},module:{reader:$mr,form:$mf,confirm:$mc,cancel:$ms},node:{confirm:$nk,cancel:$ns}}' \
    > "$here/booking-fixture-$version.json"

echo "Fixture: $here/booking-fixture-$version.json"
echo "Mailpit: $mail0 -> $mail1; Warteschlange: $queue0 -> $queue1"
sql "SELECT pid, id, amount, confirmed, cancelled, waiting FROM tl_event_registration ORDER BY id"
