<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * M4: Lebenszyklus eines Inhaltselements über den Backend-Speicherweg (Contao-Demo, Seite "content-elements").
 */
class RecordLifecycleTest extends IntegrationTestCase
{
    private const PAGE = 'content-elements.html';

    /** @var list<int> */
    private array $created = [];

    /** @var list<int> */
    private array $createdNews = [];

    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->marker = 'acli-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $id) {
            $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
        }

        foreach ($this->createdNews as $id) {
            $this->console(['agent:record:delete', 'tl_news', (string) $id, '--operator=it-admin']);
        }

        parent::tearDown();
    }

    public function testCreateMoveToggleDeleteUndo(): void
    {
        [$a, $b] = $this->firstTwoElements();

        // Anlegen zwischen A und B, sofort gespeichert (tstamp > 0) und mit Version.
        $this->http(self::PAGE);
        [$exit, $json] = $this->console(
            ['agent:record:create', 'tl_content', '--after='.$a, '--operator=it-admin'],
            ['type' => 'text', 'headline' => ['value' => $this->marker, 'unit' => 'h2'], 'text' => '<p>'.$this->marker.'</p>'],
        );
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertTrue($json['created']);
        $id = $this->created[] = $json['id'];

        $row = $this->sql("SELECT sorting, tstamp, invisible FROM tl_content WHERE id = $id")[0];
        $this->assertGreaterThan($this->sorting($a), (int) $row[0]);
        $this->assertLessThan($this->sorting($b), (int) $row[0]);
        $this->assertGreaterThan(0, (int) $row[1]);
        $this->assertSame('0', $row[2]);
        $this->assertSame(1, $json['version']);
        $this->assertStringContainsString($this->marker, $this->http(self::PAGE)[1], 'New element must be visible in the frontend');

        // Ausblenden und Einblenden über das Umschaltfeld, jeweils mit Version.
        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_content', (string) $id, '--hide', '--operator=it-admin']);
        $this->assertSame([0, ['invisible'], 2], [$exit, $json['changed'], $json['version']]);
        $this->assertStringNotContainsString($this->marker, $this->http(self::PAGE)[1], 'Hidden element must disappear from the frontend');

        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_content', (string) $id, '--show', '--operator=it-admin']);
        $this->assertSame([0, 3], [$exit, $json['version']]);
        $fingerprint = $json['fingerprint'];

        // Verschieben vor A.
        [$exit, $json] = $this->console(['agent:record:move', 'tl_content', (string) $id, '--before='.$a, '--operator=it-admin', '--if-match='.$fingerprint]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertLessThan($this->sorting($a), $this->sorting($id));

        // Veralteter Fingerabdruck: Konflikt, nichts geändert.
        $before = $this->sql("SELECT * FROM tl_content WHERE id = $id");
        [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin', '--if-match='.$fingerprint], ['cssID' => ['', 'x']]);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']]);
        $this->assertSame($before, $this->sql("SELECT * FROM tl_content WHERE id = $id"));

        // Version 2 (ausgeblendet) wiederherstellen.
        [$exit, $json] = $this->console(['agent:version:restore', 'tl_content', (string) $id, '2', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame('1', $this->sqlValue("SELECT invisible FROM tl_content WHERE id = $id"));

        [, $json] = $this->console(['agent:version:list', 'tl_content', (string) $id]);
        $this->assertSame([1, 2, 3], array_column($json['versions'], 'version'));
        $this->assertSame([2], array_column(array_filter($json['versions'], static fn ($v) => $v['active']), 'version'));

        // Löschen, Seite ohne das Element neu cachen, mit Original-ID wiederherstellen: es erscheint wieder.
        $this->console(['agent:record:visibility', 'tl_content', (string) $id, '--show', '--operator=it-admin']);
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $undoId = $json['undo_id'];
        $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE id = $id"));
        $this->assertSame($this->sqlValue("SELECT id FROM tl_user WHERE username = 'agent'"), $this->sqlValue("SELECT pid FROM tl_undo WHERE id = $undoId"));
        $this->warmCache(self::PAGE);
        $this->assertStringNotContainsString($this->marker, $this->http(self::PAGE)[1]);

        [$exit, $json] = $this->console(['agent:undo', (string) $undoId, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['tl_content' => [$id]], $json['restored']);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE id = $id"));
        $this->assertStringContainsString($this->marker, $this->http(self::PAGE)[1], 'Restored element must reappear in the frontend');
    }

    public function testDryRunCreateLeavesNoTrace(): void
    {
        [$a] = $this->firstTwoElements();
        $before = $this->traces($a);
        $this->warmCache(self::PAGE);

        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--after='.$a, '--operator=it-admin', '--dry-run'], ['type' => 'text', 'text' => '<p>dry</p>']);

        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([true, false, null], [$json['dry_run'], $json['created'], $json['id']]);
        $this->assertSame($before, $this->traces($a));
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http(self::PAGE)[0], 'A dry run must not invalidate the HTTP cache');
    }

    public function testRejectedCreateLeavesNoRecord(): void
    {
        [$a] = $this->firstTwoElements();
        $max = $this->sqlValue('SELECT MAX(id) FROM tl_content');

        // Ausgelassenes Pflichtfeld: Das Backend-Formular würde es leer mitschicken und ablehnen.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--after='.$a, '--operator=it-admin'], ['type' => 'text']);
        $this->assertSame([2, 'validation', 'mandatory'], [$exit, $json['code'], $json['fields']['text'] ?? null], json_encode($json));

        // Pflichtverweis ohne Auswahl steht auf 0; der Picker im Backend lehnt das ab.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--after='.$a, '--operator=it-admin'], ['type' => 'alias']);
        $this->assertSame([2, 'validation', 'mandatory'], [$exit, $json['code'], $json['fields']['cteAlias'] ?? null], json_encode($json));

        // Geschlossene Tabelle: Contao legt nichts an.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_undo', '--into=1', '--operator=it-admin'], ['fromTable' => 'tl_content']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));

        // Elterntabelle, die nicht zum Backend-Modul passt (Archiv statt News).
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into=1', '--ptable=tl_news_archive', '--operator=it-admin'], ['type' => 'text', 'text' => '<p>x</p>']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], json_encode($json));

        // Tabelle ohne Elternspalte: keine Position möglich.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_log', '--into=1', '--operator=it-admin'], ['text' => 'x']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], json_encode($json));

        $this->assertSame($max, $this->sqlValue('SELECT MAX(id) FROM tl_content'));
    }

    public function testMoveGuards(): void
    {
        [$a, $b] = $this->firstTwoElements();
        $sorting = $this->sorting($a);

        [$exit, $json] = $this->console(['agent:record:move', 'tl_content', (string) $a, '--after='.$a, '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);

        [$exit, $json] = $this->console(['agent:record:move', 'tl_content', (string) $a, '--after='.$b, '--operator=it-norights']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        $this->assertSame($sorting, $this->sorting($a));

        // Seite in die eigene Unterseite: Contao erkennt den Zirkelbezug, nichts wird verschoben.
        [$page, $child] = $this->sql("SELECT p.id, c.id FROM tl_page p JOIN tl_page c ON c.pid = p.id WHERE p.type = 'regular' ORDER BY p.id, c.sorting LIMIT 1")[0];
        $parent = $this->sqlValue("SELECT pid FROM tl_page WHERE id = $page");
        [$exit, $json] = $this->console(['agent:record:move', 'tl_page', $page, '--into='.$child, '--operator=it-admin']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], json_encode($json));
        $this->assertSame($parent, $this->sqlValue("SELECT pid FROM tl_page WHERE id = $page"));
    }

    public function testNewsVisibilityUsesPublishedField(): void
    {
        $news = (int) $this->sqlValue("SELECT id FROM tl_news WHERE published = '1' ORDER BY id LIMIT 1");
        $featured = $this->sqlValue("SELECT featured FROM tl_news WHERE id = $news");

        // tl_news hat zwei Umschaltfelder; featured steht vor published.
        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_news', (string) $news, '--hide', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        [$published, $stillFeatured] = $this->sql("SELECT published, featured FROM tl_news WHERE id = $news")[0];
        $this->assertSame([false, $featured], [(bool) $published, $stillFeatured]);

        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_news', (string) $news, '--show', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['1', $featured], $this->sql("SELECT published, featured FROM tl_news WHERE id = $news")[0]);
    }

    public function testNewsDeleteAndUndo(): void
    {
        $news = (int) $this->sqlValue("SELECT id FROM tl_news WHERE published = '1' ORDER BY id LIMIT 1");
        $before = $this->sql("SELECT (SELECT COUNT(*) FROM tl_news WHERE id = $news), (SELECT COUNT(*) FROM tl_content WHERE ptable = 'tl_news' AND pid = $news)");

        [$exit, $json] = $this->console(['agent:record:delete', 'tl_news', (string) $news, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));

        // Die Cache-Callbacks der News (Sitemap) brauchen den wiederhergestellten Datensatz.
        [$exit, $json] = $this->console(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame($before, $this->sql("SELECT (SELECT COUNT(*) FROM tl_news WHERE id = $news), (SELECT COUNT(*) FROM tl_content WHERE ptable = 'tl_news' AND pid = $news)"));
    }

    public function testUndoGuards(): void
    {
        [$a] = $this->firstTwoElements();
        [, $json] = $this->console(['agent:record:create', 'tl_content', '--after='.$a, '--operator=it-admin'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>']);
        $id = $this->created[] = $json['id'];
        [, $json] = $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-admin']);
        $undoId = $json['undo_id'];

        // Fremder Eintrag: Wiederherstellen darf nur, wer gelöscht hat, oder ein Admin.
        [$exit, $json] = $this->console(['agent:undo', (string) $undoId, '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);

        // Original-ID inzwischen vergeben: Konflikt, der Undo-Eintrag bleibt.
        $this->sql("INSERT INTO tl_content (id, pid, ptable, type) VALUES ($id, 0, 'tl_article', 'text')");
        [$exit, $json] = $this->console(['agent:undo', (string) $undoId, '--operator=it-admin']);
        $this->sql("DELETE FROM tl_content WHERE id = $id");
        $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_undo WHERE id = $undoId"));

        [$exit, $json] = $this->console(['agent:undo', (string) $undoId, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));

        // Backend-Benutzer bleiben auch über tl_undo gesperrt.
        $agent = $this->sqlValue("SELECT id FROM tl_user WHERE username = 'agent'");
        $data = addslashes(serialize(['tl_user' => [['id' => 999999, 'username' => $this->marker]]]));
        $this->sql("INSERT INTO tl_undo (pid, tstamp, fromTable, query, affectedRows, data) VALUES ($agent, UNIX_TIMESTAMP(), 'tl_user', '', 1, '$data')");
        $userUndo = (string) $this->sqlValue('SELECT MAX(id) FROM tl_undo');
        [$exit, $json] = $this->console(['agent:undo', $userUndo, '--operator=it-admin']);
        $this->sql("DELETE FROM tl_undo WHERE id = $userUndo");
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        $this->assertSame('0', $this->sqlValue('SELECT COUNT(*) FROM tl_user WHERE id = 999999'));
    }

    public function testEditorAppendsToNews(): void
    {
        $news = (int) $this->sqlValue('SELECT id FROM tl_news ORDER BY id LIMIT 1');
        $last = $this->sqlValue("SELECT MAX(sorting) FROM tl_content WHERE ptable = 'tl_news' AND pid = $news") ?? '0';

        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$news, '--ptable=tl_news', '--operator=it-editor'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>']);

        $this->assertSame(0, $exit, json_encode($json));
        $id = $this->created[] = $json['id'];
        $this->assertSame(['tl_news', (string) $news], $this->sql("SELECT ptable, pid FROM tl_content WHERE id = $id")[0]);
        $this->assertGreaterThan((int) $last, $this->sorting($id));
        $this->assertStringContainsString('do=news', (string) $this->sqlValue("SELECT editUrl FROM tl_version WHERE fromTable = 'tl_content' AND pid = $id"));

        // Die eigene Löschung darf der Redakteur wiederherstellen.
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_content', (string) $id, '--operator=it-editor']);
        $this->assertSame(0, $exit, json_encode($json));
        [$exit, $json] = $this->console(['agent:undo', (string) $json['undo_id'], '--operator=it-editor']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE id = $id"));
    }

    public function testRestoreChecksTheRightsOnTheRestoredState(): void
    {
        $news = (int) $this->sqlValue('SELECT id FROM tl_news ORDER BY id LIMIT 1');

        // Elementtyp swiper hat die Redakteursgruppe nicht freigegeben; der heutige Typ text schon.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$news, '--ptable=tl_news', '--operator=it-admin'], ['type' => 'swiper']);
        $this->assertSame(0, $exit, json_encode($json));
        $id = $this->created[] = $json['id'];
        $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>']);
        $row = $this->sql("SELECT * FROM tl_content WHERE id = $id");

        foreach ([[], ['--dry-run']] as $flags) {
            [$exit, $json] = $this->console(['agent:version:restore', 'tl_content', (string) $id, '1', '--operator=it-editor', ...$flags]);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        }

        $this->assertSame($row, $this->sql("SELECT * FROM tl_content WHERE id = $id"), 'A denied restore must not change the record');

        // Gegenprobe: eine Version mit erlaubtem Typ stellt der Redakteur wieder her.
        $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['text' => '<p>changed</p>']);
        $this->ok(['agent:version:restore', 'tl_content', (string) $id, '2', '--operator=it-editor']);
        $this->assertSame('<p>'.$this->marker.'</p>', $this->sqlValue("SELECT text FROM tl_content WHERE id = $id"));
    }

    /**
     * Feldrechte und Filemounts am wiederhergestellten Stand einer Version: der Redakteur (h.lewis, Mount nur files/acli-test)
     * hat kein Feldrecht für tl_content.start, aber für singleSRC.
     */
    public function testRestoreAndUndoCheckFieldRightsAndFilemounts(): void
    {
        $news = (int) $this->sqlValue('SELECT id FROM tl_news ORDER BY id LIMIT 1');
        $outside = 'files/contaodemo/media/content-images/DSC_5276.jpg';
        $inside = 'files/acli-test/g/test.png';
        $id = $this->created[] = $this->ok(['agent:record:create', 'tl_content', '--into='.$news, '--ptable=tl_news', '--operator=it-admin'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>'])['id'];

        // Neue Datei außerhalb des Mounts: Exit 3, auch im Probelauf; innerhalb: gespeichert.
        foreach ([[], ['--dry-run']] as $flags) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_content', (string) $id, '--operator=it-editor', ...$flags], ['addImage' => true, 'singleSRC' => $outside]);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
            $this->assertStringContainsString('filemount', $json['error']);
        }

        $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-editor'], ['addImage' => true, 'singleSRC' => $inside]);

        // Version mit Datei außerhalb des Mounts (Admin), danach wieder innerhalb.
        $outsideVersion = $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['singleSRC' => $outside])['version'];
        // Schon gespeicherte Datei außerhalb des Mounts hindert ein Speichern anderer Felder nicht.
        $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-editor'], ['text' => '<p>'.$this->marker.' 2</p>']);
        $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['singleSRC' => $inside]);
        $startVersion = $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['start' => 1767258000])['version'];
        $this->ok(['agent:record:update', 'tl_content', (string) $id, '--operator=it-admin'], ['start' => '']);
        $row = $this->sql("SELECT * FROM tl_content WHERE id = $id");

        foreach ([[$outsideVersion, 'filemount'], [$startVersion, 'start']] as [$version, $reason]) {
            foreach ([[], ['--dry-run']] as $flags) {
                [$exit, $json] = $this->console(['agent:version:restore', 'tl_content', (string) $id, (string) $version, '--operator=it-editor', ...$flags]);
                $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
                $this->assertStringContainsString($reason, $json['error']);
            }
        }

        $this->assertSame($row, $this->sql("SELECT * FROM tl_content WHERE id = $id"), 'A denied restore must not change the record');

        // Gegenprobe: der Admin darf beides.
        $this->ok(['agent:version:restore', 'tl_content', (string) $id, (string) $startVersion, '--operator=it-admin']);

        // Undo stellt den eigenen Löscheintrag unverändert her, auch mit Werten in Feldern ohne Recht (Stand vor dem Löschen).
        $editor = $this->sqlValue("SELECT id FROM tl_user WHERE username = 'h.lewis'");
        $main = (int) $this->sqlValue('SELECT MAX(id) FROM tl_content') + 100;
        $data = addslashes(serialize(['tl_content' => [['id' => $main, 'pid' => $news, 'ptable' => 'tl_news', 'type' => 'text', 'tstamp' => 1, 'start' => '1767258000']]]));
        $this->sql("INSERT INTO tl_undo (pid, tstamp, fromTable, query, affectedRows, data) VALUES ($editor, UNIX_TIMESTAMP(), 'tl_content', '', 1, '$data')");
        $undoId = (string) $this->sqlValue('SELECT MAX(id) FROM tl_undo');

        try {
            $this->ok(['agent:undo', $undoId, '--operator=it-editor']);
            $this->created[] = $main;
            $this->assertSame('1767258000', $this->sqlValue("SELECT start FROM tl_content WHERE id = $main"));
        } finally {
            $this->sql("DELETE FROM tl_undo WHERE id = $undoId");
        }
    }

    public function testEditorUndoesAllowedParentWithChildren(): void
    {
        $archive = (int) $this->sqlValue('SELECT id FROM tl_news_archive ORDER BY id LIMIT 1');
        $news = $this->createdNews[] = $this->ok(['agent:record:create', 'tl_news', '--into='.$archive, '--operator=it-editor'], ['headline' => $this->marker])['id'];
        $child = $this->ok(['agent:record:create', 'tl_content', '--into='.$news, '--ptable=tl_news', '--operator=it-editor'], ['type' => 'text', 'text' => '<p>'.$this->marker.'</p>'])['id'];
        $undoId = $this->ok(['agent:record:delete', 'tl_news', (string) $news, '--operator=it-editor'])['undo_id'];

        // Die Kindzeile hängt an einer News, die vor dem Wiederherstellen fehlt: kein Grund zur Ablehnung.
        $json = $this->ok(['agent:undo', (string) $undoId, '--operator=it-editor']);
        $this->assertSame(['tl_news' => [$news], 'tl_content' => [$child]], $json['restored']);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE id = $child"));
    }

    public function testUndoRefusesForbiddenChildRowAndKeepsEntry(): void
    {
        $news = (int) $this->sqlValue('SELECT id FROM tl_news ORDER BY id LIMIT 1');
        $editor = $this->sqlValue("SELECT id FROM tl_user WHERE username = 'h.lewis'");
        $main = (int) $this->sqlValue('SELECT MAX(id) FROM tl_content') + 100;
        $child = $main + 1;

        // Hauptzeile ist erlaubt (text), die zweite Zeile nicht (swiper ist für die Redakteursgruppe nicht freigegeben).
        $data = addslashes(serialize(['tl_content' => [
            ['id' => $main, 'pid' => $news, 'ptable' => 'tl_news', 'type' => 'text', 'tstamp' => 1],
            ['id' => $child, 'pid' => $news, 'ptable' => 'tl_news', 'type' => 'swiper', 'tstamp' => 1],
        ]]));
        $this->sql("INSERT INTO tl_undo (pid, tstamp, fromTable, query, affectedRows, data) VALUES ($editor, UNIX_TIMESTAMP(), 'tl_content', '', 2, '$data')");
        $undoId = (string) $this->sqlValue('SELECT MAX(id) FROM tl_undo');

        try {
            [$exit, $json] = $this->console(['agent:undo', $undoId, '--operator=it-editor']);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
            $this->assertSame('0', $this->sqlValue("SELECT COUNT(*) FROM tl_content WHERE id IN ($main, $child)"), 'Nothing may be restored');
            $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_undo WHERE id = $undoId"), 'The undo entry must stay');
        } finally {
            $this->sql("DELETE FROM tl_undo WHERE id = $undoId");
        }
    }

    public function testInvalidPositionIsRejected(): void
    {
        [$a] = $this->firstTwoElements();

        foreach ([[], ['--after='.$a, '--before='.$a], ['--into=abc']] as $options) {
            [$exit, $json] = $this->console(['agent:record:create', 'tl_content', ...$options, '--operator=it-admin'], ['type' => 'text']);
            $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], implode(' ', $options));
        }
    }

    /**
     * @param list<string>                    $args
     * @param array<string, mixed>|null $stdin
     *
     * @return array<string, mixed>
     */
    private function ok(array $args, array|null $stdin = null): array
    {
        [$exit, $json] = $this->console($args, $stdin);
        $this->assertSame(0, $exit, json_encode($json));

        return $json;
    }

    /**
     * @return array{int, int}
     */
    private function firstTwoElements(): array
    {
        $ids = array_column($this->sql(
            "SELECT c.id FROM tl_content c JOIN tl_article a ON a.id = c.pid AND c.ptable = 'tl_article'
             JOIN tl_page p ON p.id = a.pid WHERE p.alias = 'content-elements' ORDER BY a.sorting, c.sorting LIMIT 2",
        ), 0);

        return [(int) $ids[0], (int) $ids[1]];
    }

    /**
     * @return list<list<string>> höchste Inhalts-, Versions- und Protokoll-ID, Reihenfolge im Artikel des Geschwisters
     */
    private function traces(int $sibling): array
    {
        return $this->sql(
            "SELECT (SELECT MAX(id) FROM tl_content), (SELECT MAX(id) FROM tl_version), (SELECT MAX(id) FROM tl_log),
             (SELECT GROUP_CONCAT(id, ':', sorting ORDER BY sorting) FROM tl_content WHERE ptable = 'tl_article'
              AND pid = (SELECT pid FROM tl_content WHERE id = $sibling))",
        );
    }

    private function sorting(int $id): int
    {
        return (int) $this->sqlValue("SELECT sorting FROM tl_content WHERE id = $id");
    }
}
