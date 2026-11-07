<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * M5: Erkundung für Agenten (describe, record:get, record:list) auf der Contao-Demo.
 */
class ExplorationTest extends IntegrationTestCase
{
    /** @var list<array{string, int}> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as [$table, $id]) {
            $this->console(['agent:record:delete', $table, (string) $id, '--operator=it-admin']);
        }

        parent::tearDown();
    }

    public function testTypes(): void
    {
        [$exit, $json] = $this->console(['agent:describe', '--types', '--operator=it-admin']);

        $this->assertSame(0, $exit, json_encode($json));
        $elements = array_merge(...array_values(array_map(static fn (array $group): array => array_keys($group), $json['content_elements'])));
        $modules = array_merge(...array_values(array_map(static fn (array $group): array => array_keys($group), $json['frontend_modules'])));
        $this->assertContains('accordionSingle', $elements);
        $this->assertContains('module', $elements);
        $this->assertContains('newslist', $modules);
        $this->assertArrayHasKey('text', $json['form_fields']);

        // Ohne Gruppe: keine Typrechte, also leere Listen.
        [$exit, $json] = $this->console(['agent:describe', '--types', '--operator=it-norights']);
        $this->assertSame([0, [], [], []], [$exit, $json['content_elements'], $json['frontend_modules'], $json['form_fields']], json_encode($json));
    }

    public function testDescribeTextPalette(): void
    {
        [$exit, $json] = $this->console(['agent:describe', 'tl_content', '--type=text', '--operator=it-admin']);

        $this->assertSame(0, $exit, json_encode($json));
        $this->assertLessThan(8192, \strlen(json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        $this->assertSame(['type', 'headline'], \array_slice($json['legends']['type_legend'], 0, 2));
        $this->assertSame(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], array_keys($json['fields']['headline']['options']));
        $this->assertSame('object {value, unit}', $json['fields']['headline']['json']);
        $this->assertTrue($json['fields']['text']['mandatory']);
        $this->assertSame('bool', $json['fields']['addImage']['json']);
        $this->assertContains('singleSRC', $json['fields']['addImage']['subpalettes']['1']);
        $this->assertArrayHasKey('singleSRC', $json['fields'], 'Subpalette fields are described too');

        [$exit, $json] = $this->console(['agent:describe', 'tl_content', '--type=nope', '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);

        [$exit, $json] = $this->console(['agent:describe', 'tl_content', '--operator=it-admin']);
        $this->assertSame(0, $exit);
        $this->assertContains('text', $json['palettes']);
    }

    public function testGetPaletteRoundTrip(): void
    {
        $source = $this->firstTextElement();

        [$exit, $json] = $this->console(['agent:record:get', 'tl_content', (string) $source, '--palette', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $payload = $json['record'];
        $this->assertSame('text', $payload['type']);
        $this->assertIsArray($payload['headline']);
        $this->assertIsBool($payload['invisible']);
        $this->assertArrayNotHasKey('pid', $payload);

        // Dieselbe Nutzlast legt eine gleiche Kopie an.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--after='.$source, '--operator=it-admin'], $payload);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_content', $copy = $json['id']];

        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $copy, '--palette', '--operator=it-admin']);
        $this->assertEquals($payload, $json['record']);

        // Der Fingerabdruck von record:get gilt für --if-match.
        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $copy]);
        $this->assertArrayNotHasKey('jsonData', $json['record']);
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $copy, '--operator=it-admin', '--dry-run', '--if-match='.$json['fingerprint']], ['cssID' => ['', 'x']]);
        $this->assertSame(0, $exit, json_encode($json));
    }

    public function testDescriptionListRoundTrip(): void
    {
        // 5.3: keyValueWizard, 5.7: rowWizard (Zeilenzahl in data[_rows]).
        $source = (int) $this->sqlValue("SELECT id FROM tl_content WHERE type = 'description_list' AND ptable = 'tl_article' ORDER BY id LIMIT 1");

        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $source, '--palette', '--operator=it-admin']);
        $payload = $json['record'];
        $this->assertIsArray($payload['data']);
        $this->assertNotEmpty($payload['data']);

        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--after='.$source, '--operator=it-admin'], $payload);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_content', $copy = $json['id']];

        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $copy, '--palette', '--operator=it-admin']);
        $this->assertEquals($payload, $json['record']);
    }

    public function testPaletteCombinesSelectors(): void
    {
        // Startpunkt mit fallback=1: Palette "rootfallback" (mit robots.txt), nicht "root".
        $root = $this->sqlValue("SELECT id FROM tl_page WHERE type = 'root' AND fallback = 1 ORDER BY id LIMIT 1");

        [$exit, $json] = $this->console(['agent:record:get', 'tl_page', (string) $root, '--palette', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertArrayHasKey('robotsTxt', $json['record']);

        [$exit, $json] = $this->console(['agent:record:get', 'tl_page', (string) $root, '--palette', '--operator=it-norights']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
    }

    public function testHiddenFieldsAndCopiesAreNeverRead(): void
    {
        $member = $this->sqlValue('SELECT id FROM tl_member ORDER BY id LIMIT 1');

        // Keine Ausgabe des Datensatzes in der Fehlermeldung: er könnte genau das Verborgene enthalten.
        [$exit, $json] = $this->console(['agent:record:get', 'tl_member', (string) $member]);
        $this->assertSame(0, $exit);
        $this->assertSame([], array_intersect(['password', 'secret', 'backupCodes', 'session', 'trustedTokenVersion'], array_keys($json['record'])));

        foreach ([['--fields=id,password'], ['--fields=id,secret'], ['--where=password=x']] as $options) {
            [$exit, $json] = $this->console(['agent:record:list', 'tl_member', ...$options]);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], implode(' ', $options));
        }

        // Undo- und Versionsdaten enthalten ganze Datensätze, auch Backend-Benutzer mit Passwort-Hash.
        // Vorschau-Links enthalten signierte URLs, die ohne Anmeldung die Vorschau öffnen.
        foreach ([['agent:record:get', 'tl_undo', '1'], ['agent:record:list', 'tl_version'], ['agent:record:list', 'tl_opt_in'], ['agent:record:list', 'tl_preview_link'], ['agent:record:list', 'tl_agent_bridge_token'], ['agent:record:list', 'tl_agent_bridge_oauth'], ['agent:record:get', 'tl_agent_bridge_oauth', '1'], ['agent:record:list', 'tl_agent_bridge_oauth_token'], ['agent:record:get', 'tl_agent_bridge_oauth_token', '1']] as $command) {
            [$exit, $json] = $this->console($command);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], implode(' ', $command));
        }

        // Ebenso schreibend gesperrt, auf jedem Weg (Matrix L2: update/delete auf tl_preview_link liefen mit Exit 0,
        // version:restore Exit 4). Nicht vorhandene IDs: die Sperre greift vor dem Nachlesen (sonst not_found).
        $tables = ['tl_undo', 'tl_version', 'tl_opt_in', 'tl_opt_in_related', 'tl_preview_link', 'tl_agent_bridge_token', 'tl_agent_bridge_oauth', 'tl_agent_bridge_oauth_token'];
        $counts = fn (): array => array_map(fn (string $table): ?string => $this->sqlValue("SELECT COUNT(*) FROM $table"), $tables);
        $before = $counts();
        foreach ($tables as $table) {
            foreach ([
                [['agent:record:update', $table, '999999'], ['url' => '/x']],
                [['agent:record:update', $table, '999999', '--dry-run'], ['url' => '/x']],
                [['agent:record:visibility', $table, '999999', '--hide'], null],
                [['agent:record:move', $table, '999999', '--after=1'], null],
                [['agent:record:delete', $table, '999999'], null],
                [['agent:record:create', $table, '--dry-run'], ['url' => '/x']],
                [['agent:version:restore', $table, '999999', '1'], null],
            ] as [$command, $stdin]) {
                [$exit, $json] = $this->console([...$command, '--operator=it-admin'], $stdin);
                $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], implode(' ', $command).': '.json_encode($json));
            }
        }

        // Über tl_undo: Contao erlaubt bei do=undo das Anlegen von Vorschau-Links (PreviewLinkListener::allowUndo()).
        $agent = $this->sqlValue("SELECT id FROM tl_user WHERE username = 'agent'");
        $data = addslashes(serialize(['tl_preview_link' => [['id' => 999999, 'url' => '/acli-undo']]]));
        $this->sql("INSERT INTO tl_undo (pid, tstamp, fromTable, query, affectedRows, data) VALUES ($agent, UNIX_TIMESTAMP(), 'tl_preview_link', '', 1, '$data')");
        $undo = (string) $this->sqlValue('SELECT MAX(id) FROM tl_undo');
        [$exit, $json] = $this->console(['agent:undo', $undo, '--operator=it-admin']);
        $this->sql("DELETE FROM tl_undo WHERE id = $undo");
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame('0', $this->sqlValue('SELECT COUNT(*) FROM tl_preview_link WHERE id = 999999'));
        $this->assertSame($before, $counts());
    }

    public function testRestoreDoesNotPrintHiddenValues(): void
    {
        $member = $this->sqlValue('SELECT id FROM tl_member ORDER BY id LIMIT 1');
        $city = (string) $this->sqlValue("SELECT city FROM tl_member WHERE id = $member");

        [$exit, $json] = $this->console(['agent:record:update', 'tl_member', (string) $member, '--operator=it-admin'], ['city' => 'acli-'.bin2hex(random_bytes(3))]);
        $this->assertSame(0, $exit);
        $version = $json['version'];

        // Abweichender Hash in der Zeile: die Wiederherstellung lässt ihn stehen, eine alte Version aktiviert kein altes Passwort.
        // „#“ kommt in bcrypt- und Argon2-Hashes nicht vor, das Aufräumen trifft also nur den eigenen Zusatz.
        $this->sql("UPDATE tl_member SET password = CONCAT(password, '#acli') WHERE id = $member");

        try {
            [$exit, $json] = $this->console(['agent:version:restore', 'tl_member', (string) $member, (string) $version, '--operator=it-admin']);
            $kept = $this->sqlValue("SELECT password LIKE '%#acli' FROM tl_member WHERE id = $member");
        } finally {
            $this->sql("UPDATE tl_member SET password = LEFT(password, CHAR_LENGTH(password) - 5) WHERE id = $member AND password LIKE '%#acli'");
            [$cleanup] = $this->console(['agent:record:update', 'tl_member', (string) $member, '--operator=it-admin'], ['city' => $city]);
        }

        $this->assertSame(0, $cleanup, 'city could not be reset');

        // Keine Ausgabe der Antwort in der Fehlermeldung: sie könnte genau den Hash enthalten.
        $this->assertSame(0, $exit);
        $this->assertSame('1', $kept);
        $this->assertNotContains('password', $json['changed']);
        $this->assertArrayNotHasKey('password', $json['values']);

        foreach (['password', 'secret', 'backupCodes', 'useTwoFactor'] as $field) {
            $this->assertContains($field, $json['skipped_fields']);
        }
    }

    public function testVirtualFieldsRoundTrip(): void
    {
        // 5.7: Felder ohne eigene Spalte liegen in jsonData und sind lesbar wie echte Spalten.
        if (null === $this->sqlValue("SHOW COLUMNS FROM tl_content LIKE 'jsonData'")) {
            $this->markTestSkipped('Virtuelle Felder erst ab Contao 5.7.');
        }

        $source = (int) $this->sqlValue("SELECT id FROM tl_content WHERE type = 'gallery' AND ptable = 'tl_article' ORDER BY id LIMIT 1");
        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $source, '--palette', '--operator=it-admin']);
        // Ohne Wert in jsonData liest sich die Checkbox wie eine leere Spalte.
        $this->assertFalse($json['record']['serverPagination']);
        $payload = ['serverPagination' => true] + $json['record'];

        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--after='.$source, '--operator=it-admin'], $payload);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_content', $copy = $json['id']];

        [, $json] = $this->console(['agent:record:get', 'tl_content', (string) $copy, '--palette', '--operator=it-admin']);
        $this->assertTrue($json['record']['serverPagination']);
        $this->assertArrayNotHasKey('jsonData', $json['record']);
    }

    public function testInternalColumnsAreNeverRead(): void
    {
        // Spalten ohne Eingabefeld sind intern: Abmelde-Token, Protokoll-URL mit rt.
        foreach ([['tl_comments_notify', '--fields=id,tokenRemove'], ['tl_log', '--fields=id,uri']] as [$table, $fields]) {
            [$exit, $json] = $this->console(['agent:record:list', $table, $fields]);
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], $table);
        }

        [$exit, $json] = $this->console(['agent:record:get', 'tl_undo', '1', '--palette', '--operator=it-admin']);
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null]);
    }

    public function testCopiesKeepBackendBehaviour(): void
    {
        $marker = 'acli-'.bin2hex(random_bytes(3));

        // Tabelle ohne Elterndatensatz: ohne Positionsangabe.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_faq_category', '--operator=it-admin'], ['title' => $marker, 'headline' => $marker]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_faq_category', $json['id']];

        // FAQ: onload_callback des Anlegens (ohne ID) entfernt Metafelder; die Bearbeitung danach muss sie wieder haben.
        $faq = $this->sqlValue('SELECT f.id FROM tl_faq f JOIN tl_faq_category c ON c.id = f.pid WHERE c.jumpTo > 0 ORDER BY f.id LIMIT 1');
        [, $json] = $this->console(['agent:record:get', 'tl_faq', (string) $faq, '--palette', '--operator=it-admin']);
        $this->assertArrayHasKey('pageTitle', $json['record']);
        [$exit, $json] = $this->console(['agent:record:create', 'tl_faq', '--after='.$faq, '--operator=it-admin'], ['alias' => ''] + $json['record']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_faq', $json['id']];

        // Neue Seite: Contao legt einen Artikel an (prüft die ID strikt gegen new_records, wie aus der URL als Text).
        $page = $this->sqlValue("SELECT id FROM tl_page WHERE type = 'regular' AND pid > 0 ORDER BY id LIMIT 1");
        [, $json] = $this->console(['agent:record:get', 'tl_page', (string) $page, '--palette', '--operator=it-admin']);
        [$exit, $json] = $this->console(['agent:record:create', 'tl_page', '--after='.$page, '--operator=it-admin'], ['alias' => '', 'title' => $marker] + $json['record']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_page', $copy = $json['id']];
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_article WHERE pid = $copy"));
    }

    public function testList(): void
    {
        $source = $this->firstTextElement();
        $article = $this->sqlValue("SELECT pid FROM tl_content WHERE id = $source");

        [$exit, $json] = $this->console(['agent:record:list', 'tl_content', '--where=pid='.$article, '--where=ptable=tl_article', '--limit=1000']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertContains($source, array_column($json['rows'], 'id'));
        $this->assertSame((int) $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE pid = $article AND ptable = 'tl_article'"), $json['count']);
        $this->assertFalse($json['more']);

        [, $json] = $this->console(['agent:record:list', 'tl_content', '--fields=id,type,singleSRC', '--limit=1']);
        $this->assertSame([['id', 'type', 'singleSRC'], true], [array_keys($json['rows'][0]), $json['more']]);

        [$exit, $json] = $this->console(['agent:record:list', 'tl_member', '--limit=1']);
        $this->assertSame(0, $exit);
        $this->assertNotContains('password', array_keys($json['rows'][0]));

        [$exit, $json] = $this->console(['agent:record:list', 'tl_content', '--where=nope=1']);
        $this->assertSame([2, 'unknown_field'], [$exit, $json['code']]);

        [$exit, $json] = $this->console(['agent:record:list', 'tl_user']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
    }

    private function firstTextElement(): int
    {
        return (int) $this->sqlValue(
            "SELECT c.id FROM tl_content c JOIN tl_article a ON a.id = c.pid AND c.ptable = 'tl_article'
             JOIN tl_page p ON p.id = a.pid WHERE p.alias = 'content-elements' AND c.type = 'text' ORDER BY a.sorting, c.sorting LIMIT 1",
        );
    }
}
