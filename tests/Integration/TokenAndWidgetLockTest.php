<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Phase 5 (Felder auf „token“) und 6a (Sperre für MultiColumnWizard), docs/plan-token-und-mcw.md, „Nach der
 * Planprüfung“. Test-DCA tests/live/tok-dca-tl_news.php und RSCE-Testtypen tests/live/tok-rsce/ nur während eines Tests in
 * der Instanz (danach entfernt, cache:clear); Testspalten per ALTER TABLE, nur eigene. Eigene Nachrichten (Präfix acli-tok),
 * eigene Inhaltselemente der Testtypen. Nachweise per SQL; jede Ausgabe wird als Text auf die Marker durchsucht.
 *
 * Gegenprobe (von Hand, je Weg): RecordReader::isSecretName() bzw. RecordReader::unsupportedWidget() auf false setzen,
 * dann muss jeder Test hier rot werden.
 */
class TokenAndWidgetLockTest extends IntegrationTestCase
{
    // Kommt in keiner Ausgabe vor: gespeicherte Werte enthalten SECRET, Standardwerte der Konfiguration MARKER.
    private const NEEDLES = ['SECRET', 'MARKER'];

    private string $marker;

    private bool $dca = false;

    private bool $templates = false;

    /** @var array<string, array{string, string}> vom Test angelegte Spalten, die noch existieren */
    private array $columns = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = 'acli-tok-'.bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        $ids = array_merge(...$this->sql("SELECT id FROM tl_news WHERE headline LIKE '{$this->marker}%'") ?: [[]]);

        if ([] !== $ids) {
            $list = implode(',', $ids);
            $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_news' AND pid IN ($list)");
            $this->sql("DELETE FROM tl_news WHERE id IN ($list)");
        }

        if ($this->templates) {
            $elements = array_merge(...$this->sql("SELECT id FROM tl_content WHERE type IN ('rsce_acli_mcw', 'rsce_acli_token')") ?: [[]]);

            if ([] !== $elements) {
                $list = implode(',', $elements);
                $this->sql("DELETE FROM tl_version WHERE fromTable = 'tl_content' AND pid IN ($list)");
                $this->sql("DELETE FROM tl_content WHERE id IN ($list)");
            }
        }

        // Auch nach einem Abbruch mitten im Test (gelöschte Nachricht im Undo, Versionen).
        $this->sql("DELETE FROM tl_undo WHERE data LIKE '%{$this->marker}%'");
        $this->sql("DELETE FROM tl_version WHERE data LIKE '%{$this->marker}%'");

        foreach ($this->columns as [$table, $column]) {
            $this->sql("ALTER TABLE $table DROP COLUMN $column");
        }

        if ($this->dca) {
            unlink($this->dir().'/contao/dca/tl_news.php');
            rmdir($this->dir().'/contao/dca');
            rmdir($this->dir().'/contao');
        }

        if ($this->templates) {
            foreach ($this->templateFiles() as $file) {
                unlink($this->dir().'/templates/'.$file);
            }
        }

        if ($this->dca || $this->templates) {
            $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        }

        parent::tearDown();
    }

    /**
     * get, list, --palette, describe zeigen weder den gespeicherten Wert noch den DCA-Standardwert; Schreiben (update,
     * create, Probelauf) Exit 3 ohne Wirkung (auch kein verbrauchter AUTO_INCREMENT); das Kontrollfeld bleibt schreibbar.
     */
    public function testTokenFieldIsNeverReadNorWritten(): void
    {
        $this->install();
        $id = $this->news();
        // create setzt den DCA-Standardwert wie das Backend (erlaubt), danach ein eigener Wert per SQL.
        $this->assertSame('acli-tok-default-MARKER', $this->sqlValue("SELECT acliSecretTOKEN FROM tl_news WHERE id = $id"));
        $this->sql("UPDATE tl_news SET acliSecretTOKEN = '{$this->marker}-SECRET', acli_plain = 'plain' WHERE id = $id");

        $get = $this->ok(['agent:record:get', 'tl_news', (string) $id]);
        $this->assertArrayNotHasKey('acliSecretTOKEN', $get['record']);
        $this->assertSame('plain', $get['record']['acli_plain']);
        $this->assertClean($get, 'record:get');

        $list = $this->ok(['agent:record:list', 'tl_news', '--where=id='.$id, '--fields=id,headline,acli_plain']);
        $this->assertSame(1, $list['count']);
        $this->assertClean($list, 'record:list');

        // Auch als Spalte oder Filter nicht (sonst ließe sich der Wert erraten); Name ohne Rücksicht auf Großschreibung.
        foreach (['--fields=id,acliSecretTOKEN', '--where=acliSecretTOKEN='.$this->marker.'-SECRET'] as $option) {
            $json = $this->refused(['agent:record:list', 'tl_news', $option], 'denied');
            $this->assertSame(['acliSecretTOKEN' => 'hidden'], $json['fields'], $option);
        }

        // Die Kopie-Nutzlast nennt das Feld weder in record noch in den Verlust-Hinweisen.
        $palette = $this->ok(['agent:record:get', 'tl_news', (string) $id, '--palette', '--operator=it-admin']);
        $this->assertArrayNotHasKey('acliSecretTOKEN', $palette['record']);
        $this->assertArrayHasKey('acli_plain', $palette['record']);
        $this->assertNotContains('acliSecretTOKEN', [...$palette['not_in_payload'], ...$palette['not_in_payload_empty'], ...$palette['locked_fields']]);
        $this->assertClean($palette, '--palette');

        // describe: Feld der Palette, nicht schreibbar, ohne Standardwert.
        $describe = $this->ok(['agent:describe', 'tl_news', '--type=default', '--operator=it-admin']);
        $field = $describe['fields']['acliSecretTOKEN'] ?? null;
        $this->assertIsArray($field, 'Test field must be in the palette');
        $this->assertSame([false, 'secret'], [$field['writable'] ?? null, $field['reason'] ?? null]);
        $this->assertArrayNotHasKey('default', $field);
        $this->assertArrayNotHasKey('writable', $describe['fields']['acli_plain']);
        $this->assertClean($describe, 'describe');

        // Schreiben: Exit 3, nichts geändert, auch kein INSERT beim Anlegen.
        $state = $this->state($id);
        $increment = $this->autoIncrement('tl_news');

        foreach ([[], ['--dry-run']] as $flags) {
            $json = $this->refused(['agent:record:update', 'tl_news', (string) $id, '--operator=it-admin', ...$flags], 'denied', ['acli_plain' => 'neu', 'acliSecretTOKEN' => 'neu']);
            $this->assertSame(['acliSecretTOKEN' => 'secret'], $json['fields']);
            $this->assertClean($json, 'update '.implode(' ', $flags));
            $this->assertSame($state, $this->state($id));

            $json = $this->refused(['agent:record:create', 'tl_news', '--into='.$this->archive(), '--operator=it-admin', ...$flags], 'denied', ['headline' => $this->marker.'-neu', 'acliSecretTOKEN' => 'neu']);
            $this->assertSame(['acliSecretTOKEN' => 'secret'], $json['fields']);
            $this->assertSame($increment, $this->autoIncrement('tl_news'), 'No INSERT '.implode(' ', $flags));
        }

        // Unbekannte Spalte mit Token-Namen: ebenso secret (die Regel braucht keine DCA).
        $this->assertSame(['acliNoSuchToken' => 'secret'], $this->refused(['agent:record:update', 'tl_news', (string) $id, '--operator=it-admin'], 'denied', ['acliNoSuchToken' => 'x'])['fields']);

        // Kontrollfeld daneben: schreibbar, Antwort ohne Token.
        $json = $this->ok(['agent:record:update', 'tl_news', (string) $id, '--operator=it-admin'], ['acli_plain' => 'geändert']);
        $this->assertSame(['acli_plain'], $json['changed']);
        $this->assertClean($json, 'update acli_plain');
        $this->assertSame(['geändert', $this->marker.'-SECRET'], $this->sql("SELECT acli_plain, acliSecretTOKEN FROM tl_news WHERE id = $id")[0]);
    }

    /**
     * version:restore und undo stellen Tokenwerte roh her (wie das Backend); die Antworten nennen das Feld nur als Namen.
     * Eine Unique-Verletzung beim Undo meldet nur den Index, nicht den Datenbanktext mit dem Wert.
     */
    public function testRestoreAndUndoNameTokensOnlyAndHideDuplicateValues(): void
    {
        $this->install();
        $this->addColumn('tl_news', 'acli_uniqtoken', 'varchar(64) NULL DEFAULT NULL, ADD UNIQUE KEY acli_uniqtoken (acli_uniqtoken)');
        $id = $this->news();

        $this->sql("UPDATE tl_news SET acliSecretTOKEN = '{$this->marker}-SECRET-v' WHERE id = $id");
        $version = (int) $this->ok(['agent:record:update', 'tl_news', (string) $id, '--operator=it-admin'], ['acli_plain' => 'v'])['version'];
        $this->sql("UPDATE tl_news SET acliSecretTOKEN = '{$this->marker}-SECRET-jetzt' WHERE id = $id");

        foreach ([['--dry-run'], []] as $flags) {
            $json = $this->ok(['agent:version:restore', 'tl_news', (string) $id, (string) $version, '--operator=it-admin', ...$flags]);
            $this->assertClean($json, 'version:restore '.implode(' ', $flags));
        }

        $this->assertContains('acliSecretTOKEN', $json['changed']);
        $this->assertArrayNotHasKey('acliSecretTOKEN', $json['values']);
        $this->assertSame($this->marker.'-SECRET-v', $this->sqlValue("SELECT acliSecretTOKEN FROM tl_news WHERE id = $id"), 'Restored raw like the backend');

        // Undo mit einem inzwischen vergebenen Unique-Wert.
        $this->sql("UPDATE tl_news SET acli_uniqtoken = '{$this->marker}-SECRET-dup' WHERE id = $id");
        $delete = $this->ok(['agent:record:delete', 'tl_news', (string) $id, '--operator=it-admin']);
        $this->assertClean($delete, 'delete');
        $other = $this->news('-b');
        $this->sql("UPDATE tl_news SET acli_uniqtoken = '{$this->marker}-SECRET-dup' WHERE id = $other");

        $json = $this->refused(['agent:undo', (string) $delete['undo_id'], '--operator=it-admin'], 'conflict');
        $this->assertClean($json, 'undo conflict');
        $this->assertStringContainsString('acli_uniqtoken', json_encode($json['fields'], JSON_THROW_ON_ERROR), 'Index named');
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_news WHERE id = $id"));

        $this->sql("UPDATE tl_news SET acli_uniqtoken = NULL WHERE id = $other");
        $json = $this->ok(['agent:undo', (string) $delete['undo_id'], '--operator=it-admin']);
        $this->assertClean($json, 'undo');
        $this->assertSame([$this->marker.'-SECRET-v', $this->marker.'-SECRET-dup'], $this->sql("SELECT acliSecretTOKEN, acli_uniqtoken FROM tl_news WHERE id = $id")[0]);
    }

    /**
     * file:usages nennt ein Token-Dateifeld nicht (weder Zeile noch Anzahl); der Löschschutz zählt es weiter.
     */
    public function testFileUsagesHideTokenFieldsButDeleteProtectionCountsThem(): void
    {
        $file = 'files/acli-test/g/test.png';
        $uuid = $this->sqlValue("SELECT HEX(uuid) FROM tl_files WHERE path = '$file'");

        if (null === $uuid) {
            $this->markTestSkipped($file.' is missing (files/acli-test of the M8 tests).');
        }

        $this->install();
        $id = $this->news();
        $usages = $this->ok(['agent:file:usages', $file, '--operator=it-admin']);
        $protection = $this->deleteCount($file);

        $this->sql("UPDATE tl_news SET acliAssetToken = UNHEX('$uuid') WHERE id = $id");

        $after = $this->ok(['agent:file:usages', $file, '--operator=it-admin']);
        $this->assertSame([$usages['usages'], $usages['counts']], [$after['usages'], $after['counts']]);
        $this->assertStringNotContainsString('acliAssetToken', json_encode($after, JSON_THROW_ON_ERROR));
        $this->assertSame($protection + 1, $this->deleteCount($file), 'Delete protection still counts the reference');
        $this->assertNotNull($this->sqlValue("SELECT id FROM tl_files WHERE path = '$file'"));
    }

    /**
     * Ein Token-Schlüssel in form_data (Anmeldung) erscheint in record:get, record:list und booking:list nur als [redacted].
     */
    public function testFormDataTokenKeysAreRedacted(): void
    {
        $event = (int) $this->sqlValue("SELECT id FROM tl_calendar_events WHERE alias = 'booking-test-b'");

        if (0 === $event) {
            $this->markTestSkipped('Booking test data missing (tests/live/booking-testdaten.sh).');
        }

        $id = (int) $this->sqlValue("SELECT id FROM tl_event_registration WHERE pid = $event ORDER BY id LIMIT 1");
        $original = (string) $this->sqlValue("SELECT HEX(form_data) FROM tl_event_registration WHERE id = $id");
        $data = json_decode((string) hex2bin($original), true) + ['bookingToken' => $this->marker.'-SECRET-1', 'extra' => ['cancelTOKEN' => $this->marker.'-SECRET-2']];
        $this->sql("UPDATE tl_event_registration SET form_data = UNHEX('".bin2hex(json_encode($data, JSON_THROW_ON_ERROR))."') WHERE id = $id");

        try {
            foreach ([
                ['agent:record:get', 'tl_event_registration', (string) $id],
                ['agent:record:list', 'tl_event_registration', '--where=pid='.$event, '--fields=id,form_data'],
                ['agent:booking:list', (string) $event, '--with-data'],
            ] as $args) {
                $json = $this->ok($args);
                $this->assertClean($json, $args[0]);
                // record:get/list liefern form_data als JSON-Text, booking:list als Objekt: ohne Escapes vergleichen.
                $this->assertStringContainsString('"bookingToken":"[redacted]"', str_replace('\\', '', json_encode($json, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), $args[0]);
            }
        } finally {
            $this->sql("UPDATE tl_event_registration SET form_data = UNHEX('$original') WHERE id = $id");
        }
    }

    /**
     * MCW-Feld: update, create, Probelauf Exit 3 ohne Wirkung; --palette nennt es in locked_fields statt in der Nutzlast,
     * die Kopie damit gelingt; describe meldet unsupported_widget; get liefert den Blob unverändert als Text; undo und
     * version:restore stellen ihn byte-gleich her.
     */
    public function testMultiColumnWizardFieldIsLocked(): void
    {
        $this->install();
        $id = $this->news();
        // create setzt den DCA-Standardwert wie das Backend (erlaubt).
        $this->assertSame(serialize([['dateFrom' => 'acli-mcw-default']]), $this->sqlValue("SELECT acli_mcw FROM tl_news WHERE id = $id"));
        $blob = serialize([['dateFrom' => '04.10.2026'], ['dateFrom' => '05.10.2026']]);
        $this->sql("UPDATE tl_news SET acli_mcw = UNHEX('".bin2hex($blob)."') WHERE id = $id");

        // Lesen wie heute: der Blob als Text (Dekodierung erst mit 6b).
        $this->assertSame($blob, $this->ok(['agent:record:get', 'tl_news', (string) $id])['record']['acli_mcw']);

        $describe = $this->ok(['agent:describe', 'tl_news', '--type=default', '--operator=it-admin']);
        $this->assertSame([false, 'unsupported_widget'], [$describe['fields']['acli_mcw']['writable'] ?? null, $describe['fields']['acli_mcw']['reason'] ?? null]);

        $state = $this->state($id);
        $increment = $this->autoIncrement('tl_news');

        foreach ([[], ['--dry-run']] as $flags) {
            foreach ([[['dateFrom' => '06.10.2026']], '', null] as $value) {
                $json = $this->refused(['agent:record:update', 'tl_news', (string) $id, '--operator=it-admin', ...$flags], 'denied', ['acli_plain' => 'neu', 'acli_mcw' => $value]);
                $this->assertSame(['acli_mcw' => 'unsupported_widget'], $json['fields']);
                $this->assertSame($state, $this->state($id), 'update '.implode(' ', $flags));
            }

            $json = $this->refused(['agent:record:create', 'tl_news', '--into='.$this->archive(), '--operator=it-admin', ...$flags], 'denied', ['headline' => $this->marker.'-neu', 'acli_mcw' => [['dateFrom' => '06.10.2026']]]);
            $this->assertSame(['acli_mcw' => 'unsupported_widget'], $json['fields']);
            $this->assertSame($increment, $this->autoIncrement('tl_news'), 'No INSERT '.implode(' ', $flags));
        }

        // Kopie über --palette: das Feld steht in locked_fields, nicht in der Nutzlast und nicht in not_in_payload.
        $palette = $this->ok(['agent:record:get', 'tl_news', (string) $id, '--palette', '--operator=it-admin']);
        $this->assertSame(['acli_mcw'], $palette['locked_fields']);
        $this->assertArrayNotHasKey('acli_mcw', $palette['record']);
        $this->assertNotContains('acli_mcw', [...$palette['not_in_payload'], ...$palette['not_in_payload_empty']]);
        $copy = array_diff_key($palette['record'], ['alias' => true]);
        $copy['headline'] = $this->marker.'-kopie';
        $created = $this->ok(['agent:record:create', 'tl_news', '--into='.$this->archive(), '--operator=it-admin'], $copy);
        // Die Kopie bekommt den Standardwert, nicht den Wert der Quelle (den Verlust zeigt locked_fields).
        $this->assertSame(serialize([['dateFrom' => 'acli-mcw-default']]), $this->sqlValue('SELECT acli_mcw FROM tl_news WHERE id = '.(int) $created['id']));

        // Andere Felder bleiben schreibbar, der Blob unberührt.
        $this->ok(['agent:record:update', 'tl_news', (string) $id, '--operator=it-admin'], ['acli_plain' => 'anders']);
        $this->ok(['agent:record:visibility', 'tl_news', (string) $id, '--hide', '--operator=it-admin']);
        $hex = strtoupper(bin2hex($blob));
        $this->assertSame($hex, $this->sqlValue("SELECT HEX(acli_mcw) FROM tl_news WHERE id = $id"));
        $version = (int) $this->sqlValue("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id");

        // undo und version:restore schreiben roh (erlaubt) und stellen den Blob byte-gleich her.
        $undo = (string) $this->ok(['agent:record:delete', 'tl_news', (string) $id, '--operator=it-admin'])['undo_id'];
        $this->ok(['agent:undo', $undo, '--operator=it-admin']);
        $this->assertSame($hex, $this->sqlValue("SELECT HEX(acli_mcw) FROM tl_news WHERE id = $id"), 'undo');

        $this->sql("UPDATE tl_news SET acli_mcw = NULL WHERE id = $id");
        $this->ok(['agent:version:restore', 'tl_news', (string) $id, (string) $version, '--operator=it-admin']);
        $this->assertSame($hex, $this->sqlValue("SELECT HEX(acli_mcw) FROM tl_news WHERE id = $id"), 'version:restore');
    }

    /**
     * RSCE: ein Typ mit mehrspaltigem Unterfeld (verschachtelt in einer Liste) sperrt rsce_data (update, auch mit leerer
     * Liste, und jedes Anlegen des Typs); andere Felder bleiben schreibbar. Token-Unterfelder: beim Lesen [redacted],
     * Schreiben Exit 3, der gespeicherte Wert bleibt beim Ändern anderer Unterfelder erhalten; describe ohne Standardwert.
     */
    public function testCustomElementLocks(): void
    {
        if ('0' === $this->sqlValue("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tl_content' AND COLUMN_NAME = 'rsce_data'")) {
            $this->markTestSkipped('RockSolid Custom Elements is not installed (snapshot acli-c5x-rsce).');
        }

        $article = (int) $this->sqlValue("SELECT a.id FROM tl_page p JOIN tl_article a ON a.pid = p.id WHERE p.alias = 'rsce-test' ORDER BY a.id LIMIT 1");

        if (0 === $article) {
            $this->markTestSkipped('Article of page rsce-test is missing (tests/live/rsce-backend/aufbauen.sh).');
        }

        $this->installTemplates();
        $increment = $this->autoIncrement('tl_content');

        // MCW im Typ: describe, Anlegen, rsce_data schreiben → Exit 3; Sichtbarkeit bleibt möglich, rsce_data byte-gleich.
        $describe = $this->ok(['agent:describe', 'tl_content', '--type=rsce_acli_mcw', '--operator=it-admin']);
        $this->assertSame([false, 'unsupported_widget'], [$describe['fields']['rsce_data']['writable'] ?? null, $describe['fields']['rsce_data']['reason'] ?? null]);

        foreach ([['titel' => 'x'], []] as $data) {
            $json = $this->refused(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], 'denied', ['type' => 'rsce_acli_mcw'] + ([] === $data ? [] : ['rsce_data' => $data]));
            $this->assertSame(['rsce_data' => 'unsupported_widget'], $json['fields']);
        }

        $this->assertSame($increment, $this->autoIncrement('tl_content'), 'No INSERT');

        foreach (['{"titel":"t","eintraege":[{"termine":"a:1:{i:0;a:1:{s:8:\"dateFrom\";s:10:\"04.10.2026\";}}"}]}', '{"titel":"t","eintraege":[]}'] as $stored) {
            $element = $this->element('rsce_acli_mcw', $stored, $article);
            $before = $this->sql("SELECT HEX(rsce_data), tstamp, invisible FROM tl_content WHERE id = $element");

            foreach ([[], ['--dry-run']] as $flags) {
                $json = $this->refused(['agent:record:update', 'tl_content', (string) $element, '--operator=it-admin', ...$flags], 'denied', ['rsce_data' => ['titel' => 'neu']]);
                $this->assertSame(['rsce_data' => 'unsupported_widget'], $json['fields']);
                $this->assertSame($before, $this->sql("SELECT HEX(rsce_data), tstamp, invisible FROM tl_content WHERE id = $element"));
            }

            $this->ok(['agent:record:visibility', 'tl_content', (string) $element, '--hide', '--operator=it-admin']);
            $this->assertSame($before[0][0], $this->sqlValue("SELECT HEX(rsce_data) FROM tl_content WHERE id = $element"));
        }

        // Token-Unterfeld.
        $element = $this->element('rsce_acli_token', '{"titel":"t","apiToken":"'.$this->marker.'-SECRET"}', $article);
        $get = $this->ok(['agent:record:get', 'tl_content', (string) $element]);
        $this->assertSame(['titel' => 't', 'apiToken' => '[redacted]'], $get['record']['rsce_data']);
        $this->assertClean($get, 'record:get rsce');
        $this->assertClean($this->ok(['agent:record:list', 'tl_content', '--where=id='.$element, '--fields=id,rsce_data']), 'record:list rsce');

        $describe = $this->ok(['agent:describe', 'tl_content', '--type=rsce_acli_token', '--operator=it-admin']);
        $this->assertSame([false, 'secret'], [$describe['fields']['rsce_data']['schema']['apiToken']['writable'] ?? null, $describe['fields']['rsce_data']['schema']['apiToken']['reason'] ?? null]);
        $this->assertArrayNotHasKey('default', $describe['fields']['rsce_data']['schema']['apiToken']);
        $this->assertClean($describe, 'describe rsce');

        $stored = $this->sqlValue("SELECT HEX(rsce_data) FROM tl_content WHERE id = $element");

        foreach ([['apiToken' => 'neu'], ['titel' => 'neu', 'apiToken' => '[redacted]']] as $data) {
            $json = $this->refused(['agent:record:update', 'tl_content', (string) $element, '--operator=it-admin'], 'denied', ['rsce_data' => $data]);
            $this->assertSame(['rsce_data.apiToken' => 'secret'], $json['fields']);
            $this->assertSame($stored, $this->sqlValue("SELECT HEX(rsce_data) FROM tl_content WHERE id = $element"));
        }

        $increment = $this->autoIncrement('tl_content');
        $this->refused(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], 'denied', ['type' => 'rsce_acli_token', 'rsce_data' => ['apiToken' => 'neu']]);
        $this->assertSame($increment, $this->autoIncrement('tl_content'), 'No INSERT');

        // Anderes Unterfeld ändern: der gespeicherte Token bleibt (RSCE postet ihn mit), die Antwort zeigt ihn nicht.
        $json = $this->ok(['agent:record:update', 'tl_content', (string) $element, '--operator=it-admin'], ['rsce_data' => ['titel' => 'neu']]);
        $this->assertClean($json, 'update rsce');
        $this->assertSame(['titel' => 'neu', 'apiToken' => $this->marker.'-SECRET'], json_decode((string) $this->sqlValue("SELECT rsce_data FROM tl_content WHERE id = $element"), true));

        // Anlegen ohne Token: RSCE setzt den Standardwert wie das Backend; die Antwort zeigt ihn nicht.
        $json = $this->ok(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => 'rsce_acli_token', 'rsce_data' => ['titel' => 'neu']]);
        $this->assertClean($json, 'create rsce');
    }

    /**
     * @param array<string, mixed> $json
     */
    private function assertClean(array $json, string $context): void
    {
        $text = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        foreach (self::NEEDLES as $needle) {
            $this->assertStringNotContainsString($needle, $text, $context);
        }
    }

    private function install(): void
    {
        $this->addColumn('tl_news', 'acliSecretTOKEN', "varchar(64) NOT NULL DEFAULT ''");
        $this->addColumn('tl_news', 'acli_plain', "varchar(64) NOT NULL DEFAULT ''");
        $this->addColumn('tl_news', 'acli_mcw', 'blob NULL');
        $this->addColumn('tl_news', 'acliAssetToken', 'binary(16) NULL');

        $file = $this->dir().'/contao/dca/tl_news.php';
        $this->assertDirectoryDoesNotExist($this->dir().'/contao');
        mkdir(\dirname($file), 0755, true);
        $this->dca = true;
        copy(\dirname(__DIR__).'/live/tok-dca-tl_news.php', $file);
        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }

    private function installTemplates(): void
    {
        foreach ($this->templateFiles() as $file) {
            $this->assertFileDoesNotExist($this->dir().'/templates/'.$file);
        }

        $this->templates = true;

        foreach ($this->templateFiles() as $file) {
            copy(\dirname(__DIR__).'/live/tok-rsce/'.$file, $this->dir().'/templates/'.$file);
        }

        $this->exec(['ddev', 'exec', 'contao-console', 'cache:clear'], null, $exit);
        $this->assertSame(0, $exit, 'cache:clear');
    }

    /**
     * @return list<string>
     */
    private function templateFiles(): array
    {
        return ['rsce_acli_mcw.html5', 'rsce_acli_mcw_config.php', 'rsce_acli_token.html5', 'rsce_acli_token_config.php'];
    }

    private function addColumn(string $table, string $column, string $definition): void
    {
        $this->assertNull($this->sqlValue("SHOW COLUMNS FROM $table LIKE '$column'"), "$table.$column must not exist before the test");
        $this->sql("ALTER TABLE $table ADD $column $definition");
        $this->columns["$table.$column"] = [$table, $column];
    }

    private function element(string $type, string $data, int $article): int
    {
        $this->sql("INSERT INTO tl_content (pid, ptable, type, sorting, tstamp, rsce_data) VALUES ($article, 'tl_article', '$type', 999999, UNIX_TIMESTAMP(), UNHEX('".bin2hex($data)."'))");

        return (int) $this->sqlValue("SELECT MAX(id) FROM tl_content WHERE type = '$type' AND pid = $article");
    }

    private function archive(): string
    {
        return (string) $this->sqlValue('SELECT id FROM tl_news_archive ORDER BY id LIMIT 1');
    }

    private function news(string $suffix = ''): int
    {
        return $this->ok(['agent:record:create', 'tl_news', '--into='.$this->archive(), '--operator=it-admin'], ['headline' => $this->marker.$suffix])['id'];
    }

    private function autoIncrement(string $table): string|null
    {
        return $this->sqlValue("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'");
    }

    /**
     * Zahl der Verweise, die file:delete im Probelauf meldet (0 = frei).
     */
    private function deleteCount(string $file): int
    {
        [$exit, $json] = $this->console(['agent:file:delete', $file, '--dry-run', '--operator=it-admin']);

        if (0 === $exit) {
            return 0;
        }

        $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
        $this->assertMatchesRegularExpression('/used by (\d+) reference/', $json['error']);
        preg_match('/used by (\d+) reference/', $json['error'], $match);

        return (int) $match[1];
    }

    /**
     * @return list<list<string>>
     */
    private function state(int $id): array
    {
        return $this->sql("SELECT (SELECT MD5(CONCAT_WS('|', headline, acliSecretTOKEN, acli_plain, HEX(acli_mcw), tstamp)) FROM tl_news WHERE id = $id), (SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_news' AND pid = $id)");
    }

    /**
     * @param list<string>              $args
     * @param array<string, mixed>|null $stdin
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(0, $exit, json_encode($json, JSON_THROW_ON_ERROR));

        return $json;
    }

    /**
     * @param list<string>              $args
     * @param array<string, mixed>|null $stdin
     *
     * @return array<string, mixed>
     */
    private function refused(array $args, string $code, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(['conflict' => 4, 'invalid_input' => 2, 'denied' => 3][$code], $exit, json_encode($json, JSON_THROW_ON_ERROR));
        $this->assertSame($code, $json['code']);

        return $json;
    }

    private function dir(): string
    {
        return (string) getenv('ACLI_DDEV');
    }
}
