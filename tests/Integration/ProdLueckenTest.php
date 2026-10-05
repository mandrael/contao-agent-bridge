<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * P1 (docs/plan-prod-luecken.md, „Nach der Planprüfung“): numero2/contao-opengraph3 (og_properties) und terminal42/
 * contao-leads an den Testdaten aus tests/live/prod-testdaten.sh (nur im dritten Instanzpaar acli-c53c/acli-c57c).
 * Nachweise an der DB-Spalte (HEX vor/nach), mit CHECKSUM TABLE und auf der Platte. Geänderte Zeilen stellt tearDown()
 * per SQL wieder her.
 *
 * Gegenproben (von Hand, je Regel): OpenGraphProperties::decode() gibt den Text zurück → Lese- und Rundlauftests rot;
 * post() ohne Katalogprüfung → testInvalidFormsAreRejected rot; openGraphPost() ohne Typwechsel-Konflikt →
 * testOgTypeChangeWithoutRowsIsAConflict rot; READ_ONLY_TABLES ohne tl_lead* → testLeadTablesAreReadOnly rot;
 * redactLeadData() ohne Wirkung → testLeadDataRedaction rot; FileUsages ohne tl_lead_data → testLeadUploadIsAUsage rot;
 * assertLeadSettings() ohne Wirkung → testLeadSettingsNeedForce rot.
 */
class ProdLueckenTest extends IntegrationTestCase
{
    // Eingaben, mit denen tests/live/prod-testdaten.sh die Datensätze im Backend gespeichert hat (wie getippt).
    private const SPECIAL = 'Ä&Ö <b>fett</b> "Zitat" \'apo\' #1 (x) = \\\\ 100%';

    private const BACKEND_INPUT = [
        'page' => [['og_locale', 'de_AT'], ['og_site_name', self::SPECIAL], ['og_description', 'Zeile eins &amp; mehr']],
        'news' => [['og_description', self::SPECIAL], ['og_article_author', 'A & B'], ['og_article_author', 'A & B']],
        'faq' => [['og_book_release_date', '2026-10-05 14:30'], ['og_book_tag', 'Tag & eins'], ['og_book_tag', 'Tag "zwei"'], ['og_book_isbn', '978-3-16-148410-0']],
    ];

    private const OG_TABLES = ['tl_page', 'tl_news', 'tl_calendar_events', 'tl_faq'];

    private const LEAD_TABLES = ['tl_lead', 'tl_lead_data', 'tl_lead_export'];

    /** @var array<string, array{string, int, string}> Schlüssel => [Tabelle, ID, Palette/Typ] */
    private array $og = [];

    /** @var array<string, list<list<string>>> */
    private array $ogState = [];

    private int $form;

    private int $lead;

    /** @var list<string> */
    private array $formState;

    /** @var list<string> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();

        if ([] === $this->sql("SHOW TABLES LIKE 'tl_lead'") || [] === $this->sql("SHOW COLUMNS FROM tl_page LIKE 'og_properties'")) {
            $this->markTestSkipped('numero2/contao-opengraph3 and terminal42/contao-leads are not installed (only acli-c53c/acli-c57c).');
        }

        $id = fn (string $query): int => (int) $this->sqlValue($query);
        $this->og = [
            'regular' => ['tl_page', $id("SELECT id FROM tl_page WHERE alias = 'og-test'"), 'regular'],
            'root' => ['tl_page', $id("SELECT id FROM tl_page WHERE dns = 'og-root.test'"), 'root'],
            'rootfallback' => ['tl_page', $id("SELECT id FROM tl_page WHERE dns = 'og-fallback.test'"), 'rootfallback'],
            'news' => ['tl_news', $id("SELECT id FROM tl_news WHERE alias = 'og-test-nachricht'"), '-'],
            'event' => ['tl_calendar_events', $id("SELECT id FROM tl_calendar_events WHERE alias = 'og-test-termin'"), '-'],
            'faq' => ['tl_faq', $id("SELECT id FROM tl_faq WHERE alias = 'og-test-frage'"), '-'],
        ];
        $this->form = $id("SELECT id FROM tl_form WHERE alias = 'leads-test'");
        $this->lead = $id("SELECT MAX(id) FROM tl_lead WHERE form_id = $this->form");

        if (\in_array(0, array_column($this->og, 1), true) || 0 === $this->lead) {
            $this->markTestSkipped('Test data missing (tests/live/prod-testdaten.sh).');
        }

        foreach ($this->og as $key => [$table, $record]) {
            $this->ogState[$key] = $this->sql("SELECT IFNULL(HEX(og_properties), 'NULL'), og_type, og_title, tstamp FROM $table WHERE id = $record");
        }

        $this->formState = $this->sql("SELECT leadEnabled, leadMain, leadPeriod, leadPurgeUploads, title, tstamp FROM tl_form WHERE id = $this->form")[0];
    }

    protected function tearDown(): void
    {
        foreach ($this->ogState as $key => [[$hex, $type, $title, $tstamp]]) {
            [$table, $record] = $this->og[$key];
            $blob = 'NULL' === $hex ? 'NULL' : "UNHEX('$hex')";
            $this->sql(\sprintf("UPDATE %s SET og_properties = %s, og_type = '%s', og_title = '%s', tstamp = %d WHERE id = %d", $table, $blob, $type, addslashes($title), (int) $tstamp, $record));
        }

        if (isset($this->formState)) {
            [$enabled, $main, $period, $purge, $title, $tstamp] = $this->formState;
            $this->sql(\sprintf("UPDATE tl_form SET leadEnabled = '%s', leadMain = %d, leadPeriod = '%s', leadPurgeUploads = '%s', title = '%s', tstamp = %d WHERE id = %d", $enabled, (int) $main, addslashes($period), $purge, addslashes($title), (int) $tstamp, $this->form));
        }

        foreach ($this->cleanup as $query) {
            $this->sql($query);
        }

        parent::tearDown();
    }

    public function testReadAsListAndRoundTripIsByteIdentical(): void
    {
        foreach ($this->og as $key => [$table, $id, $palette]) {
            $hex = $this->hex($table, $id);
            $read = $this->ok(['agent:record:get', $table, (string) $id])['record']['og_properties'];

            $this->assertIsArray($read, $key);
            $this->assertNotEmpty($read, $key);

            foreach ($read as $row) {
                $this->assertSame(['property', 'value'], array_keys($row), $key);
            }

            // Palette (regular, root, rootfallback an tl_page): die Kopiervorlage enthält das Feld in derselben Form.
            $copy = $this->ok(['agent:record:get', $table, (string) $id, '--palette', '--operator=it-admin']);
            $this->assertSame($read, $copy['record']['og_properties'] ?? null, $key);
            $this->assertNotContains('og_properties', $copy['locked_fields'], $key.' ('.$palette.')');

            $json = $this->ok(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_properties' => $read]);
            $this->assertSame([], $json['changed'], $key);
            $this->assertSame($hex, $this->hex($table, $id), $key.': blob must stay byte-identical');
        }
    }

    /**
     * Schreiben aus denselben Eingaben wie im Backend ergibt dieselben Bytes; vorher auf einen anderen Wert gesetzt, damit
     * der Vergleich nicht an einem übersprungenen Feld hängt. 5.x speichert das Datum als Zeitstempel, 4.x als Text.
     */
    public function testWritingTheBackendInputStoresTheBackendBytes(): void
    {
        foreach (['page' => 'regular', 'news' => 'news', 'faq' => 'faq'] as $input => $key) {
            [$table, $id] = $this->og[$key];
            $backend = $this->hex($table, $id);
            $rows = array_map(static fn (array $row): array => ['property' => $row[0], 'value' => $row[1]], self::BACKEND_INPUT[$input]);

            $this->ok(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_properties' => [$rows[0]]]);
            $this->assertNotSame($backend, $this->hex($table, $id), $key);

            $json = $this->ok(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_properties' => $rows]);
            $this->assertSame(['og_properties'], $json['changed'], $key);
            $this->assertSame($backend, $this->hex($table, $id), $key.': bridge and backend store the same bytes');
        }

        $date = $this->ok(['agent:record:get', 'tl_faq', (string) $this->og['faq'][1]])['record']['og_properties'][0]['value'];
        $this->assertSame($this->isV5() ? 'integer' : 'string', \gettype($date));
    }

    public function testCreateFromTheReadListMatchesTheBackendBytes(): void
    {
        foreach (['faq' => 'tl_faq', 'news' => 'tl_news'] as $key => $table) {
            $id = $this->og[$key][1];
            $source = $this->ok(['agent:record:get', $table, (string) $id])['record'];
            $pid = $this->sqlValue("SELECT pid FROM $table WHERE id = $id");
            $values = ['tl_faq' => ['question' => 'OG Kopie?', 'answer' => '<p>x</p>'], 'tl_news' => ['headline' => 'OG Kopie']][$table]
                + ['alias' => 'og-kopie-'.bin2hex(random_bytes(3)), 'author' => $source['author'], 'og_type' => $source['og_type'], 'og_properties' => $source['og_properties']];

            $new = $this->ok(['agent:record:create', $table, '--into='.$pid, '--operator=it-admin'], $values)['id'];
            $this->cleanup[] = "DELETE FROM $table WHERE id = $new";
            $this->assertSame($this->hex($table, $id), $this->hex($table, (int) $new), $key);
        }
    }

    /**
     * Grenze 4.3.10 (Contao 5.3): steht eine Datums-Property (hier og_book_release_date) im Blob, ruft das Widget beim Anzeigen
     * die in Contao 5 entfernte Funktion specialchars() auf. Das Backend-Formular des Datensatzes bricht ab, ebenso jedes
     * Bridge-Update ohne og_properties (Exit 1 internal, Transaktion zurückgerollt); mit og_properties speichert es.
     */
    public function testPartialUpdateLeavesTheBlobUnchanged(): void
    {
        foreach ($this->og as $key => [$table, $id]) {
            $hex = $this->hex($table, $id);
            $title = (string) $this->sqlValue("SELECT og_title FROM $table WHERE id = $id");

            if ('faq' === $key && !$this->isV5()) {
                [$exit, $json] = $this->console(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_title' => 'Teil '.$key]);
                $this->assertSame([1, 'internal'], [$exit, $json['code']]);
                $this->assertStringContainsString('specialchars()', $json['error']);
                $this->assertSame([$hex, $title], [$this->hex($table, $id), (string) $this->sqlValue("SELECT og_title FROM $table WHERE id = $id")]);

                continue;
            }

            $json = $this->ok(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_title' => 'Teil '.$key]);
            $this->assertSame(['og_title'], $json['changed'], $key);
            $this->assertSame($hex, $this->hex($table, $id), $key);
        }
    }

    public function testEmptyValuesClearTheField(): void
    {
        [$table, $id] = $this->og['regular'];

        foreach ([[], null] as $empty) {
            $this->ok(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_properties' => $empty]);
            $this->assertSame('NULL', $this->sqlValue("SELECT IFNULL(og_properties, 'NULL') FROM $table WHERE id = $id"));
            $this->assertNull($this->ok(['agent:record:get', $table, (string) $id])['record']['og_properties']);
            $this->sql("UPDATE $table SET og_properties = UNHEX('{$this->ogState['regular'][0][0]}') WHERE id = $id");
        }
    }

    public function testInvalidFormsAreRejectedAndTheBlobStays(): void
    {
        [$table, $id] = $this->og['regular'];
        $hex = $this->hex($table, $id);
        $raw = (string) $this->sqlValue("SELECT og_properties FROM $table WHERE id = $id");

        foreach ([
            'serialisierter Text' => $raw,
            'Objekt statt Liste' => ['property' => 'og_locale', 'value' => 'de_DE'],
            'Zeile ohne value' => [['property' => 'og_locale']],
            'Zeile mit Zusatzschlüssel' => [['property' => 'og_locale', 'value' => 'de_DE', 'lang' => 'de']],
            'unbekannte Property' => [['property' => 'og_acli_unbekannt', 'value' => 'x']],
            'Property eines anderen Typs' => [['property' => 'og_book_isbn', 'value' => '978']],
            'Wert als Liste' => [['property' => 'og_locale', 'value' => ['de_DE']]],
            'Zahl außerhalb von Datumsfeldern' => [['property' => 'og_locale', 'value' => 5]],
        ] as $case => $value) {
            $json = $this->refused(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_properties' => $value], 2);
            $this->assertSame('invalid_input', $json['code'], $case);
            $this->assertSame($hex, $this->hex($table, $id), $case);
        }
    }

    /**
     * Gespeicherte Zeilen außerhalb des neuen og_type verwirft das Backend beim nächsten Speichern (4.x und 5.x): ohne
     * og_properties in derselben Nutzlast Konflikt, Zeile unverändert; mit passenden Zeilen gespeichert.
     */
    public function testOgTypeChangeWithoutRowsIsAConflict(): void
    {
        [$table, $id] = $this->og['regular'];
        $hex = $this->hex($table, $id);

        $json = $this->refused(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_type' => 'article'], 4);
        $this->assertSame(['og_properties' => 'outside_og_type'], $json['fields']);
        $this->assertStringContainsString('og_locale, og_site_name', $json['error']);
        $this->assertSame([$hex, 'website'], $this->sql("SELECT HEX(og_properties), og_type FROM $table WHERE id = $id")[0]);

        $rows = [['property' => 'og_description', 'value' => 'Bleibt'], ['property' => 'og_article_section', 'value' => 'Neu']];
        $this->ok(['agent:record:update', $table, (string) $id, '--operator=it-admin'], ['og_type' => 'article', 'og_properties' => $rows]);
        $this->assertSame('article', $this->sqlValue("SELECT og_type FROM $table WHERE id = $id"));
        $this->assertSame($rows, $this->ok(['agent:record:get', $table, (string) $id])['record']['og_properties']);
    }

    public function testDescribeNamesTheFormatAndThePropertiesPerType(): void
    {
        $page = $this->ok(['agent:describe', 'tl_page', '--type=regular', '--operator=it-admin'])['fields']['og_properties'];
        $this->assertStringStartsWith('list of {property, value}', $page['json']);
        $this->assertArrayNotHasKey('writable', $page);
        $this->assertContains('og_locale', $page['properties']['website']);
        $this->assertContains('og_description', $page['properties']['']);

        // tl_news erlaubt nur article (allowedOpenGraphTypes).
        $news = $this->ok(['agent:describe', 'tl_news', '--type=default', '--operator=it-admin'])['fields']['og_properties'];
        $this->assertSame(['', 'article'], array_keys($news['properties']));
    }

    public function testLeadTablesAreReadOnly(): void
    {
        $data = (int) $this->sqlValue("SELECT MIN(id) FROM tl_lead_data WHERE pid = $this->lead");
        $state = fn (): array => [$this->sql('CHECKSUM TABLE '.implode(', ', self::LEAD_TABLES)), $this->sql("SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'tl\\_lead%' ORDER BY TABLE_NAME")];
        $before = $state();

        foreach (['tl_lead' => $this->lead, 'tl_lead_data' => $data, 'tl_lead_export' => 1] as $table => $id) {
            foreach ([
                'create' => [['agent:record:create', $table, ...('tl_lead' === $table ? [] : ['--into='.$this->lead])], ['value' => 'x']],
                'update' => [['agent:record:update', $table, (string) $id], ['value' => 'x']],
                'update-dry-run' => [['agent:record:update', $table, (string) $id, '--dry-run'], ['value' => 'x']],
                'visibility' => [['agent:record:visibility', $table, (string) $id, '--hide'], null],
                'move' => [['agent:record:move', $table, (string) $id, '--into=1'], null],
                'delete' => [['agent:record:delete', $table, (string) $id], null],
                'version:restore' => [['agent:version:restore', $table, (string) $id, '1'], null],
            ] as $operation => [$args, $stdin]) {
                $json = $this->refused([...$args, '--operator=it-admin'], $stdin, 3);
                $this->assertStringContainsString('read-only for agents', $json['error'], "$table $operation");
            }

            // undo: Eintrag mit Zeilen dieser Tabelle (ID, die es nicht gibt); bleibt stehen, nichts wird hergestellt.
            $undo = $this->sqlValue(\sprintf("INSERT INTO tl_undo (pid, tstamp, fromTable, data) VALUES ((SELECT id FROM tl_user WHERE username = 'agent'), UNIX_TIMESTAMP(), '%s', '%s'); SELECT LAST_INSERT_ID()", $table, addslashes(serialize([$table => [['id' => 999999, 'pid' => $this->lead, 'tstamp' => 1]]]))));
            $this->cleanup[] = "DELETE FROM tl_undo WHERE id = $undo";
            $json = $this->refused(['agent:undo', (string) $undo, '--operator=it-admin'], null, 3);
            $this->assertStringContainsString('cannot be restored by agents', $json['error'], $table);
            $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_undo WHERE id = $undo"));
        }

        $this->assertSame($before, $state());
    }

    public function testLeadDataRedaction(): void
    {
        $rows = $this->ok(['agent:record:list', 'tl_lead_data', '--where=pid='.$this->lead, '--fields=main_id,value,label', '--limit=50'])['rows'];
        $byField = [];

        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('id', $row, 'id is only read internally');
            $byField[(string) $this->sqlValue("SELECT name FROM tl_form_field WHERE id = {$row['main_id']}")] = $row;
        }

        // Passwortfeld (Name ohne „token“, Typ password) und Feld auf „token“: geschwärzt; andere Felder lesbar.
        $this->assertSame(['[redacted]', '[redacted]'], [$byField['passwort']['value'], $byField['passwort']['label']]);
        $this->assertSame('[redacted]', $byField['apiToken']['value']);
        $this->assertSame('Erika Test', $byField['name']['value']);
        $this->assertStringContainsString('pw=klartext', $byField['nachricht']['value'], 'free text stays readable (docs/grenzen.md)');
        $this->assertSame('a:2:{i:0;s:4:"mail";i:1;s:3:"tel";}', $byField['kanal']['value']);

        // Einzeln gelesen ebenso; serialisierte Werte eines Token-Feldes ganz.
        $tokenRow = (int) $this->sqlValue("SELECT id FROM tl_lead_data WHERE pid = $this->lead AND name = 'apiToken'");
        $stored = (string) $this->sqlValue("SELECT HEX(value) FROM tl_lead_data WHERE id = $tokenRow");
        $this->cleanup[] = "UPDATE tl_lead_data SET value = UNHEX('$stored') WHERE id = $tokenRow";
        $this->sql("UPDATE tl_lead_data SET value = 'a:1:{i:0;s:9:\"geheim-42\";}' WHERE id = $tokenRow");
        $record = $this->ok(['agent:record:get', 'tl_lead_data', (string) $tokenRow])['record'];
        $this->assertSame('[redacted]', $record['value']);
        $this->assertArrayNotHasKey('name', $record);

        // Filter auf value/label verrieten geschwärzte Werte.
        $json = $this->refused(['agent:record:list', 'tl_lead_data', '--where=value=geheim-42'], null, 3);
        $this->assertSame(['value' => 'hidden'], $json['fields']);

        // Bezug lesbar, Rohdaten der Einsendung (post_data) nie.
        $lead = $this->ok(['agent:record:get', 'tl_lead', (string) $this->lead])['record'];
        $this->assertSame([$this->form, $this->form, 0], [$lead['main_id'], $lead['form_id'], $lead['member_id']]);
        $this->assertArrayNotHasKey('post_data', $lead);
        $this->refused(['agent:record:list', 'tl_lead', '--fields=id,post_data'], null, 3);
    }

    public function testLeadUploadIsAUsageAndProtectedFromDeletion(): void
    {
        $data = $this->sql("SELECT id, value, label FROM tl_lead_data WHERE pid = $this->lead AND name = 'datei'")[0];
        [$row, $uuid, $path] = [(int) $data[0], $data[1], $data[2]];
        $this->assertStringStartsWith('files/leads-test/', $path);

        $usages = $this->ok(['agent:file:usages', $path, '--operator=it-admin']);
        $this->assertContains(['table' => 'tl_lead_data', 'id' => $row, 'field' => 'value', 'via' => 'direct', 'file' => $path], $usages['usages']);
        $this->assertSame($uuid, $usages['uuid']);

        $json = $this->refused(['agent:file:delete', $path, '--operator=it-admin'], null, 4);
        $this->assertSame('conflict', $json['code']);
        $this->assertSame(['tl_lead_data' => '1'], $json['fields']);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_files WHERE path = '$path'"));
        $this->exec(['ddev', 'exec', 'test', '-f', $path], null, $exit);
        $this->assertSame(0, $exit, 'file stays on disk');
    }

    public function testLeadSettingsNeedForce(): void
    {
        $id = (string) $this->form;
        $row = fn (): array => $this->sql("SELECT leadEnabled, leadMain, leadPeriod, leadPurgeUploads FROM tl_form WHERE id = $id")[0];
        $before = $row();

        foreach ([
            ['leadPeriod' => ['value' => '1', 'unit' => 'days']],
            ['leadPurgeUploads' => true],
            ['leadEnabled' => false],
        ] as $values) {
            foreach ([[], ['--dry-run']] as $dry) {
                $json = $this->refused(['agent:record:update', 'tl_form', $id, ...$dry, '--operator=it-admin'], $values, 4);
                $this->assertSame(array_fill_keys(array_keys($values), 'lead_purge'), $json['fields']);
                $this->assertSame($before, $row());
            }
        }

        // Andere Felder ohne --force; --force gilt an tl_form.
        $this->ok(['agent:record:update', 'tl_form', $id, '--operator=it-admin'], ['title' => 'Leads Test 2']);
        $versionBefore = (string) $this->sqlValue("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_form' AND pid = $id");
        $this->ok(['agent:record:update', 'tl_form', $id, '--force', '--operator=it-admin'], ['leadPeriod' => ['value' => '1', 'unit' => 'days']]);
        $this->assertEqualsCanonicalizing(['value' => '1', 'unit' => 'days'], $this->ok(['agent:record:get', 'tl_form', $id])['record']['leadPeriod']);

        // Version zurück: dieselbe Entscheidung, ohne --force Konflikt.
        $json = $this->refused(['agent:version:restore', 'tl_form', $id, $versionBefore, '--operator=it-admin'], null, 4);
        $this->assertSame(['leadPeriod' => 'lead_purge'], $json['fields']);
        $this->ok(['agent:version:restore', 'tl_form', $id, $versionBefore, '--force', '--operator=it-admin']);
        $this->assertSame($before, $row());
    }

    /**
     * Grenze: ein Formular zu löschen nimmt seine Einsendungen nicht mit (keine Kaskade, Backend gleich); sie bleiben
     * ohne Formular stehen.
     */
    public function testDeletingTheFormKeepsItsLeads(): void
    {
        $json = $this->ok(['agent:record:delete', 'tl_form', (string) $this->form, '--dry-run', '--operator=it-admin']);
        $this->assertSame(['tl_form_field'], array_keys($json['cascade']));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_form WHERE id = $this->form"));
    }

    private function hex(string $table, int $id): string
    {
        return (string) $this->sqlValue("SELECT IFNULL(HEX(og_properties), 'NULL') FROM $table WHERE id = $id");
    }

    private function isV5(): bool
    {
        return str_contains($this->exec(['ddev', 'composer', 'show', 'numero2/contao-opengraph3'], null, $exit), 'v5.');
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(0, $exit, implode(' ', $args).': '.json_encode($json, JSON_UNESCAPED_UNICODE));

        return $json;
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private function refused(array $args, mixed $stdin, int $code): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame($code, $exit, implode(' ', $args).': '.json_encode($json, JSON_UNESCAPED_UNICODE));

        return $json;
    }
}
