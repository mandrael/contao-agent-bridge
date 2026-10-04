#!/usr/bin/env python3
"""E1: Backend-Speicherung wie be.py, wahlweise als anderer Backend-Benutzer (Admin meldet sich an und wechselt per
_switch_user, wie die Contao-Operation „su“; kein Kennwort des Zielbenutzers nötig) und mit den Contao-Meldungen der
Folgeseite (Message::addError/addConfirmation erscheinen erst nach der Weiterleitung).
Aufruf: be-als.py <instanzordner> <benutzer|-> <edit|form> < spec.json   (spec wie be.py: {"path": ..., "values": {...}})
Ausgabe: {"user": angemeldeter Benutzer laut Backend, "status": HTTP-Status des Speicherns, "errors": [...], "messages": [...]}"""
import json, os, re, sys, urllib.parse

inst, user, cmd = sys.argv[1], sys.argv[2], sys.argv[3]
sys.argv = [sys.argv[0], inst, cmd]
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), 'rsce-backend'))
import be  # noqa: E402  (liest die Admin-Zugangsdaten selbst aus der Instanz, gibt sie nie aus)

# Leere Textfelder des Schlüssel-Wert-Assistenten (keyValueWizard) haben im HTML kein value-Attribut; be.parse liefert dann
# None, das als Text „None“ gepostet würde. Der Browser schickt ''.
_parse = be.parse
be.parse = lambda page: [[n, '' if v is None else v] for n, v in _parse(page)]

be.login()
if user != '-':
    be.follow('/contao?_switch_user=' + urllib.parse.quote(user))


def whoami():
    _, page = be.follow('/contao')
    # Profil-Knopf der Kopfzeile: 5.7 <button … contao--toggle-receiver-outlet="#profileMenu">benutzername</button>,
    # 5.3 <span class="profile"><button type="button">Benutzer benutzername</button>
    m = re.search(r'#profileMenu"[^>]*>\s*([^<]+?)\s*</button>', page) or re.search(r'class="profile"><button[^>]*>\s*\S+\s+([^<]+?)\s*</button>', page)
    return m.group(1) if m else ('abgemeldet' if 'tl_login' in page else '?')


def messages(page):
    return [re.sub(r'<[^>]+>', '', m).strip() for m in re.findall(r'<p class="tl_(?:error|confirm|info|new)[^"]*">(.*?)</p>', page, re.S)]


spec = json.loads(sys.stdin.read())
if cmd == 'edit':
    path, page = be.follow(spec['path'])
    if '<form' not in page or 'tl_error' in page and 'act=edit' not in path:
        print(json.dumps({'user': whoami(), 'status': 'kein Formular', 'errors': be.errors(page), 'messages': messages(page)}, ensure_ascii=False))
        sys.exit(1)
    st, h, resp = be.submit(path, page, spec['values'], spec.get('extra_form_fields', []))
    after = be.follow(h['Location'])[1] if st in (301, 302, 303) else resp
    print(json.dumps({'user': whoami(), 'status': st, 'errors': be.errors(resp) if st not in (302, 303) else [], 'messages': messages(after)}, ensure_ascii=False))
    sys.exit(0 if st in (302, 303) else 1)
elif cmd == 'form':
    _, page = be.follow(spec['path'])
    print(json.dumps({'user': whoami(), 'fields': [f for f in be.parse(page) if f[0] != 'REQUEST_TOKEN']}, ensure_ascii=False))
