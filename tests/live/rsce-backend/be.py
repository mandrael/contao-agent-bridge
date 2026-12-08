#!/usr/bin/env python3
"""Backend-Speicherung per HTTP wie ein Browser (Formular lesen, Felder wie das RSCE-JavaScript posten).
Aufruf: be.py <instanzordner> <befehl> ... ; liest Zugangsdaten aus <instanzordner>/.acli-rsce-user (andere Datei im
Instanzordner über BE_CREDS, z. B. .acli-settings-user), gibt sie nie aus."""
import html.parser, http.cookiejar, json, os, re, ssl, sys, urllib.parse, urllib.request

inst = sys.argv[1]
base = 'https://' + inst.rstrip('/').split('/')[-1] + '.ddev.site'
creds = dict(l.split('=', 1) for l in open(inst + '/' + os.path.basename(os.environ.get('BE_CREDS', '.acli-rsce-user'))).read().splitlines() if '=' in l)
ctx = ssl.create_default_context(); ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
jar = http.cookiejar.CookieJar()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


opener = urllib.request.build_opener(urllib.request.HTTPSHandler(context=ctx), urllib.request.HTTPCookieProcessor(jar), NoRedirect)


def req(path, data=None):
    url = path if path.startswith('http') else base + path
    body = urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None
    r = urllib.request.Request(url, body)
    if body is not None:
        r.add_header('Origin', base)  # Contao ab 5.3.54/5.7.17 verlangt sie bei POST, ein Browser schickt sie immer
    try:
        resp = opener.open(r)
        return resp.status, resp.headers, resp.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read().decode(errors='replace')


class Form(html.parser.HTMLParser):
    """Sammelt Felder des Bearbeitungsformulars wie ein Browser (ohne disabled, Checkbox nur angehakt, Select gewählt)."""

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.fields = []  # (name, value)
        self.select = None
        self.textarea = None
        self.option = None

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if 'disabled' in a:
            return
        if tag == 'input' and a.get('name'):
            t = a.get('type', 'text')
            if t in ('submit', 'button', 'image', 'file', 'reset'):
                return
            if t in ('checkbox', 'radio') and 'checked' not in a:
                return
            self.fields.append([a['name'], a.get('value', 'on' if t in ('checkbox', 'radio') else '')])
        elif tag == 'select' and a.get('name'):
            self.select = [a['name'], 'multiple' in a, [], None]
        elif tag == 'option' and self.select is not None:
            self.option = a.get('value', '')
            if self.select[3] is None:
                self.select[3] = self.option
            if 'selected' in a:
                self.select[2].append(self.option)
        elif tag == 'textarea' and a.get('name'):
            self.textarea = [a['name'], '']

    def handle_data(self, data):
        if self.textarea is not None:
            self.textarea[1] += data

    def handle_endtag(self, tag):
        if tag == 'select' and self.select is not None:
            name, multiple, chosen, first = self.select
            for v in chosen or ([] if multiple or first is None else [first]):
                self.fields.append([name, v])
            self.select = None
        elif tag == 'textarea' and self.textarea is not None:
            self.fields.append(self.textarea)
            self.textarea = None


def parse(page):
    m = re.search(r'<form[^>]*id="(tl_[a-z_]+)"[^>]*>', page)
    m = m if m and m.group(1) != 'tl_version' else re.search(r'<form[^>]*id="(?!tl_version)(tl_[a-z_]+)"[^>]*>', page)
    form = page[m.start():]
    form = form[:form.index('</form>')]
    f = Form(); f.feed(form)
    return f.fields


def login():
    _, _, page = req('/contao/login')
    token = re.search(r'name="REQUEST_TOKEN" value="([^"]+)"', page).group(1)
    target = re.search(r'name="_target_path" value="([^"]+)"', page).group(1)
    status, headers, _ = req('/contao/login', {'FORM_SUBMIT': 'tl_login', 'REQUEST_TOKEN': token, '_target_path': target,
                                               '_always_use_target_path': '1', 'username': creds['username'], 'password': creds['password']})
    path, _ = follow('/contao')
    if '/contao/login' in path:
        sys.exit('login failed (status %s)' % status)


def follow(path):
    status, headers, page = req(path)
    while status in (301, 302, 303):
        path = headers['Location']
        status, headers, page = req(path)
    return path, page


def submit(edit_path, page, overrides, extra_form_fields=(), drop=(), save='save'):
    """Postet das Formular mit geänderten Werten. overrides: name -> Wert oder Liste; None = nicht posten (wie disabled).
    extra_form_fields: zusätzliche FORM_FIELDS[]-Einträge (neue Listeneinträge wie das JavaScript)."""
    fields = [f for f in parse(page) if '__rsce_dummy__' not in f[0] and not any(re.fullmatch(d, f[0]) for d in drop)]
    names = {}
    for n, v in fields:
        names.setdefault(n, []).append(v)
    for n, v in overrides.items():
        if v is None:
            names.pop(n, None)
            names.pop(n + '[]', None)
        else:
            names[n] = v if isinstance(v, list) else [v]
    data = [(n, v) for n, vs in names.items() for v in vs]
    # Wie removeDependingFormFields/removeListFormFields: entfernte Felder auch aus FORM_FIELDS streichen.
    removed = [re.sub(r'\[.*$', '', n) for n, v in overrides.items() if v is None] + [re.sub(r'\[.*$', '', f[0]) for f in parse(page) if '__rsce_dummy__' in f[0]]
    out = []
    for n, v in data:
        if n == 'FORM_FIELDS[]':
            v = ','.join(x for x in re.split(r'[,;]', v) if x and x not in removed and '__rsce_dummy__' not in x)
        out.append((n, v))
    out += [('FORM_FIELDS[]', x) for x in extra_form_fields]
    if save:
        out.append((save, '1'))
    status, headers, resp = req(edit_path, out)
    return status, headers, resp


def errors(page):
    return re.findall(r'<p class="tl_error[^"]*">(.*?)</p>', page) + re.findall(r'class="tl_error[^"]*"[^>]*>(.*?)<', page)


if __name__ == '__main__':
    login()
    cmd = sys.argv[2]
    spec = json.loads(sys.stdin.read())
    if cmd == 'create':
        # spec: {do, table, pid, type, values:{}, extra_form_fields:[], drop:[]}
        # Wie ein Klick auf „Neues Element“: Link samt rt/ref aus der Liste des Elternelements.
        _, listing = follow('/contao?do=%s&table=%s&id=%s' % (spec['do'], spec['table'], spec['pid']))
        links = [l.replace('&amp;', '&') for l in re.findall(r'href="([^"]*act=create[^"]*)"', listing)]
        if not any('pid=%s&' % spec['pid'] in l + '&' for l in links):
            # Contao 5.7: „Neu“ und das Einfügeziel sind POST-Formulare (act=paste&mode=create, dann act=create).
            def post_form(page, pattern):
                m = re.search(r'<form action="([^"]*' + pattern + r'[^"]*)" method="POST">(.*?)</form>', page, re.S)
                hidden = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', m.group(2)))
                st, h, page = req(m.group(1).replace('&amp;', '&'), hidden)
                return follow(h['Location']) if st in (301, 302, 303) else (m.group(1), page)
            target = r'act=create&amp;mode=2&amp;pid=%s(?=&amp;|")' % spec['pid']
            if not re.search(target, listing):
                _, listing = post_form(listing, r'act=paste&amp;mode=create')
            path, page = post_form(listing, target)
        else:
            path, page = follow(next(l for l in links if 'pid=%s&' % spec['pid'] in l + '&'))
        rid = re.search(r'[?&]id=(\d+)', path).group(1)
        # Typ wechseln wie onchange="Backend.autoSubmit": FORM_SUBMIT + SUBMIT_TYPE=auto
        st, h, resp = submit(path, page, {'type': spec['type'], 'SUBMIT_TYPE': 'auto'}, save=None)
        path2, page = follow(path)
        st, h, resp = submit(path, page, spec['values'], spec.get('extra_form_fields', []))
        if st not in (302, 303):
            print(json.dumps({'id': rid, 'status': st, 'errors': errors(resp)}, ensure_ascii=False)); sys.exit(1)
        print(json.dumps({'id': rid, 'status': st}))
    elif cmd == 'edit':
        path, page = follow(spec['path'])
        st, h, resp = submit(path, page, spec['values'], spec.get('extra_form_fields', []))
        print(json.dumps({'status': st, 'errors': errors(resp) if st not in (302, 303) else []}, ensure_ascii=False))
        if st not in (302, 303):
            sys.exit(1)  # Validierungsfehler (200) oder 403: kein Erfolg
    elif cmd == 'form':
        # Formularfelder eines Datensatzes zeigen (Namen und Werte), zur Kontrolle
        _, page = follow(spec['path'])
        print(json.dumps([f for f in parse(page) if f[0] != 'REQUEST_TOKEN'], ensure_ascii=False))
    elif cmd == 'page':
        # Rohes HTML einer Backend-Seite (z. B. Datumsformat des Datepickers). do=settings enthält geheime Werte
        # (z. B. TinyPNG-Schlüssel): Ausgabe nur maschinell auswerten, nie anzeigen; dasselbe gilt für form.
        print(follow(spec['path'])[1])
