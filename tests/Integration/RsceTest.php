<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * RockSolid Custom Elements: R0 (Sperre, andere Wege lassen rsce_data unberührt) und R1 (Lesen als Objekt, Schreiben mit
 * Zusammenführen). Braucht RSCE 2.5.1 und die im Backend gespeicherten Testelemente (Snapshot acli-c5x-rsce2 mit den
 * Begleitpaketen, Vorlagen tests/live/rsce-templates/). rsce_data wird byte-genau per SQL gegen die Backend-Referenz verglichen.
 */
class RsceTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ('0' === $this->sqlValue("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tl_content' AND COLUMN_NAME = 'rsce_data'")) {
            $this->markTestSkipped('RockSolid Custom Elements is not installed (snapshot acli-c5x-rsce).');
        }
    }

    public function testOtherWritesKeepRsceDataByteIdentical(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_simple');
        $data = $this->data('tl_content', $id);
        $this->assertSame($this->reference('rsce_acli_simple'), $data, 'Snapshot must hold the backend reference');

        // Ausgangsversion merken (aktive Version, nicht „letzte − 1“: frühere Läufe hinterlassen Versionen).
        $initial = (int) $this->sqlValue("SELECT version FROM tl_version WHERE fromTable = 'tl_content' AND pid = $id AND active = 1");
        $this->assertGreaterThan(0, $initial);

        // Feld aus der Palette (standardFields: cssID).
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['cssID' => ['acli-simple', 'r0-test']]);
        $this->assertSame([0, ['cssID']], [$exit, $json['changed'] ?? null], json_encode($json));
        $this->assertSame($data, $this->data('tl_content', $id));
        $version = $json['version'];

        foreach ([['agent:record:update', ['invisible' => true]], ['agent:record:visibility', '--show']] as [$command, $arg]) {
            [$exit, $json] = \is_array($arg)
                ? $this->console([$command, 'tl_content', (string) $id, '--operator=it-admin'], $arg)
                : $this->console([$command, 'tl_content', (string) $id, $arg, '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($data, $this->data('tl_content', $id), $command);
        }

        // Verschieben an das andere Ende des Artikels und zurück an die alte Stelle.
        $siblings = array_map('intval', array_column($this->sql("SELECT id FROM tl_content WHERE ptable = 'tl_article' AND pid = (SELECT pid FROM tl_content WHERE id = $id) ORDER BY sorting"), 0));
        $pos = array_search($id, $siblings, true);
        $away = $pos > 0 ? '--before='.$siblings[0] : '--after='.end($siblings);
        $back = $pos > 0 ? '--after='.$siblings[$pos - 1] : '--before='.$siblings[1];

        foreach ([$away, $back] as $position) {
            [$exit, $json] = $this->console(['agent:record:move', 'tl_content', (string) $id, $position, '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
        }

        $this->assertSame($siblings, array_map('intval', array_column($this->sql("SELECT id FROM tl_content WHERE ptable = 'tl_article' AND pid = (SELECT pid FROM tl_content WHERE id = $id) ORDER BY sorting"), 0)));
        $this->assertSame($data, $this->data('tl_content', $id), 'move');

        // Rettungsweg: verlorenes rsce_data (wie früher nach update mit rsce_data) kommt über version:restore zurück.
        $this->sql("UPDATE tl_content SET rsce_data = '{}' WHERE id = $id");
        [$exit, $json] = $this->console(['agent:version:restore', 'tl_content', (string) $id, (string) $version, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($data, $this->data('tl_content', $id), 'version:restore');

        // Ausgangsstand (aktive Version vor dem cssID-Update) wiederherstellen.
        [$exit] = $this->console(['agent:version:restore', 'tl_content', (string) $id, (string) $initial, '--operator=it-admin']);
        $this->assertSame(0, $exit);
        $this->assertNotSame('r0-test', unserialize($this->sqlValue("SELECT cssID FROM tl_content WHERE id = $id"))[1] ?? null);
        $this->assertSame($data, $this->data('tl_content', $id));
    }

    public function testDeleteUndoAndModuleKeepRsceData(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_list');
        $data = $this->data('tl_content', $id);
        $this->assertSame($this->reference('rsce_acli_list'), $data);

        [$exit, $json] = $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        [$exit, $json] = $this->console(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($data, $this->data('tl_content', $id), 'undo');

        $module = $this->element('tl_module', 'rsce_acli_modul');
        $data = $this->data('tl_module', $module);
        $this->assertSame($this->reference('rsce_acli_modul'), $data);
        $name = $this->sqlValue("SELECT name FROM tl_module WHERE id = $module");

        foreach (['ACLI R0 '.bin2hex(random_bytes(3)), $name] as $value) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_module', (string) $module, '--operator=it-admin'], ['name' => $value]);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame($data, $this->data('tl_module', $module));
        }

        $this->assertSame($name, $this->sqlValue("SELECT name FROM tl_module WHERE id = $module"));
    }

    /**
     * Alle sechs Testtypen: Snapshot gleich der Backend-Referenz, Aus- und Einblenden lässt rsce_data byte-gleich.
     */
    public function testAllTypesMatchReferenceAndSurviveVisibility(): void
    {
        foreach (array_keys($this->references()) as $type) {
            $table = 'rsce_acli_modul' === $type ? 'tl_module' : 'tl_content';
            $id = $this->element($table, $type);
            $this->assertSame($this->reference($type), $this->data($table, $id), $type);

            if ('tl_content' !== $table) {
                continue; // tl_module hat kein Umschaltfeld; Modul-name prüft testDeleteUndoAndModuleKeepRsceData.
            }

            foreach (['--hide', '--show'] as $option) {
                [$exit, $json] = $this->console(['agent:record:visibility', $table, (string) $id, $option, '--operator=it-admin']);
                $this->assertSame([0, ['invisible']], [$exit, $json['changed'] ?? null], $type.' '.json_encode($json));
                $this->assertSame($this->reference($type), $this->data($table, $id), $type.' '.$option);
            }
        }
    }

    /**
     * rsce_data NULL (Element nie mit RSCE gespeichert): RSCEs onsubmit_callback schreibt bei jedem Speichern das leere
     * Gerüst, wie im Backend. Kein Verlust (es gab keine Daten); die Antwort nennt rsce_data unter changed.
     */
    public function testNullRsceDataGetsEmptySkeletonLikeTheBackend(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_list');
        $this->sql("UPDATE tl_content SET rsce_data = NULL WHERE id = $id");

        try {
            [$exit, $json] = $this->console(['agent:record:visibility', 'tl_content', (string) $id, '--hide', '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertContains('rsce_data', $json['changed']);
            $this->assertSame(strtoupper(bin2hex('{"eintraege":[]}')), $this->data('tl_content', $id));
        } finally {
            $this->sql("UPDATE tl_content SET rsce_data = UNHEX('".$this->reference('rsce_acli_list')."'), invisible = 0 WHERE id = $id");
        }
    }

    public function testRsceDataAndTypeChangesAreRefused(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_simple');
        $module = $this->element('tl_module', 'rsce_acli_modul');
        $text = (int) $this->sqlValue("SELECT id FROM tl_content WHERE type = 'text' AND ptable = 'tl_article' ORDER BY id LIMIT 1");
        $formField = (int) $this->sqlValue('SELECT id FROM tl_form_field ORDER BY id LIMIT 1');
        $article = (int) $this->sqlValue("SELECT pid FROM tl_content WHERE id = $id");
        $state = $this->state([$id, $text], $module, $formField);

        $cases = [
            [['agent:record:update', 'tl_content', (string) $id], ['rsce_data' => $this->data('tl_content', $id)]],
            [['agent:record:update', 'tl_content', (string) $id, '--dry-run'], ['rsce_data' => '{}']],
            [['agent:record:update', 'tl_content', (string) $id], ['rsce_field_titel' => 'x']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => 'rsce_acli_list']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => 'text', 'text' => '<p>x</p>']],
            [['agent:record:update', 'tl_content', (string) $text], ['type' => 'rsce_acli_simple']],
            // R1: Anlegen nur für Typen mit Konfiguration; rohes rsce_data (Text) bleibt gesperrt.
            [['agent:record:create', 'tl_content', '--into='.$article], ['type' => 'rsce_acli_fehlt']],
            [['agent:record:create', 'tl_content', '--into='.$article, '--dry-run'], ['type' => 'rsce_acli_fehlt']],
            [['agent:record:create', 'tl_content', '--into='.$article], ['type' => 'rsce_acli_simple', 'rsce_data' => '{"titel":"x"}']],
            [['agent:record:update', 'tl_content', (string) $text], ['rsce_data' => ['titel' => 'x']]],
            [['agent:record:update', 'tl_module', (string) $module], ['rsce_data' => '{}']],
            [['agent:record:update', 'tl_module', (string) $module], ['type' => 'html']],
            [['agent:record:update', 'tl_form_field', (string) $formField], ['rsce_data' => '{}']],
            // Typ so, wie Contao ihn speichern würde: getrimmt, null als ''; nicht skalare Werte gar nicht.
            [['agent:record:update', 'tl_content', (string) $text], ['type' => ' rsce_acli_list']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => null]],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => '']],
            [['agent:record:update', 'tl_content', (string) $id], ['type' => ['rsce_acli_list']], 'single value'],
            [['agent:record:create', 'tl_content', '--into='.$article], ['type' => ' rsce_acli_fehlt ']],
            [['agent:record:create', 'tl_content', '--into='.$article, '--dry-run'], ['type' => "\trsce_acli_fehlt"]],
        ];

        foreach ($cases as $case) {
            [$args, $values, $message] = $case + [2 => null];
            [$exit, $json] = $this->console([...$args, '--operator=it-admin'], $values);
            $label = implode(' ', $args).' '.json_encode($values);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code'] ?? null], $label.': '.json_encode($json));
            $this->assertStringContainsString($message ?? 'RockSolid Custom Elements', $json['error'] ?? '', $label);
        }

        // Typ so geprüft, wie toPost() ihn postet (Entitäten wie der Browser): kodiertes rsce&#95; wird kein rsce_-Typ.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $text, '--operator=it-admin'], ['type' => 'rsce&#95;acli_simple']);
        $this->assertSame(2, $exit, json_encode($json));

        $this->assertSame($state, $this->state([$id, $text], $module, $formField), 'Database must be unchanged');
    }

    /**
     * R1: get → create für alle Testtypen ergibt byte-gleich das rsce_data der Backend-Referenz; jede Kopie mit Version.
     */
    public function testRoundTripCreateMatchesBackendReference(): void
    {
        foreach (array_keys($this->references()) as $type) {
            $table = 'rsce_acli_modul' === $type ? 'tl_module' : 'tl_content';
            $id = $this->element($table, $type);
            [$exit, $json] = $this->console(['agent:record:get', $table, (string) $id]);
            $this->assertSame(0, $exit);
            $data = $json['record']['rsce_data'];
            $this->assertIsArray($data, $type.': rsce_data must be an object');

            $pid = $this->sqlValue("SELECT pid FROM $table WHERE id = $id");
            [$exit, $json] = $this->console(['agent:record:create', $table, '--into='.$pid, '--operator=it-admin'], ['type' => $type, 'rsce_data' => $data] + ('tl_module' === $table ? ['name' => 'ACLI R1 Kopie'] : []));
            $this->assertSame(0, $exit, $type.' '.json_encode($json));
            $copy = (int) $json['id'];

            try {
                $this->assertSame([], $json['dropped'], $type);
                $this->assertSame($this->reference($type), $this->data($table, $copy), $type.': copy must equal the backend reference');
                $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_version WHERE fromTable = '$table' AND pid = $copy"), $type);
                $this->assertEquals($data, $json['values']['rsce_data'], $type);
            } finally {
                $this->console(['agent:record:delete', $table, (string) $copy, '--operator=it-admin']);
            }
        }
    }

    /**
     * R1: Anlegen aus denselben Eingaben wie im Backend (be.py, tests/live/rsce-backend/*.json) ergibt das gespeicherte
     * Format des Backends (Entitäten, Insert-Tag mit |urlattr) byte-gleich.
     */
    public function testCreateFromBackendInputMatchesReference(): void
    {
        $inputs = [
            'rsce_acli_simple' => ['titel' => 'Grüße & „Zitat“ "doppelt" \'einfach\' Ä Ö Ü ß', 'text' => "Zeile 1 & <b>fett</b>\nZeile 2 „Anführung“ \"x\"", 'link' => 'https://example.test/pfad?a=1&b=ä', 'linktext' => 'Mehr & „lesen“', 'ziel' => '_blank', 'neu' => true],
            'rsce_acli_modul' => ['links' => [['label' => 'Start & „Home“ "ä"', 'url' => 'https://example.test/?a=1&b=2'], ['label' => 'Kontakt Öffnung', 'url' => '{{link_url::2}}']]],
            'rsce_acli_media' => ['bild' => 'files/contaodemo/media/content-images/DSC_5316.jpg', 'bilder' => ['82318222-a4c3-11e3-8e29-000c29e44aea', '8231da92-a4c3-11e3-8e29-000c29e44aea'], 'groesse' => ['200', '150', 'crop'], 'beschriftung' => 'Bild & „Unterschrift“ "ä"'],
            'rsce_acli_depends' => ['modus' => 'b', 'nur_b' => 'Nur B & „sichtbar“ "ö"', 'zeigen' => false, 'hinweis' => null, 'zeilen' => [['text' => 'Zeile & eins', 'extra' => 'Extra „B“'], ['text' => 'Zeile zwei Ü', 'extra' => 'Extra 2']]],
        ];

        foreach ($inputs as $type => $data) {
            $table = 'rsce_acli_modul' === $type ? 'tl_module' : 'tl_content';
            $pid = $this->sqlValue("SELECT pid FROM $table WHERE id = ".$this->element($table, $type));
            [$exit, $json] = $this->console(['agent:record:create', $table, '--into='.$pid, '--operator=it-admin'], ['type' => $type, 'rsce_data' => $data] + ('tl_module' === $table ? ['name' => 'ACLI R1 Kopie'] : []));
            $this->assertSame(0, $exit, $type.' '.json_encode($json));

            try {
                $this->assertSame($this->reference($type), $this->data($table, (int) $json['id']), $type);
            } finally {
                $this->console(['agent:record:delete', $table, (string) $json['id'], '--operator=it-admin']);
            }
        }
    }

    /**
     * R1: ein Feld ändern lässt alle anderen gleich, mit Version, Frontend zeigt den neuen Text (Cache-Fehltreffer);
     * ungültige URL → validation. Zurück per version:restore.
     */
    public function testUpdateOneFieldKeepsTheOthers(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_simple');
        $initial = (int) $this->sqlValue("SELECT version FROM tl_version WHERE fromTable = 'tl_content' AND pid = $id AND active = 1");
        $before = $this->json('tl_content', $id);
        $this->warmCache('rsce-test.html');

        $titel = 'R1 Titel '.bin2hex(random_bytes(3)).' & „neu“';

        try {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin', '--dry-run'], ['rsce_data' => ['titel' => $titel]]);
            $this->assertSame([0, ['rsce_data'], [], true], [$exit, $json['changed'], $json['dropped'], $json['dry_run']], json_encode($json));
            $this->assertSame($titel, $json['values']['rsce_data']['titel']);
            $this->assertSame($this->reference('rsce_acli_simple'), $this->data('tl_content', $id), 'dry run must not write');

            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['titel' => $titel]]);
            $this->assertSame([0, ['rsce_data'], []], [$exit, $json['changed'], $json['dropped']], json_encode($json));
            $after = $this->json('tl_content', $id);
            $this->assertSame($titel, $after['titel']);
            $this->assertSame(array_diff_key($before, ['titel' => 1]), array_diff_key($after, ['titel' => 1]));
            $this->assertGreaterThan($initial, $json['version']);

            [$headers, $body] = $this->http('rsce-test.html');
            $this->assertMatchesRegularExpression('/contao-cache: miss/i', $headers);
            $this->assertStringContainsString('R1 Titel', $body);

            // Gegenprobe Feldart aus der echten DCA (url → text mit rgxp=url): ungültige URL wird abgewiesen.
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['link' => 'https://example.test/a b"<x>']]);
            $this->assertSame([2, 'validation'], [$exit, $json['code']], json_encode($json));
        } finally {
            $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['titel' => $before['titel']]]);
        }

        $this->assertSame($this->reference('rsce_acli_simple'), $this->data('tl_content', $id), 'writing the old value back restores the backend bytes');
    }

    /**
     * R1: Listen ganz ersetzen (Eintrag entfernen und wieder anhängen), maxItems, unvollständige Einträge und
     * unbekannte Schlüssel → Exit 2 ohne Wirkung.
     */
    public function testListsAreReplacedAndChecked(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_list');
        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $id]);
        $entries = $json['record']['rsce_data']['eintraege'];
        $this->assertCount(3, $entries);
        $this->assertSame(['text', 'url'], array_keys($entries[0]));

        $refused = [
            [['eintraege' => [...$entries, $entries[0]]], 'invalid_input', 'at most 3'],
            [['eintraege' => [$entries[0], ['text' => 'nur Text']]], 'invalid_input', 'eintraege[1].url is missing'],
            [['eintraege' => [$entries[0] + ['bild' => 'x']]], 'unknown_field', 'eintraege[0].bild'],
            [['titel' => 'x'], 'unknown_field', 'rsce_data.titel'],
            [['eintraege' => ['text']], 'invalid_input', 'expects an object'],
            [['eintraege' => 'text'], 'invalid_input', 'expects a list'],
        ];

        foreach ($refused as [$data, $code, $message]) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => $data]);
            $this->assertSame([2, $code], [$exit, $json['code'] ?? null], json_encode($json));
            $this->assertStringContainsString($message, $json['error']);
        }

        $this->assertSame($this->reference('rsce_acli_list'), $this->data('tl_content', $id));

        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['eintraege' => [$entries[0], $entries[2]]]]);
        $this->assertSame([0, []], [$exit, $json['dropped']], json_encode($json));
        $this->assertSame([$entries[0]['text'], $entries[2]['text']], array_column($this->json('tl_content', $id)['eintraege'], 'text'));

        [$exit] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['eintraege' => $entries]]);
        $this->assertSame(0, $exit);
        $this->assertSame($this->reference('rsce_acli_list'), $this->data('tl_content', $id));

        // Verschachtelt: Punkt in Karte 2 ergänzen, alles andere bleibt.
        $nested = $this->element('tl_content', 'rsce_acli_nested');
        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $nested]);
        $karten = $json['record']['rsce_data']['karten'];
        $more = $karten;
        $more[1]['punkte'][] = ['text' => 'Punkt 2.2 neu'];
        [$exit] = $this->console(['agent:record:update', 'tl_content', (string) $nested, '--operator=it-admin'], ['rsce_data' => ['karten' => $more]]);
        $this->assertSame(0, $exit);
        $this->assertSame('Punkt 2.2 neu', $this->json('tl_content', $nested)['karten'][1]['punkte'][1]['text']);
        [$exit] = $this->console(['agent:record:update', 'tl_content', (string) $nested, '--operator=it-admin'], ['rsce_data' => ['karten' => $karten]]);
        $this->assertSame(0, $exit);
        $this->assertSame($this->reference('rsce_acli_nested'), $this->data('tl_content', $nested));
    }

    /**
     * R1: dependsOn wie das Backend-JavaScript: Wert, Checkbox, relativ in Liste; verborgenes leeres Pflichtfeld hindert
     * nicht; Verworfenes steht in dropped, auch im Probelauf.
     */
    public function testDependsOnReportsDroppedFields(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_depends');

        // Checkbox aus: hinweis würde verworfen.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin', '--dry-run'], ['rsce_data' => ['hinweis' => 'versteckt']]);
        $this->assertSame([0, ['hinweis']], [$exit, $json['dropped']], json_encode($json));

        // Wert a statt b: nur_b und extra in jeder Zeile (relativ ../modus) würden verworfen.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin', '--dry-run'], ['rsce_data' => ['modus' => 'a']]);
        $this->assertSame([0, ['nur_b', 'zeilen[0].extra', 'zeilen[1].extra']], [$exit, $json['dropped']], json_encode($json));
        $this->assertSame($this->reference('rsce_acli_depends'), $this->data('tl_content', $id), 'dry run must not write');

        // Checkbox an: hinweis wird gespeichert.
        try {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['zeigen' => true, 'hinweis' => 'sichtbar']]);
            $this->assertSame([0, []], [$exit, $json['dropped']], json_encode($json));
            $this->assertSame(['1', 'sichtbar'], [$this->json('tl_content', $id)['zeigen'], $this->json('tl_content', $id)['hinweis']]);
        } finally {
            $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['zeigen' => false]]);
        }

        $this->assertSame($this->reference('rsce_acli_depends'), $this->data('tl_content', $id));

        // Verborgenes Pflichtfeld (linktext hinter link): Link leeren speichert, linktext steht in dropped.
        $simple = $this->element('tl_content', 'rsce_acli_simple');
        $before = $this->json('tl_content', $simple);

        try {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $simple, '--operator=it-admin'], ['rsce_data' => ['link' => '']]);
            $this->assertSame([0, ['linktext']], [$exit, $json['dropped']], json_encode($json));
            $this->assertArrayNotHasKey('linktext', $this->json('tl_content', $simple));

            // Verborgenes, leeres Pflichtfeld: das Backend postet es nicht, also keine Pflichtprüfung (sonst Exit 2 validation).
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $simple, '--operator=it-admin'], ['rsce_data' => ['titel' => 'Ohne Link', 'link' => '', 'linktext' => '']]);
            $this->assertSame([0, []], [$exit, $json['dropped'] ?? null], json_encode($json));
        } finally {
            $this->console(['agent:record:update', 'tl_content', (string) $simple, '--operator=it-admin'], ['rsce_data' => ['titel' => $before['titel']]]);
            $this->console(['agent:record:update', 'tl_content', (string) $simple, '--operator=it-admin'], ['rsce_data' => ['link' => $before['link'], 'linktext' => $before['linktext']]]);
        }

        $this->assertSame($this->reference('rsce_acli_simple'), $this->data('tl_content', $simple));
    }

    /**
     * R1: Datei per Pfad → UUID in rsce_data, file:usages findet das Element; Redakteur ohne Feldrecht → Exit 3.
     */
    public function testFileByPathRightsAndUnknownType(): void
    {
        $id = $this->element('tl_content', 'rsce_acli_media');
        $path = 'files/contaodemo/media/content-images/DSC_5276.jpg';
        $uuid = strtolower((string) $this->sqlValue("SELECT LOWER(CONCAT_WS('-', SUBSTR(HEX(uuid),1,8), SUBSTR(HEX(uuid),9,4), SUBSTR(HEX(uuid),13,4), SUBSTR(HEX(uuid),17,4), SUBSTR(HEX(uuid),21))) FROM tl_files WHERE path = '$path'"));
        $old = $this->json('tl_content', $id)['bild'];

        try {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['bild' => $path]]);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertSame(['uuid' => $uuid, 'path' => $path], $json['values']['rsce_data']['bild']);
            $this->assertSame($uuid, $this->json('tl_content', $id)['bild']);

            [$exit, $json] = $this->console(['agent:file:usages', $path, '--operator=it-admin']);
            $this->assertSame(0, $exit, json_encode($json));
            $this->assertContains(['tl_content', $id, 'rsce_data'], array_map(static fn (array $usage): array => [$usage['table'], $usage['id'], $usage['field']], $json['usages']));

            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['bild' => 'files/gibt-es-nicht.jpg']]);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], json_encode($json));
        } finally {
            $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['bild' => $old]]);
        }

        $this->assertSame($this->reference('rsce_acli_media'), $this->data('tl_content', $id));

        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-editor'], ['rsce_data' => ['beschriftung' => 'x']]);
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($this->reference('rsce_acli_media'), $this->data('tl_content', $id));

        // Redakteur mit Element- und Feldrecht, Filemount nur files/acli-test: Datei außerhalb → Exit 3, innerhalb → Exit 0.
        $group = $this->sql('SELECT id, HEX(elements), HEX(alexf) FROM tl_user_group WHERE id = (SELECT CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(`groups`, \'"\', 2), \'"\', -1) AS UNSIGNED) FROM tl_user WHERE username = \'h.lewis\')')[0];
        $elements = unserialize((string) hex2bin($group[1]));
        $alexf = unserialize((string) hex2bin($group[2]));
        $this->sql("UPDATE tl_user_group SET elements = UNHEX('".bin2hex(serialize([...$elements, 'rsce_acli_media']))."'), alexf = UNHEX('".bin2hex(serialize([...$alexf, 'tl_content::rsce_data']))."') WHERE id = $group[0]");

        try {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-editor'], ['rsce_data' => ['bild' => $path]]);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
            $this->assertStringContainsString('filemount', $json['error']);
            $this->assertSame($this->reference('rsce_acli_media'), $this->data('tl_content', $id));

            // Unveränderte, schon zugewiesene Dateien außerhalb des Mounts hindern nicht (wie im Backend).
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-editor'], ['rsce_data' => ['bild' => 'files/acli-test/g/test.png']]);
            $this->assertSame(0, $exit, json_encode($json));
        } finally {
            $this->sql("UPDATE tl_user_group SET elements = UNHEX('$group[1]'), alexf = UNHEX('$group[2]') WHERE id = $group[0]");
            $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => ['bild' => $old]]);
        }

        $this->assertSame($this->reference('rsce_acli_media'), $this->data('tl_content', $id));
    }

    /**
     * R2: describe --type=rsce_* erklärt die Felder aus der RSCE-Konfiguration (Schema und Beispielobjekt im Format von
     * record:get); die Schlüssel stimmen mit denen überein, die record:get am gespeicherten Element ausgibt.
     */
    public function testDescribeRsceTypes(): void
    {
        $types = [
            ['tl_content', 'rsce_acli_simple', ['titel', 'text', 'link', 'linktext', 'ziel', 'neu']],
            ['tl_content', 'rsce_acli_list', ['eintraege']],
            ['tl_content', 'rsce_acli_nested', ['karten']],
            ['tl_content', 'rsce_acli_media', ['bild', 'bilder', 'groesse', 'beschriftung']],
            ['tl_content', 'rsce_acli_depends', ['modus', 'nur_b', 'zeigen', 'hinweis', 'zeilen']],
            ['tl_module', 'rsce_acli_modul', ['links']],
        ];
        $described = [];

        foreach ($types as [$table, $type, $keys]) {
            [$exit, $json] = $this->console(['agent:describe', $table, '--type='.$type, '--operator=it-admin']);
            $this->assertSame(0, $exit, $type.' '.json_encode($json));
            $this->assertSame($type, $json['palette']);
            $this->assertContains('rsce_data', $json['legends']['rsce_legend'], $type);
            $field = $json['fields']['rsce_data'];
            $described[$type] = $field['schema'];
            $this->assertSame($keys, array_keys($field['schema']), $type);
            $this->assertSame($keys, array_keys($field['example']), $type);

            [$exit, $got] = $this->console(['agent:record:get', $table, (string) $this->element($table, $type), '--operator=it-admin']);
            $this->assertSame(0, $exit);
            $this->assertSame($keys, array_keys($got['record']['rsce_data']), $type.': same keys as record:get');

            foreach ($field['schema'] as $name => $schema) {
                if ('list' === $schema['input']) {
                    $this->assertSame(array_keys($schema['fields']), array_keys($field['example'][$name][0]), "$type.$name");
                    $this->assertSame(array_keys($schema['fields']), array_keys($got['record']['rsce_data'][$name][0]), "$type.$name: entry keys as record:get");
                }
            }
        }

        $simple = $described['rsce_acli_simple'];
        $this->assertSame(['input' => 'text', 'mandatory' => true, 'maxlength' => 200, 'default' => 'Grüße & „Zitat“'], array_intersect_key($simple['titel'], array_flip(['input', 'mandatory', 'maxlength', 'default'])));
        $this->assertSame(['_self' => 'Gleiches Fenster', '_blank' => 'Neues Fenster'], $simple['ziel']['options']);
        $this->assertSame(['field' => 'link'], $simple['linktext']['dependsOn']);
        $this->assertSame('bool', $simple['neu']['json']);

        $list = $described['rsce_acli_list']['eintraege'];
        $this->assertSame([3, 1], [$list['maxItems'], $list['minItems']]);
        $this->assertStringContainsString('informational', $list['json']);
        $this->assertTrue($list['fields']['text']['mandatory']);

        $this->assertSame(['punkte'], array_keys(array_filter($described['rsce_acli_nested']['karten']['fields'], static fn (array $f): bool => 'list' === $f['input'])));
        $this->assertSame(['text'], array_keys($described['rsce_acli_nested']['karten']['fields']['punkte']['fields']));

        $media = $described['rsce_acli_media'];
        $this->assertStringContainsString('UUID', $media['bild']['json']);
        $this->assertStringStartsWith('list of', $media['bilder']['json']);
        $this->assertTrue($media['bild']['filesOnly']);
        $this->assertSame('list [width, height, mode]', $media['groesse']['json']);

        $depends = $described['rsce_acli_depends'];
        $this->assertSame(['field' => 'modus', 'value' => 'b'], $depends['nur_b']['dependsOn']);
        $this->assertSame(['field' => 'zeigen'], $depends['hinweis']['dependsOn']);
        $this->assertSame(['field' => '../modus', 'value' => 'b'], $depends['zeilen']['fields']['extra']['dependsOn']);

        // Standardfelder der Konfiguration stehen in der Palette (headline, cssID), nicht im Schema.
        [, $json] = $this->console(['agent:describe', 'tl_content', '--type=rsce_acli_simple', '--operator=it-admin']);
        $this->assertArrayHasKey('headline', $json['fields']);
        $this->assertArrayHasKey('cssID', $json['fields']);
        $this->assertArrayNotHasKey('headline', $json['fields']['rsce_data']['schema']);

        // Ein Contentelement-Typ ist für Module unbekannt (RSCE `types`), ebenso ein Typ ohne Konfiguration; Rechte wie im Backend.
        foreach ([['tl_module', 'rsce_acli_list', 2], ['tl_content', 'rsce_acli_missing', 2]] as [$table, $type, $want]) {
            [$exit, $json] = $this->console(['agent:describe', $table, '--type='.$type, '--operator=it-admin']);
            $this->assertSame([$want, 'invalid_input'], [$exit, $json['code']], $type);
        }

        [$exit, $json] = $this->console(['agent:describe', 'tl_content', '--type=rsce_acli_list', '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
    }

    /**
     * TAO-Typen einer Referenzinstallation (templates/tao, nicht im Repo): jeder Typ ist beschreibbar (Inhalt oder Modul), Listen in Listen,
     * Bildgröße, Dateien und Mehrfachwerte tragen ein Schema.
     */
    public function testDescribeTaoTypes(): void
    {
        $dir = (string) getenv('ACLI_DDEV');
        $files = glob($dir.'/templates/tao/*_config.php') ?: [];

        if ([] === $files) {
            $this->markTestSkipped('No TAO templates (templates/tao) in this instance.');
        }

        foreach ($files as $file) {
            $type = basename($file, '_config.php');
            $ok = [];

            foreach (['tl_content', 'tl_module'] as $table) {
                [$exit, $json] = $this->console(['agent:describe', $table, '--type='.$type, '--operator=it-admin']);

                if (0 === $exit) {
                    $ok[] = $table;
                    $this->assertArrayHasKey('example', $json['fields']['rsce_data'], $type);
                }
            }

            $this->assertNotSame([], $ok, $type.' must be describable for content or module');
        }

        [, $json] = $this->console(['agent:describe', 'tl_content', '--type=rsce_tao_team_boxes', '--operator=it-admin']);
        $schema = $json['fields']['rsce_data']['schema'];
        $this->assertSame('imageSize', $schema['size']['input']);
        $this->assertSame('list', $schema['boxes']['fields']['socials']['input']);
        $this->assertStringContainsString('UUID', $schema['boxes']['fields']['image']['json']);
        $this->assertSame(array_keys($schema['boxes']['fields']['socials']['fields']), array_keys($json['fields']['rsce_data']['example']['boxes'][0]['socials'][0]));
    }

    /**
     * TAO-Typen einer Referenzinstallation (templates/tao, nicht im Repo, CI hat sie nicht): je Element im echten Backend anlegen
     * (be.py), dann get → ein Feld ändern → alle anderen Schlüssel byte-gleich; Zurückschreiben ergibt die Backend-Bytes.
     */
    public function testTaoRoundTrip(): void
    {
        $dir = (string) getenv('ACLI_DDEV');

        if (!is_dir($dir.'/templates/tao') || !is_file($dir.'/.acli-rsce-user')) {
            $this->markTestSkipped('No TAO templates (templates/tao) or backend test user in this instance.');
        }

        $article = (int) $this->sqlValue("SELECT a.id FROM tl_page p JOIN tl_article a ON a.pid = p.id WHERE p.alias = 'rsce-test'");
        $image = 'c67514df-d9c8-11e3-8217-000c29e44aea';
        $cases = [
            'rsce_tao_button' => [['rsce_field_icon' => 'e601', 'rsce_field_buttonVariation' => '-secondary', 'rsce_field_smallButton' => '1', 'rsce_field_buttonLabel' => 'Jetzt „buchen“ & mehr', 'rsce_field_buttonUrl' => '{{link_url::2}}', 'rsce_field_newWindow' => '1'], [], 'buttonLabel'],
            'rsce_tao_testimonial' => [['rsce_field_displayType' => '-large', 'rsce_field_text' => '<p>Sehr gut &amp; „schön“</p>', 'rsce_field_author' => 'Anna Ä.', 'rsce_field_authorPosition' => 'Leitung', 'rsce_field_authorUrl' => 'https://example.test/?a=1&b=2', 'rsce_field_authorAvatar' => $image], [], 'author'],
            'rsce_tao_team_boxes' => [[
                'rsce_field_size[0]' => '100', 'rsce_field_size[1]' => '80', 'rsce_field_size[2]' => 'crop', 'rsce_field_detailLinkLabel' => 'Profil', 'rsce_field_boxedStyle' => '1',
                'rsce_field_boxes__0__image' => $image, 'rsce_field_boxes__0__name' => 'Erste & „Box“', 'rsce_field_boxes__0__position' => 'Pos 1', 'rsce_field_boxes__0__text' => "Text\nzwei", 'rsce_field_boxes__0__linkUrl' => '{{link_url::2}}',
                'rsce_field_boxes__0__socials__0__platform' => 'email', 'rsce_field_boxes__0__socials__0__linkUrl' => 'mailto:a@example.test',
                'rsce_field_boxes__0__socials__1__platform' => 'xing', 'rsce_field_boxes__0__socials__1__linkUrl' => 'https://xing.example.test/a', 'rsce_field_boxes__0__socials__1__newWindow' => '1',
                'rsce_field_boxes__1__name' => 'Zweite Ö', 'rsce_field_boxes__1__position' => 'Pos 2', 'rsce_field_boxes__1__text' => '',
                // Wie der Browser: neue Einträge schicken jedes Feld mit (leer bzw. Checkbox '').
                'rsce_field_boxes__0__hoverImage' => '', 'rsce_field_boxes__0__detailLinkLabel' => '', 'rsce_field_boxes__0__newWindow' => '', 'rsce_field_boxes__0__socials__0__newWindow' => '',
                'rsce_field_boxes__1__image' => '', 'rsce_field_boxes__1__hoverImage' => '', 'rsce_field_boxes__1__linkUrl' => '', 'rsce_field_boxes__1__detailLinkLabel' => '', 'rsce_field_boxes__1__newWindow' => '',
            ], [
                'rsce_field_boxes__0__image,rsce_field_boxes__0__hoverImage,rsce_field_boxes__0__name,rsce_field_boxes__0__position,rsce_field_boxes__0__text,rsce_field_boxes__0__linkUrl,rsce_field_boxes__0__detailLinkLabel,rsce_field_boxes__0__newWindow',
                'rsce_field_boxes__0__socials__0__platform,rsce_field_boxes__0__socials__0__linkUrl,rsce_field_boxes__0__socials__0__newWindow',
                'rsce_field_boxes__0__socials__1__platform,rsce_field_boxes__0__socials__1__linkUrl,rsce_field_boxes__0__socials__1__newWindow',
                'rsce_field_boxes__1__image,rsce_field_boxes__1__hoverImage,rsce_field_boxes__1__name,rsce_field_boxes__1__position,rsce_field_boxes__1__text,rsce_field_boxes__1__linkUrl,rsce_field_boxes__1__detailLinkLabel,rsce_field_boxes__1__newWindow',
            ], 'detailLinkLabel'],
        ];

        foreach ($cases as $type => [$values, $formFields, $field]) {
            $spec = json_encode(['do' => 'article', 'table' => 'tl_content', 'pid' => $article, 'type' => $type, 'values' => $values, 'extra_form_fields' => $formFields], JSON_THROW_ON_ERROR);
            $out = $this->exec(['python3', __DIR__.'/../live/rsce-backend/be.py', $dir, 'create'], $spec, $exit);
            $this->assertSame(0, $exit, $type.' be.py: '.$out);
            $id = (int) json_decode($out, true, 512, JSON_THROW_ON_ERROR)['id'];

            try {
                $backend = $this->data('tl_content', $id);
                $this->assertNotSame('', $backend, $type);
                $stored = $this->json('tl_content', $id);

                if ('rsce_tao_team_boxes' === $type) {
                    $this->assertCount(2, $stored['boxes']);
                    $this->assertCount(2, $stored['boxes'][0]['socials']);
                }

                [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $id]);
                $data = $json['record']['rsce_data'];

                [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => [$field => 'Agent & „neu“'] + $data]);
                $this->assertSame([0, []], [$exit, $json['dropped'] ?? null], $type.' '.json_encode($json));
                $after = $this->json('tl_content', $id);
                $this->assertSame('Agent & „neu“', $after[$field], $type);
                $this->assertSame(array_diff_key($stored, [$field => 1]), array_diff_key($after, [$field => 1]), $type.': other fields must stay');

                [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['rsce_data' => $data]);
                $this->assertSame(0, $exit, $type.' '.json_encode($json));
                $this->assertSame($backend, $this->data('tl_content', $id), $type.': writing the read object back gives the backend bytes');
            } finally {
                $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $table, int $id): array
    {
        return json_decode((string) hex2bin($this->data($table, $id)), true, 512, JSON_THROW_ON_ERROR);
    }

    private function element(string $table, string $type): int
    {
        $id = (int) $this->sqlValue("SELECT id FROM $table WHERE type = '$type' ORDER BY id LIMIT 1");
        $this->assertGreaterThan(0, $id, "$type not found (snapshot acli-c5x-rsce)");

        return $id;
    }

    /**
     * Backend-Referenz (tests/live/rsce-templates/referenz-rsce_data.json) als HEX wie data().
     */
    private function reference(string $type): string
    {
        $this->assertArrayHasKey($type, $this->references());

        return strtoupper(bin2hex($this->references()[$type]));
    }

    /**
     * @return array<string, string>
     */
    private function references(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../live/rsce-templates/referenz-rsce_data.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function data(string $table, int $id): string
    {
        return (string) $this->sqlValue("SELECT HEX(rsce_data) FROM $table WHERE id = $id");
    }

    /**
     * @param list<int> $content
     *
     * @return list<list<list<string>>>
     */
    private function state(array $content, int $module, int $formField): array
    {
        return [
            $this->sql('SELECT id, HEX(rsce_data), type, tstamp, cssID FROM tl_content WHERE id IN ('.implode(',', $content).') ORDER BY id'),
            $this->sql("SELECT HEX(rsce_data), type, tstamp, name FROM tl_module WHERE id = $module"),
            $this->sql("SELECT HEX(rsce_data), type, tstamp FROM tl_form_field WHERE id = $formField"),
            // AUTO_INCREMENT: abgelehntes create darf keine ID verbrauchen (Prüfung vor dem INSERT, auch im Probelauf).
            $this->sql("SELECT (SELECT MAX(id) FROM tl_content), (SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tl_content'), (SELECT COUNT(*) FROM tl_version), (SELECT COUNT(*) FROM tl_log)"),
        ];
    }
}
