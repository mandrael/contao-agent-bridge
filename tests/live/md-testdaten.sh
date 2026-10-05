#!/usr/bin/env bash
# MD0: Testdaten für mandrael/contao-member-directory in einer DDEV-Testinstanz (Contao 5.3 oder 5.7) anlegen.
# Aufruf: tests/live/md-testdaten.sh ~/ddev/agent-cli/acli-c57
# Voraussetzung: Bundle installiert, contao:migrate gelaufen, Nominatim-Attrappe aktiv (docs/recherche/member-directory-recherche-2026-10-04.md
# Abschnitt 7), keine MD-Testdaten vorhanden (sonst Abbruch). Nur erfundene Personen und Adressen @example.test.
# Angelegt wird über die Bridge (Operator claude); Zustände, die kein Bridge-Weg setzt oder die gesperrt sind
# (Antrag, Veröffentlichung, Gruppen, gesperrtes Konto), per SQL als Ausgangslage.
# Danach: Dateiarchiv <instanz>/.acli-md-files.tar (Snapshots sichern nur die DB) und tests/live/md-fixture-<5.x>.json.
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
    jq -e '.status == "ok"' <<<"$out" >/dev/null || { echo "FEHLER bei $*: $out" >&2; exit 1; }
    echo "$out"
}
create() { br agent:record:create "$@" | jq -r '.id'; }
# Standorte und Veröffentlichung brauchen ab MD1 --publish; vorher gibt es die Option nicht.
publish=""
help="$(ddev exec contao-console agent:record:create --help 2>/dev/null)"
grep -q -- '--publish' <<<"$help" && publish=--publish

[ "$(sql "SELECT COUNT(*) FROM tl_member WHERE email LIKE '%@example.test' AND lastname IN ('Beispiel','Muster','Antrag')")" = 0 ] || { echo "MD-Testdaten schon vorhanden, Abbruch" >&2; exit 1; }
group="$(sql "SELECT id FROM tl_member_group WHERE name = 'General Members'")"
channel="$(sql "SELECT id FROM tl_newsletter_channel ORDER BY id LIMIT 1")"

# --- Mitglieder (Koordinaten von Hand: kein Geocoding beim Anlegen)
erika="$(echo '{"firstname":"Erika","lastname":"Beispiel","email":"erika.beispiel@example.test","street":"Musterweg 1","postal":"5020","city":"Salzburg","country":"AT","dirJobTitle":"Testprofil","dirBio":"<p>Erfundenes Profil für Tests.</p>","dirLatitude":"47.8","dirLongitude":"13.04"}' | create tl_member)"
max="$(echo '{"firstname":"Max","lastname":"Muster","email":"max.muster@example.test","street":"Probegasse 2","postal":"4020","city":"Linz","country":"AT"}' | create tl_member)"
lena="$(echo '{"firstname":"Lena","lastname":"Antrag","email":"lena.antrag@example.test","city":"Wien","country":"AT"}' | create tl_member)"
# Alias wie im Backend-Formular: leer posten, der save_callback des Bundles erzeugt ihn (vorname-nachname).
for id in "$erika" "$max"; do echo '{"dirAlias":""}' | br agent:record:update tl_member "$id" >/dev/null; done
sql "UPDATE tl_member SET dirPublish='1', \`groups\`='a:1:{i:0;s:1:\"$group\";}' WHERE id IN ($erika, $max)"
sql "UPDATE tl_member SET dirPublish='' WHERE id = $max"
sql "UPDATE tl_member SET dirApplication='pending', disable=1, dateAdded=UNIX_TIMESTAMP() WHERE id = $lena"

# --- Dateien unter files/member-directory/<id>/ (erzeugt, keine echten Fotos), Verweise im Profil
[ -d files/member-directory ] || br agent:file:mkdir files/member-directory >/dev/null
br agent:file:mkdir "files/member-directory/$erika" >/dev/null
# Zwei PDF statt eines Fotos: Bilder (png, jpg, webp) schickt contao-tiny-compress-images beim Upload an TinyPNG.
for f in document-test.pdf document-2.pdf; do
    printf '%%PDF-1.4\n%% %s\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%%%EOF\n' "$f" \
        | ddev exec contao-console agent:file:upload "files/member-directory/$erika" "$f" "$op" | jq -e '.status == "ok" and .http_requests == {}' >/dev/null \
        || { echo "FEHLER beim Upload $f (oder Netzanfrage)" >&2; exit 1; }
done
jq -nc --arg d "files/member-directory/$erika/document-test.pdf" --arg e "files/member-directory/$erika/document-2.pdf" '{dirDocuments:[$d,$e]}' \
    | br agent:record:update tl_member "$erika" >/dev/null

# --- Weiterer Standort (veröffentlicht, Koordinaten von Hand) und Newsletter-Abo mit derselben Adresse wie Erika
location="$(echo '{"label":"Zweitpraxis","street":"Testplatz 3","postal":"5020","city":"Salzburg","country":"AT","latitude":"47.81","longitude":"13.05","published":true}' | create tl_member_location --into="$erika" $publish)"
recipient="$(echo '{"email":"erika.beispiel@example.test","active":true}' | create tl_newsletter_recipients --into="$channel")"

# --- Frontend: Leser- und Listenmodul, Seite „Verzeichnis Test“ mit der Liste (Liste und Profil auf einer Seite)
theme="$(sql "SELECT id FROM tl_theme ORDER BY id LIMIT 1")"
page="$(jq -nc '{title:"Verzeichnis Test",alias:"verzeichnis-test",type:"regular",published:true}' | create tl_page --into=1)"
reader="$(jq -nc --arg g "$group" '{name:"Verzeichnis Test Leser",type:"member_directory_reader",dirGroups:[$g]}' | create tl_module --into="$theme")"
list="$(jq -nc --arg g "$group" --arg p "$page" --arg r "$reader" '{name:"Verzeichnis Test Liste",type:"member_directory_list",dirGroups:[$g],dirReaderPage:$p,dirReaderModule:$r}' | create tl_module --into="$theme")"
article="$(jq -nc '{title:"Verzeichnis Test",inColumn:"main",published:true}' | create tl_article --into="$page")"
jq -nc --arg m "$list" '{type:"module",module:$m}' | create tl_content --into="$article" >/dev/null

# --- Benutzergruppe für Rechte-Tests (it-editor = h.lewis bekommt sie nur während eines Tests): Feldrechte und in 5.7 cud
sql "INSERT INTO tl_user_group (tstamp, name, alexf) VALUES (UNIX_TIMESTAMP(), 'ACLI Verzeichnis', 'a:2:{i:0;s:22:\"tl_member::dirJobTitle\";i:1;s:25:\"tl_member_location::label\";}')"
if [ "$(sql "SHOW COLUMNS FROM tl_user_group LIKE 'cud'")" != "" ]; then
    sql "UPDATE tl_user_group SET cud = 'a:3:{i:0;s:26:\"tl_member_location::create\";i:1;s:26:\"tl_member_location::update\";i:2;s:26:\"tl_member_location::delete\";}' WHERE name = 'ACLI Verzeichnis'"
fi

# --- Archiv der Dateien und Prüfsummen (Snapshots sichern nur die DB)
ddev exec tar -cf .acli-md-files.tar files/member-directory
jq -n --arg e "$erika" --arg m "$max" --arg l "$lena" --arg loc "$location" --arg r "$recipient" --arg c "$channel" --arg g "$group" \
    --arg p "$page" --arg pr "$(ddev exec sha256sum "files/member-directory/$erika/document-2.pdf" | cut -d' ' -f1)" \
    --arg pd "$(ddev exec sha256sum "files/member-directory/$erika/document-test.pdf" | cut -d' ' -f1)" \
    '{erika:($e|tonumber), max:($m|tonumber), lena:($l|tonumber), location:($loc|tonumber), recipient:($r|tonumber), channel:($c|tonumber), group:($g|tonumber), page:($p|tonumber), sha256:{"document-2.pdf":$pr, "document-test.pdf":$pd}}' \
    > "$here/md-fixture-$version.json"
cat "$here/md-fixture-$version.json"
