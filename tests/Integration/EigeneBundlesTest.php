<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * E2: Code für die bestätigten Befunde der eigenen Bundles (docs/plan-eigene-bundles.md, „Nach der Planprüfung“; Messung
 * docs/recherche/eigene-bundles-messung-2026-10-04.md): autolink-Regex nur kompilierbar und mit --force,
 * warnings.contao_messages (Geocoding Standort und Inline-Marker), warnings.emptied_fields (Icon-Schlüssel),
 * leerer Schlüssel-Wert-Assistent im Rundlauf, Cache-Invalidierung der Karten nach Standortänderungen,
 * confirm-member-email-change: E-Mail-Änderung bei offenem Link bzw. Anker nur mit --force, Anmeldename folgt der E-Mail.
 *
 * Ausgangszustand: Snapshot acli-c5x-eigene (tests/live/eigene-testdaten.sh, MD-Testdaten, Nominatim-Attrappe auch per
 * HTTPS). Nachweise per SQL, CHECKSUM TABLE, HTTP mit Contao-Cache. Tests mit Mitgliedern setzen über md-reset.sh zurück;
 * der Schalter „E-Mail als Benutzername“ liegt in einer Datei (localconfig), tearDown schaltet ihn wieder aus.
 * Die Seite /contao?do=settings enthält weitere, teils geheime Werte: nie die Seite oder das Formular ausgeben.
 */
class EigeneBundlesTest extends IntegrationTestCase
{
    use SwitchFormTrait;

    private const KEY = 'memberEmailAsUsername';

    private const ADMIN = '.acli-rsce-user';

    private const ADMIN_OP = '--operator=it-admin';

    /** @var array<string, mixed> */
    private array $fx;

    /** @var array<string, mixed> */
    private array $md;

    private bool $reset = false;

    private bool $switched = false;

    private string|null $adminEmail = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (null === $this->sqlValue("SHOW TABLES LIKE 'tl_autolink'") || null === $this->sqlValue("SHOW TABLES LIKE 'tl_maplibre_location'")) {
            $this->markTestSkipped('mandrael/contao-autolink or contao-maplibre is not installed.');
        }

        $version = $this->contaoVersion();
        $this->fx = json_decode((string) file_get_contents(\dirname(__DIR__).'/live/eigene-fixture-'.$version.'.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->md = json_decode((string) file_get_contents(\dirname(__DIR__).'/live/md-fixture-'.$version.'.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Acliwort', $this->sqlValue('SELECT tag FROM tl_autolink WHERE id = '.$this->fx['autolink'][0]), 'Test data must be in place (snapshot acli-c5x-eigene)');
        $this->assertSame('', $this->sqlValue('SELECT regex FROM tl_autolink WHERE id = '.$this->fx['autolink'][0]));
        $this->dir = (string) getenv('ACLI_DDEV');
    }

    protected function tearDown(): void
    {
        if ($this->switched) {
            // adminEmail zurück, wenn der Test ihn geändert hat; leer lässt das Formular nicht zu (Pflichtfeld): dann bleibt der
            // Testwert wie nach SwitchFormTrait::setUpSwitchForm() der Template-Tests.
            $restore = null !== $this->adminEmail && '' !== $this->adminEmail ? ['adminEmail' => $this->adminEmail] : [];
            $this->assertSame([0, []], $this->save(self::ADMIN, null, [self::KEY => ''] + $restore), 'Could not switch "e-mail as username" off');
            $this->assertFalse($this->switchOn());
        }

        if ($this->reset) {
            $this->exec([\dirname(__DIR__).'/live/md-reset.sh', (string) getenv('ACLI_DDEV')], null, $exit);
            $this->assertSame(0, $exit, 'md-reset.sh');
        }

        parent::tearDown();
    }

    /**
     * Ab contao-autolink 0.5.4 lehnt der Callback des Bundles ein ungültiges Muster schon beim Speichern ab (Felder tag und
     * regex, Text in der Backend-Sprache); davor kam die Meldung der Bridge (AutolinkGuard). Beide Wege: Exit 2 validation.
     *
     * @param array<string, mixed> $json
     */
    private function assertPatternRejected(array $json, string $bridgeField, string $bridgeError): void
    {
        $this->assertArrayHasKey('tag', $json['fields']);

        if ($bridgeField === $json['fields']['tag']) {
            $this->assertSame(['tag' => $bridgeField], $json['fields']);
            $this->assertStringContainsString($bridgeError, $json['error']);

            return;
        }

        $this->assertSame($json['fields']['tag'], $json['fields']['regex'] ?? null);
        $this->assertNotSame('', $json['error']);
    }

    public function testAutolinkRegexMustCompileAndNeedsForce(): void
    {
        $k1 = (string) $this->fx['autolink'][0];
        $k4 = (string) $this->fx['autolink'][3];
        $sum = $this->checksum();
        $max = $this->sqlValue('SELECT MAX(id) FROM tl_autolink');

        // Ungültiges Muster: validation am Feld tag, auch mit --force, im Probelauf wie echt.
        foreach ([['--dry-run'], [], ['--force']] as $options) {
            $json = $this->refused(['agent:record:update', 'tl_autolink', $k1, ...$options, self::ADMIN_OP], ['regex' => true, 'tag' => 'Acli(wort'], 2, 'validation');
            $this->assertPatternRejected($json, 'invalid regular expression', 'missing closing parenthesis');
        }

        // Kompiliert, scheitert aber schon am leeren Text (Backtracking-Limit): eigene Meldung, auch mit --force.
        $json = $this->refused(['agent:record:update', 'tl_autolink', $k1, '--dry-run', '--force', self::ADMIN_OP], ['regex' => true, 'tag' => '(?:(?=)|(?=)){20}(?=.)'], 2, 'validation');
        $this->assertPatternRejected($json, 'regular expression fails', 'Backtrack limit');

        // Gültiges Muster ohne --force: denied (update, Probelauf, create, Probelauf des Anlegens); nichts geschrieben.
        foreach ([['agent:record:update', 'tl_autolink', $k1], ['agent:record:update', 'tl_autolink', $k1, '--dry-run'], ['agent:record:create', 'tl_autolink', '--into='.$k1], ['agent:record:create', 'tl_autolink', '--into='.$k1, '--dry-run']] as $command) {
            $json = $this->refused([...$command, self::ADMIN_OP], ['regex' => true, 'tag' => 'Acli(wort|intern)', 'type' => 'none'], 3, 'denied');
            $this->assertSame(['tag' => 'needs --force'], $json['fields']);
        }

        $this->assertSame($sum, $this->checksum());
        $this->assertSame($max, $this->sqlValue('SELECT MAX(id) FROM tl_autolink'));

        // Kein Regex, oder nur andere Felder: frei. Mit --force: Probelauf ok.
        $this->ok(['agent:record:update', 'tl_autolink', $k1, '--dry-run', self::ADMIN_OP], ['tag' => 'Acli(wort']);
        $this->ok(['agent:record:update', 'tl_autolink', $k1, '--dry-run', '--force', self::ADMIN_OP], ['regex' => true, 'tag' => 'Acli(wort|intern)']);

        try {
            $this->sql("UPDATE tl_autolink SET regex = '1', tag = 'Acli(kind)' WHERE id = $k4");
            $this->ok(['agent:record:update', 'tl_autolink', $k4, '--dry-run', self::ADMIN_OP], ['description' => 'E2']);
            $this->ok(['agent:record:update', 'tl_autolink', $k4, '--dry-run', self::ADMIN_OP], ['regex' => false]);
            $this->refused(['agent:record:update', 'tl_autolink', $k4, '--dry-run', self::ADMIN_OP], ['tag' => 'Acli(kinder)'], 3, 'denied');
            $this->refused(['agent:record:update', 'tl_autolink', $k4, '--dry-run', '--force', self::ADMIN_OP], ['tag' => 'Acli(kinder'], 2, 'validation');
        } finally {
            $this->sql("UPDATE tl_autolink SET regex = '', tag = 'Aclikind' WHERE id = $k4");
        }

        // Echt mit --force (tl_autolink hat keine Versionen, version:restore entfällt).
        try {
            $this->ok(['agent:record:update', 'tl_autolink', $k1, '--force', self::ADMIN_OP], ['regex' => true, 'tag' => 'Acli(wort)']);
            $this->assertSame(['1', 'Acli(wort)'], $this->sql("SELECT regex, tag FROM tl_autolink WHERE id = $k1")[0]);
        } finally {
            $this->ok(['agent:record:update', 'tl_autolink', $k1, self::ADMIN_OP], ['regex' => false, 'tag' => 'Acliwort']);
        }

        $this->assertSame(['', 'Acliwort'], $this->sql("SELECT regex, tag FROM tl_autolink WHERE id = $k1")[0]);

        // agent:undo eines gelöschten Regex-Begriffs (auch als Kind): dieselbe Prüfung vor dem Undo, der Eintrag bleibt.
        $child = null;

        try {
            $child = (string) $this->ok(['agent:record:create', 'tl_autolink', '--into='.$k4, '--force', self::ADMIN_OP], ['regex' => true, 'tag' => 'Acli(e2)', 'type' => 'none'])['id'];
            $undo = (string) $this->ok(['agent:record:delete', 'tl_autolink', $k4, self::ADMIN_OP])['undo_id'];
            $this->assertNull($this->sqlValue("SELECT id FROM tl_autolink WHERE id = $child"));
            $this->assertSame(['tag' => 'needs --force'], $this->refused(['agent:undo', $undo, self::ADMIN_OP], null, 3, 'denied')['fields']);
            $this->assertSame($undo, $this->sqlValue("SELECT id FROM tl_undo WHERE id = $undo"));
            $this->assertNull($this->sqlValue("SELECT id FROM tl_autolink WHERE id = $k4"));

            // Muster im Undo-Eintrag unbrauchbar gemacht: Exit 2 auch mit --force.
            $data = (string) $this->sqlValue("SELECT HEX(data) FROM tl_undo WHERE id = $undo");
            $broken = str_replace(strtoupper(bin2hex('s:8:"Acli(e2)"')), strtoupper(bin2hex('s:8:"Acli(e2("')), $data);
            $this->assertNotSame($data, $broken);
            $this->sql("UPDATE tl_undo SET data = UNHEX('$broken') WHERE id = $undo");

            try {
                $this->refused(['agent:undo', $undo, '--force', self::ADMIN_OP], null, 2, 'validation');
            } finally {
                // Vor jeder Zusicherung zurück, sonst stellte finally unten den kaputten Eintrag nicht her.
                $this->sql("UPDATE tl_undo SET data = UNHEX('$data') WHERE id = $undo");
            }

            $this->ok(['agent:undo', $undo, '--force', self::ADMIN_OP]);
            $this->assertSame(['1', 'Acli(e2)'], $this->sql("SELECT regex, tag FROM tl_autolink WHERE id = $child")[0]);
        } finally {
            if (null === $this->sqlValue("SELECT id FROM tl_autolink WHERE id = $k4") && isset($undo)) {
                $this->ok(['agent:undo', $undo, '--force', self::ADMIN_OP]);
            }

            if (null !== $child) {
                $this->sql("DELETE FROM tl_autolink WHERE id = $child");
            }
        }

        $this->assertSame(['', 'Aclikind'], $this->sql("SELECT regex, tag FROM tl_autolink WHERE id = $k4")[0]);
    }

    public function testGeocodingErrorsAreReturnedAsContaoMessages(): void
    {
        $created = [];
        // Unabhängiger Beleg: jede Anfrage steht im Protokoll der Attrappe (Host nominatim.openstreetmap.org, Adresse, Fall).
        $lines = \count($this->geocodingLog());

        try {
            // Treffer: Koordinaten, keine Warnung (die Bestätigung des Bundles ist keine Fehlermeldung).
            $json = $this->ok(['agent:record:create', 'tl_maplibre_location', self::ADMIN_OP], $this->location('Geogasse 1'));
            $created[] = $json['id'];
            $this->assertArrayNotHasKey('warnings', $json);
            $this->assertNewLogLine($lines, 'Geogasse 1');
            $this->assertSame(['47.8', '13.04'], $this->sql('SELECT latitude, longitude FROM tl_maplibre_location WHERE id = '.$json['id'])[0]);

            // leer, ungültig, 0/0, Zeitüberschreitung: gespeichert ohne Koordinaten wie im Backend, Status ok mit Meldung.
            foreach (['acli-leer', 'acli-ungueltig', 'acli-null', 'acli-langsam'] as $case) {
                $json = $this->ok(['agent:record:create', 'tl_maplibre_location', self::ADMIN_OP], $this->location('Geogasse '.$case));
                $created[] = $json['id'];
                $this->assertTrue($json['created'], $case);
                $this->assertSame(['nominatim.openstreetmap.org' => 1], $json['http_requests'], $case);
                $this->assertSame(['contao_messages' => ['Geocoding fehlgeschlagen. Bitte Koordinaten manuell eintragen.']], $json['warnings'], $case);
                $this->assertSame(['', ''], $this->sql('SELECT latitude, longitude FROM tl_maplibre_location WHERE id = '.$json['id'])[0], $case);
                $this->assertNewLogLine($lines, 'Geogasse '.$case);
            }

            // Probelauf: onsubmit läuft nicht, also kein Geocoding und keine Meldung (Doku).
            $json = $this->ok(['agent:record:create', 'tl_maplibre_location', '--dry-run', self::ADMIN_OP], $this->location('Geogasse acli-leer'));
            $this->assertArrayNotHasKey('warnings', $json);
            $this->assertSame([], $json['http_requests']);
            $this->assertCount($lines, $this->geocodingLog());
        } finally {
            foreach ($created as $id) {
                $this->ok(['agent:record:delete', 'tl_maplibre_location', (string) $id, self::ADMIN_OP]);
            }
        }

        // Inline-Marker: geocodiert beim zweiten Speichern (Bundle liest den Stand vor dem Speichern), Meldung je Zeile.
        $article = $this->sqlValue('SELECT pid FROM tl_content WHERE id = '.$this->fx['maps']['a']);
        $id = (string) $this->ok(['agent:record:create', 'tl_content', '--into='.$article, self::ADMIN_OP], ['type' => 'maplibre_map', 'maplibre_inline' => "Inline E2; Inlineweg 2 acli-leer, Linz\nInline Wien; Inlineweg 3 acli-wien"])['id'];

        try {
            $json = $this->ok(['agent:record:update', 'tl_content', $id, self::ADMIN_OP], ['headline' => ['unit' => 'h2', 'value' => 'E2 Inline']]);
            $this->assertSame(['nominatim.openstreetmap.org' => 2], $json['http_requests']);
            $this->assertNewLogLine($lines, 'Inlineweg 2 acli-leer', 'Inlineweg 3 acli-wien');
            $this->assertSame(['contao_messages' => ['Geocoding fehlgeschlagen für: Inlineweg 2 acli-leer, Linz']], $json['warnings']);
            $this->assertStringContainsString('48.2082', (string) $this->sqlValue("SELECT maplibre_inline_cache FROM tl_content WHERE id = $id"));
        } finally {
            $this->ok(['agent:record:delete', 'tl_content', $id, self::ADMIN_OP]);
        }
    }

    public function testFieldsEmptiedByTheWidgetAreReported(): void
    {
        $l1 = (string) $this->fx['locations'][0];
        $sum = $this->checksum();

        $json = $this->ok(['agent:record:update', 'tl_maplibre_location', $l1, '--dry-run', self::ADMIN_OP], ['icon' => 'acli-unbekannt', 'description' => 'E2']);
        $this->assertSame(['emptied_fields' => ['icon']], $json['warnings']);
        $this->assertSame($sum, $this->checksum());

        // Bekannter Schlüssel, leerer Wert, abgewählte Checkbox: keine Warnung.
        $this->assertArrayNotHasKey('warnings', $this->ok(['agent:record:update', 'tl_maplibre_location', $l1, '--dry-run', self::ADMIN_OP], ['icon' => 'library', 'description' => '', 'published' => false]));

        try {
            $json = $this->ok(['agent:record:update', 'tl_maplibre_location', $l1, self::ADMIN_OP], ['icon' => 'acli-unbekannt']);
            $this->assertSame(['emptied_fields' => ['icon']], $json['warnings']);
            $this->assertSame('', $this->sqlValue("SELECT icon FROM tl_maplibre_location WHERE id = $l1"));
        } finally {
            $this->ok(['agent:record:update', 'tl_maplibre_location', $l1, self::ADMIN_OP], ['icon' => 'college']);
        }

        $this->assertSame('college', $this->sqlValue("SELECT icon FROM tl_maplibre_location WHERE id = $l1"));
    }

    public function testEmptyKeyValueWizardRoundTrips(): void
    {
        $map = (string) $this->fx['maps']['b'];
        $this->assertSame('NULL', $this->sqlValue("SELECT IFNULL(maplibre_category_colors, 'NULL') FROM tl_content WHERE id = $map"));
        $payload = $this->ok(['agent:record:get', 'tl_content', $map, '--palette', self::ADMIN_OP])['record'];
        $this->assertNull($payload['maplibre_category_colors']);
        $article = $this->sqlValue("SELECT pid FROM tl_content WHERE id = $map");
        $created = null;

        try {
            $json = $this->ok(['agent:record:update', 'tl_content', $map, self::ADMIN_OP], $payload);
            $this->assertArrayNotHasKey('warnings', $json);
            // Wie das Backend: leere Liste statt NULL (gleichwertig, Messung E1 Abschnitt 5).
            $this->assertSame('a:0:{}', $this->sqlValue("SELECT maplibre_category_colors FROM tl_content WHERE id = $map"));
            $this->assertSame(['acli-kat-a'], unserialize((string) $this->sqlValue("SELECT maplibre_categories FROM tl_content WHERE id = $map")));

            $created = (string) $this->ok(['agent:record:create', 'tl_content', '--into='.$article, self::ADMIN_OP], $payload)['id'];
            $this->assertSame(['maplibre_map', 'a:0:{}'], $this->sql("SELECT type, maplibre_category_colors FROM tl_content WHERE id = $created")[0]);
        } finally {
            if (null !== $created) {
                $this->ok(['agent:record:delete', 'tl_content', $created, self::ADMIN_OP]);
            }

            $this->sql("UPDATE tl_content SET maplibre_category_colors = NULL WHERE id = $map");
        }
    }

    public function testLocationChangesInvalidateThePagesWithMaps(): void
    {
        $l1 = (string) $this->fx['locations'][0];
        $page = 'eigene-test-a.html';
        $title = (string) $this->sqlValue("SELECT title FROM tl_maplibre_location WHERE id = $l1");
        $undo = null;

        try {
            // Ohne Änderung (gleicher Titel): keine Invalidierung.
            $this->warmCache($page);
            $this->assertSame([], $this->ok(['agent:record:update', 'tl_maplibre_location', $l1, self::ADMIN_OP], ['title' => $title])['changed']);
            $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http($page)[0]);

            $this->ok(['agent:record:update', 'tl_maplibre_location', $l1, self::ADMIN_OP], ['title' => 'Acli Standort E2']);
            [$head, $body] = $this->http($page);
            $this->assertMatchesRegularExpression('/contao-cache: miss/i', $head);
            $this->assertStringContainsString('Acli Standort E2', $body);

            // Löschen: Karte A (nur L1) verschwindet; undo bringt sie zurück, jeweils sofort.
            $this->warmCache($page);
            $undo = (string) $this->ok(['agent:record:delete', 'tl_maplibre_location', $l1, self::ADMIN_OP])['undo_id'];
            [$head, $body] = $this->http($page);
            $this->assertMatchesRegularExpression('/contao-cache: miss/i', $head);
            $this->assertStringNotContainsString('Acli Standort E2', $body);

            $this->warmCache($page);
            $this->ok(['agent:undo', $undo, self::ADMIN_OP]);
            [$head, $body] = $this->http($page);
            $this->assertMatchesRegularExpression('/contao-cache: miss/i', $head);
            $this->assertStringContainsString('Acli Standort E2', $body);
        } finally {
            // Scheitert eine Prüfung zwischen delete und undo, fehlt L1: erst wiederherstellen, dann den Titel.
            if (null === $this->sqlValue("SELECT id FROM tl_maplibre_location WHERE id = $l1")) {
                // undo_id fehlt, wenn delete schon committet war, die Antwort aber scheiterte: jüngsten Undo-Eintrag nehmen.
                $undo ??= (string) $this->sqlValue("SELECT id FROM tl_undo WHERE fromTable = 'tl_maplibre_location' ORDER BY id DESC LIMIT 1");
                $this->ok(['agent:undo', $undo, self::ADMIN_OP]);
            }

            $this->ok(['agent:record:update', 'tl_maplibre_location', $l1, self::ADMIN_OP], ['title' => $title]);
        }
    }

    public function testEmailChangeWithOpenLinkOrAnchorNeedsForce(): void
    {
        $this->requireEmailBundle();
        $max = (string) $this->md['max'];
        $this->reset = true;
        // Version mit der bisherigen Adresse (sonst gleich, z. B. Gruppen), dann eine mit anderer: version:restore setzt die Adresse
        // zurück. Ohne offenen Link frei.
        $old = (string) $this->ok(['agent:record:update', 'tl_member', $max, self::ADMIN_OP], ['city' => 'Wels'])['version'];
        $this->ok(['agent:record:update', 'tl_member', $max, self::ADMIN_OP], ['email' => 'max.zwischen@example.test']);
        $email = (string) $this->sqlValue("SELECT email FROM tl_member WHERE id = $max");
        $this->assertSame('max.zwischen@example.test', $email);

        // Offener Link wie EmailChangeListener::issueToken() (Präfix email, Bezug tl_member), ohne Mail.
        $token = 'email-'.bin2hex(random_bytes(9));
        $this->sql(\sprintf("INSERT INTO tl_opt_in (tstamp, token, createdOn, removeOn, email) VALUES (%1\$d, '%2\$s', %1\$d, %3\$d, 'max.neu@example.test')", time(), $token, time() + 86400));
        $this->sql("INSERT INTO tl_opt_in_related (pid, relTable, relId) SELECT id, 'tl_member', $max FROM tl_opt_in WHERE token = '$token'");
        $sum = $this->checksum();

        foreach ([['--dry-run'], []] as $options) {
            $json = $this->refused(['agent:record:update', 'tl_member', $max, ...$options, self::ADMIN_OP], ['email' => 'max.korrektur@example.test'], 4, 'conflict');
            $this->assertSame(['confirmation_links' => '1'], $json['fields']);
            // Die Version setzt die frühere Adresse zurück: derselbe Konflikt.
            $this->assertSame(['confirmation_links' => '1'], $this->refused(['agent:version:restore', 'tl_member', $max, $old, ...$options, self::ADMIN_OP], null, 4, 'conflict')['fields']);
        }

        $this->assertSame($sum, $this->checksum());
        // Andere Felder und unveränderte Adresse: frei.
        $this->ok(['agent:record:update', 'tl_member', $max, '--dry-run', self::ADMIN_OP], ['city' => 'Steyr', 'email' => $email]);

        // Bestätigter, entwerteter oder abgelaufener Link zählt nicht, ebenso ein Link anderer Art (Passwort).
        foreach (['confirmedOn = '.time(), "invalidatedThrough = 'x'", 'createdOn = '.(time() - 90000), "token = 'pw-acli-e2'"] as $set) {
            $this->sql("UPDATE tl_opt_in SET $set WHERE token = '$token'");
            $this->ok(['agent:record:update', 'tl_member', $max, '--dry-run', self::ADMIN_OP], ['email' => 'max.korrektur@example.test']);
            $this->sql("UPDATE tl_opt_in SET token = '$token', confirmedOn = 0, invalidatedThrough = '', createdOn = ".time()." WHERE token IN ('$token', 'pw-acli-e2')");
        }

        // Gültiger Sicherheitsanker (Widerruf zur alten Adresse) ebenso; abgelaufen zählt nicht.
        $this->sql("DELETE FROM tl_opt_in_related WHERE pid = (SELECT id FROM tl_opt_in WHERE token = '$token')");
        $this->sql("UPDATE tl_member SET emailChangeAnchorHash = SHA2('acli-e2', 256), emailChangeAnchorEmail = 'max.alt@example.test', emailChangeAnchorExpires = ".(time() + 3600)." WHERE id = $max");
        $this->assertSame(['revoke_anchor' => 'active'], $this->refused(['agent:record:update', 'tl_member', $max, self::ADMIN_OP], ['email' => 'max.korrektur@example.test'], 4, 'conflict')['fields']);
        $this->assertSame(['revoke_anchor' => 'active'], $this->refused(['agent:version:restore', 'tl_member', $max, $old, '--dry-run', self::ADMIN_OP], null, 4, 'conflict')['fields']);
        $this->ok(['agent:version:restore', 'tl_member', $max, $old, '--dry-run', '--force', self::ADMIN_OP]);
        $this->sql('UPDATE tl_member SET emailChangeAnchorExpires = '.(time() - 1)." WHERE id = $max");
        $this->ok(['agent:record:update', 'tl_member', $max, '--dry-run', self::ADMIN_OP], ['email' => 'max.korrektur@example.test']);

        // --force schreibt.
        $this->sql('UPDATE tl_member SET emailChangeAnchorExpires = '.(time() + 3600)." WHERE id = $max");
        $this->ok(['agent:record:update', 'tl_member', $max, '--force', self::ADMIN_OP], ['email' => 'max.korrektur@example.test']);
        $this->assertSame('max.korrektur@example.test', $this->sqlValue("SELECT email FROM tl_member WHERE id = $max"));
    }

    public function testLoginNameFollowingTheEmailNeedsForce(): void
    {
        $this->requireEmailBundle();
        $max = (string) $this->md['max'];
        $this->reset = true;
        $this->assertFalse($this->switchOn(), '"E-mail as username" must be off at the start');
        $this->sql("UPDATE tl_member SET username = 'max-alt' WHERE id = $max");

        // Schalter aus: nichts; die Version dient unten version:restore (Anmeldename max-alt).
        $json = $this->ok(['agent:record:update', 'tl_member', $max, self::ADMIN_OP], ['city' => 'Wels']);
        $this->assertArrayNotHasKey('side_effects', $json);
        $old = (string) $json['version'];

        $this->switched = true;
        $this->adminEmail = $this->formValue(self::ADMIN, 'adminEmail');

        if ('' === $this->adminEmail) {
            $this->assertSame([0, []], $this->save(self::ADMIN, null, ['adminEmail' => 'admin@example.test']));
        }

        $this->assertSame([0, []], $this->save(self::ADMIN, null, [self::KEY => '1']));
        $this->assertTrue($this->switchOn());
        $sum = $this->checksum();

        $json = $this->ok(['agent:record:update', 'tl_member', $max, '--dry-run', self::ADMIN_OP], ['city' => 'Steyr']);
        $this->assertSame(['username_may_change' => true], $json['side_effects']);

        $json = $this->refused(['agent:record:update', 'tl_member', $max, self::ADMIN_OP], ['city' => 'Steyr'], 4, 'conflict');
        $this->assertSame(['username' => 'changed'], $json['fields']);
        $this->assertSame($sum, $this->checksum());
        $this->assertSame(['max-alt', 'Wels'], $this->sql("SELECT username, city FROM tl_member WHERE id = $max")[0]);

        $json = $this->ok(['agent:record:update', 'tl_member', $max, '--force', self::ADMIN_OP], ['city' => 'Steyr']);
        $this->assertSame(['username_changed' => true], $json['side_effects']);
        // Nur der Name in changed, nie der neue Anmeldename (= E-Mail-Adresse) als Wert.
        $this->assertContains('username', $json['changed']);
        $this->assertArrayNotHasKey('username', $json['values']);
        $this->assertStringNotContainsString('max.muster@example.test', json_encode($json, JSON_THROW_ON_ERROR));
        $this->assertSame(['max.muster@example.test', 'Steyr'], $this->sql("SELECT username, city FROM tl_member WHERE id = $max")[0]);

        // Danach im Gleichklang: keine Änderung, keine Meldung, kein --force nötig.
        $json = $this->ok(['agent:record:update', 'tl_member', $max, self::ADMIN_OP], ['city' => 'Linz']);
        $this->assertArrayNotHasKey('side_effects', $json);
        $this->assertArrayNotHasKey('side_effects', $this->ok(['agent:record:update', 'tl_member', $max, '--dry-run', self::ADMIN_OP], ['city' => 'Steyr']));

        // version:restore setzt den Anmeldenamen der Version (ohne onsubmit): Meldung ohne Wert, kein --force nötig.
        $json = $this->ok(['agent:version:restore', 'tl_member', $max, $old, self::ADMIN_OP]);
        $this->assertSame(['username_changed' => true], $json['side_effects']);
        $this->assertContains('username', $json['changed']);
        $this->assertArrayNotHasKey('username', $json['values']);
        $this->assertSame('max-alt', $this->sqlValue("SELECT username FROM tl_member WHERE id = $max"));
    }

    /**
     * @return list<string>
     */
    private function geocodingLog(): array
    {
        $file = (string) getenv('ACLI_DDEV').'/var/acli-nominatim.log';
        $this->assertFileExists($file, 'Nominatim stand-in log missing');

        return file($file, FILE_IGNORE_NEW_LINES) ?: [];
    }

    /**
     * Seit $lines (fortlaufend gezählt) eine neue Zeile der Attrappe für diese Adresse, über den umgeleiteten Host.
     */
    private function assertNewLogLine(int &$lines, string ...$addresses): void
    {
        $new = \array_slice($this->geocodingLog(), $lines);
        $lines += \count($new);

        foreach ($addresses as $address) {
            $this->assertNotEmpty(array_filter($new, static fn (string $line): bool => str_contains($line, ' nominatim.openstreetmap.org '.$address)), $address.': '.implode(' | ', $new));
        }
    }

    private function requireEmailBundle(): void
    {
        if (null === $this->sqlValue("SHOW COLUMNS FROM tl_member LIKE 'emailChangeAnchorHash'")) {
            $this->markTestSkipped('mandrael/contao-confirm-member-email-change is not installed.');
        }

        $this->assertSame('max.muster@example.test', $this->sqlValue('SELECT email FROM tl_member WHERE id = '.$this->md['max']), 'MD test data must be in place (tests/live/md-reset.sh)');
    }

    private function switchOn(): bool
    {
        $this->assertSame(1, preg_match('/<input type="checkbox" name="'.self::KEY.'"[^>]*>/', $this->page(self::ADMIN), $m), self::KEY.' missing in form');

        return str_contains($m[0], 'checked');
    }

    /**
     * @return array<string, mixed>
     */
    private function location(string $street): array
    {
        return ['title' => 'Acli E2 '.$street, 'street' => $street, 'postal' => '5020', 'city' => 'Salzburg', 'country' => 'AT', 'published' => false];
    }

    public function testAutolinkPublishingARegexTermIsChecked(): void
    {
        $k4 = (string) $this->fx['autolink'][3];
        [$published, $regex, $tag] = $this->sql("SELECT published, regex, tag FROM tl_autolink WHERE id = $k4")[0];
        $sum = $this->checksum();
        $show = ['agent:record:visibility', 'tl_autolink', $k4, '--show', '--dry-run', self::ADMIN_OP];

        try {
            // Unveröffentlichter Regex-Begriff mit ungültigem Muster: Veröffentlichen scheitert, auch mit --force.
            $this->sql("UPDATE tl_autolink SET published = '', regex = '1', tag = 'Acli(kind' WHERE id = $k4");
            $this->refused($show, null, 2, 'validation');
            $this->refused([...$show, '--force'], null, 2, 'validation');
            // Zurücknehmen bleibt frei.
            $this->ok(['agent:record:visibility', 'tl_autolink', $k4, '--hide', '--dry-run', self::ADMIN_OP]);

            // Gültiges Muster: ohne --force denied, mit --force geht es.
            $this->sql("UPDATE tl_autolink SET tag = 'Acli(kind)' WHERE id = $k4");
            $json = $this->refused($show, null, 3, 'denied');
            $this->assertSame(['tag' => 'needs --force'], $json['fields']);
            $this->ok([...$show, '--force']);

            // Gegenprobe: ohne Regex geht das Veröffentlichen wie bisher.
            $this->sql("UPDATE tl_autolink SET regex = '' WHERE id = $k4");
            $this->ok($show);
        } finally {
            $this->sql(\sprintf('UPDATE tl_autolink SET published = %s, regex = %s, tag = %s WHERE id = %s', "'$published'", "'$regex'", "'$tag'", $k4));
        }

        $this->assertSame($sum, $this->checksum());
    }

    public function testAutolinkWithdrawingARegexTermNeedsNoForce(): void
    {
        $k4 = (string) $this->fx['autolink'][3];
        [$published, $regex, $tag, $start, $stop] = $this->sql("SELECT published, regex, tag, start, stop FROM tl_autolink WHERE id = $k4")[0];
        $sum = $this->checksum();
        $update = ['agent:record:update', 'tl_autolink', $k4, '--dry-run', self::ADMIN_OP];

        try {
            // Aktiver Regex-Begriff mit gültigem Muster: Zurücknehmen (stop vergangen, start in der Zukunft, ausblenden) ohne --force.
            $this->sql("UPDATE tl_autolink SET published = '1', regex = '1', tag = 'Acli(kind)', start = '', stop = '' WHERE id = $k4");
            $this->ok([...$update], ['stop' => time() - 3600]);
            $this->ok([...$update], ['start' => time() + 3600]);
            $this->ok(['agent:record:visibility', 'tl_autolink', $k4, '--hide', '--dry-run', self::ADMIN_OP]);
            // Gegenprobe: Muster ändern bleibt geprüft.
            $this->refused([...$update], ['tag' => 'Acli(kinder)'], 3, 'denied');

            // Gegenprobe: bereits zurückgenommen, dann Wiederaktivieren (stop leer, start leer, einblenden) ist geprüft.
            $this->sql("UPDATE tl_autolink SET stop = '".(time() - 3600)."' WHERE id = $k4");
            $this->refused([...$update], ['stop' => null], 3, 'denied');
            // Zukünftiger Start gilt als vorgemerkt (wird später von selbst aktiv): Muster ändern ist geprüft (Umgehungsfall 1),
            // Start verschieben oder entfernen bei unverändertem Muster nicht.
            $this->sql("UPDATE tl_autolink SET stop = '', start = '".(time() + 3600)."' WHERE id = $k4");
            $this->refused([...$update], ['tag' => 'Acli(kinder)'], 3, 'denied');
            $this->ok([...$update], ['start' => time() + 7200]);
            $this->ok([...$update], ['start' => null]);
            // Umgehungsfall 2: neu geplante Veröffentlichung (published=1, start in der Zukunft) ist geprüft, Rücknahme nicht.
            $this->sql("UPDATE tl_autolink SET published = '', start = '".(time() + 3600)."' WHERE id = $k4");
            $this->refused(['agent:record:visibility', 'tl_autolink', $k4, '--show', '--dry-run', self::ADMIN_OP], null, 3, 'denied');
            $this->refused([...$update], ['published' => true], 3, 'denied');
            // Unveröffentlicht: Muster ändern frei (erst das Veröffentlichen wird geprüft).
            $this->ok([...$update], ['tag' => 'Acli(kinder)']);
            $this->sql("UPDATE tl_autolink SET published = '1', start = '".(time() + 3600)."' WHERE id = $k4");
            $this->ok(['agent:record:visibility', 'tl_autolink', $k4, '--hide', '--dry-run', self::ADMIN_OP]);
            $this->ok([...$update], ['stop' => time() - 3600]);
            $this->sql("UPDATE tl_autolink SET start = '', stop = '' WHERE id = $k4");
            $this->sql("UPDATE tl_autolink SET start = '', published = '' WHERE id = $k4");
            $this->refused(['agent:record:visibility', 'tl_autolink', $k4, '--show', '--dry-run', self::ADMIN_OP], null, 3, 'denied');
        } finally {
            $this->sql(\sprintf('UPDATE tl_autolink SET published = %s, regex = %s, tag = %s, start = %s, stop = %s WHERE id = %s', "'$published'", "'$regex'", "'$tag'", "'$start'", "'$stop'", $k4));
        }

        $this->assertSame($sum, $this->checksum());
    }

    private function checksum(): string
    {
        return json_encode($this->sql('CHECKSUM TABLE tl_autolink, tl_maplibre_location, tl_content, tl_member, tl_opt_in, tl_version, tl_undo'), JSON_THROW_ON_ERROR);
    }

    private function contaoVersion(): string
    {
        $output = $this->exec(['ddev', 'composer', 'show', 'contao/core-bundle'], null, $exit);
        preg_match('/^versions\s*:\s*\*\s*v?(\d+\.\d+)/m', $output, $m);

        return $m[1] ?? '';
    }

    /**
     * @param list<string>              $args
     * @param array<string, mixed>|null $values
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $values = null): array
    {
        [$exit, $json] = $this->console($args, $values);
        $this->assertSame(0, $exit, json_encode($json, JSON_UNESCAPED_UNICODE));

        return $json;
    }

    /**
     * @param list<string>              $args
     * @param array<string, mixed>|null $values
     *
     * @return array<string, mixed>
     */
    private function refused(array $args, array|null $values, int $exitCode, string $code): array
    {
        [$exit, $json] = $this->console($args, $values);
        $this->assertSame([$exitCode, $code], [$exit, $json['code'] ?? null], json_encode($json, JSON_UNESCAPED_UNICODE));

        return $json;
    }
}
