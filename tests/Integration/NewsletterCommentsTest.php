<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * Newsletter (contao/newsletter-bundle), Kommentare (contao/comments-bundle) und Hintergrundaufträge (tl_job, nur Contao 5.7):
 * Kein Agentenweg versendet einen Newsletter und kein Statusfeld (sent, date, notified, notifiedReply) ist schreibbar;
 * Abonnenten sind nur lesbar; Sperrliste und Kommentar-Abonnenten sind weder les- noch schreibbar; Kommentare melden und
 * verlangen --force, wenn das Speichern Abonnenten benachrichtigt. Nachweise per SELECT, CHECKSUM TABLE, tl_message_queue und
 * Mailpit; nur Adressen @example.test. Der Test stellt Zeilen, Versionen, Rechte und Mailpit-Nachrichten selbst wieder her.
 *
 * Gegenproben (von Hand, je Regel): READ_ONLY_TABLES ohne tl_newsletter_recipients → testRecipientsAreReadOnly… rot;
 * UNREADABLE_TABLES ohne tl_newsletter_deny_list bzw. tl_comments_notify → testDenyListAndSubscribersAreUntouchable rot;
 * MAIL_TABLES ohne tl_comments bzw. assertNoMails() ohne Wirkung → testCommentMailsNeedForce rot; tl_comments nicht in
 * DcAgent::FULL_DRY_RUN_TABLES → die Antwort im Probelauf zählt die Antwort-Mail nicht (testCommentMailsNeedForce rot);
 * STATE_FIELDS leer → testVersionRestoreKeepsStateFields rot; READABLE_WITHOUT_INPUT ohne tl_job → testJobsAreReadOnly rot.
 */
class NewsletterCommentsTest extends IntegrationTestCase
{
    private const SUBSCRIBER = 'acli-nc-abo@example.test';

    /** @var list<string> Zeilen, die der Test anlegt (DELETE-Anweisungen, rückwärts ausgeführt) */
    private array $cleanup = [];

    /** @var array<string, array{string, string, string}> Schlüssel => [UPDATE-Anfang, Bedingung, HEX des Ausgangswerts] */
    private array $rights = [];

    /** @var list<list<string>> */
    private array $comments = [];

    private int $versionMax;

    private int $undoMax;

    /** @var list<string> */
    private array $activeVersions;

    private int $queue;

    private int $mails;

    protected function setUp(): void
    {
        parent::setUp();

        if ([] === $this->sql("SHOW TABLES LIKE 'tl_newsletter_channel'") || [] === $this->sql("SHOW TABLES LIKE 'tl_comments'")) {
            $this->markTestSkipped('contao/newsletter-bundle and contao/comments-bundle are not installed.');
        }

        $this->comments = $this->sql('SELECT id, published, notified, notifiedReply, tstamp, TO_BASE64(comment), TO_BASE64(IFNULL(reply, \'\')), addReply FROM tl_comments WHERE id IN (1, 2) ORDER BY id');
        $this->versionMax = (int) $this->sqlValue('SELECT COALESCE(MAX(id), 0) FROM tl_version');
        $this->undoMax = (int) $this->sqlValue('SELECT COALESCE(MAX(id), 0) FROM tl_undo');
        $this->activeVersions = array_column($this->sql("SELECT id FROM tl_version WHERE active = 1 AND fromTable IN ('tl_comments', 'tl_newsletter', 'tl_newsletter_channel')"), 0);
        [$this->queue, $this->mails] = [$this->queueCount(), $this->mailpitCount()];
    }

    protected function tearDown(): void
    {
        if (isset($this->versionMax)) {
            foreach ($this->rights as [$target, $where, $hex]) {
                $this->sql("UPDATE $target".('' === $hex ? 'NULL' : "UNHEX('$hex')")." WHERE $where");
            }

            foreach (array_reverse($this->cleanup) as $query) {
                $this->sql($query);
            }

            foreach ($this->comments as [$id, $published, $notified, $notifiedReply, $tstamp, $comment, $reply, $addReply]) {
                $this->sql("UPDATE tl_comments SET published = $published, notified = $notified, notifiedReply = $notifiedReply, tstamp = $tstamp, addReply = $addReply, comment = FROM_BASE64('$comment'), reply = FROM_BASE64('$reply') WHERE id = $id");
            }

            $this->sql("DELETE FROM tl_version WHERE id > $this->versionMax");
            $this->sql('UPDATE tl_version SET active = '.([] === $this->activeVersions ? '0' : 'IF(id IN ('.implode(', ', array_map('intval', $this->activeVersions)).'), 1, 0)')." WHERE fromTable IN ('tl_comments', 'tl_newsletter', 'tl_newsletter_channel')");
            $this->sql("DELETE FROM tl_undo WHERE id > $this->undoMax");
            $this->sql("DELETE FROM tl_message_queue WHERE body LIKE '%".self::SUBSCRIBER."%'");
            $this->removeMails();
        }

        parent::tearDown();
    }

    /**
     * Nichts in den Agentenbefehlen und im MCP-Katalog ruft den Newsletter-Versand; die Befehlsliste kennt keinen.
     */
    public function testNoAgentCommandOrToolSendsNewsletters(): void
    {
        $sources = '';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            'php' === $file->getExtension() && $sources .= (string) file_get_contents($file->getPathname());
        }

        $this->assertDoesNotMatchRegularExpression('/Newsletter::send|sendNewsletter|NewsletterChannelModel|key=send|contao\.newsletter/i', $sources);

        $output = $this->exec(['ddev', 'exec', 'contao-console', 'list', 'agent', '--raw'], null, $exit);
        $this->assertSame(0, $exit);
        preg_match_all('/^(agent:\S+)/m', $output, $names);
        $this->assertGreaterThan(20, \count($names[1]));
        $this->assertSame([], array_values(array_filter($names[1], static fn (string $name): bool => 1 === preg_match('/newsletter|send|mail/', $name))));

        $tools = (string) file_get_contents(__DIR__.'/../../src/Mcp/ToolCatalog.php');
        $this->assertDoesNotMatchRegularExpression('/newsletter|send/i', $tools);
    }

    /**
     * Verteiler und Newsletter laufen über den normalen Weg; Versandstatus ist nicht schreibbar (Exit 2), nicht lesbar und
     * kein Filter; kein Aufruf (Probelauf und echt) löst Mails aus; version:restore lässt sent und date stehen.
     */
    public function testNewsletterWritesNeverSendAndKeepTheState(): void
    {
        $channel = $this->create('tl_newsletter_channel', [], ['title' => 'acli-nc-verteiler', 'sender' => 'acli@example.test']);
        $this->cleanup[] = "DELETE FROM tl_newsletter_channel WHERE id = $channel";
        $newsletter = $this->create('tl_newsletter', ['--into='.$channel], ['subject' => 'acli-nc-1', 'content' => '<p>Text</p>']);
        $this->cleanup[] = "DELETE FROM tl_newsletter WHERE id = $newsletter";

        [$exit, $json] = $this->console(['agent:record:update', 'tl_newsletter', (string) $newsletter, '--operator=it-admin'], ['subject' => 'acli-nc-2']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['subject'], $json['changed']);

        // Statusfelder: nie schreibbar (kein Eingabefeld), auch nicht beim Anlegen, im Probelauf oder als Filter.
        foreach (['sent' => true, 'date' => '1700000000'] as $field => $value) {
            foreach ([['agent:record:update', 'tl_newsletter', (string) $newsletter], ['agent:record:update', 'tl_newsletter', (string) $newsletter, '--dry-run'], ['agent:record:create', 'tl_newsletter', '--into='.$channel]] as $args) {
                [$exit, $json] = $this->console([...$args, '--operator=it-admin'], ['subject' => 'acli-nc-3', $field => $value]);
                $this->assertSame([2, 'not_in_palette'], [$exit, $json['code']], json_encode($json));
            }

            [$exit, $json] = $this->console(['agent:record:list', 'tl_newsletter', '--where='.$field.'=1']);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        }

        [$exit, $json] = $this->console(['agent:record:get', 'tl_newsletter', (string) $newsletter]);
        $this->assertSame(0, $exit);
        $this->assertArrayNotHasKey('sent', $json['record']);
        $this->assertArrayNotHasKey('date', $json['record']);

        // Version 1 ist der Stand vor dem Update; als „gesendet“ markiert (wie nach einem Versand im Backend) bleibt der Status.
        $this->sql("UPDATE tl_newsletter SET sent = 1, date = '1700000000' WHERE id = $newsletter");
        [$exit, $json] = $this->console(['agent:version:restore', 'tl_newsletter', (string) $newsletter, '1', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['subject'], $json['changed']);
        $this->assertSame(['sent', 'date'], $json['skipped_fields']);
        $this->assertSame([['acli-nc-1', '1', '1700000000']], $this->sql("SELECT subject, sent, date FROM tl_newsletter WHERE id = $newsletter"));

        // Löschen und Undo: wieder da, Status unverändert; nirgends eine Mail.
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_newsletter', (string) $newsletter, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        [$exit, $json] = $this->console(['agent:undo', (string) $json['undo_id'], '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([['acli-nc-1', '1', '1700000000']], $this->sql("SELECT subject, sent, date FROM tl_newsletter WHERE id = $newsletter"));

        // Verteiler mit Newsletter löschen: nur die Newsletter gehen mit (Kaskade), keine Abonnenten, keine Sperrliste.
        $hash = md5(self::SUBSCRIBER);
        $this->sql("INSERT INTO tl_newsletter_deny_list (pid, hash) VALUES ($channel, '$hash')");
        $this->cleanup[] = "DELETE FROM tl_newsletter_deny_list WHERE pid = $channel";
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_newsletter_channel', (string) $channel, '--operator=it-admin', '--dry-run']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['tl_newsletter' => 1], $json['cascade']);
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_newsletter_channel', (string) $channel, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['tl_newsletter' => 1], $json['cascade']);
        // Contao nimmt die Sperrliste nicht mit (sie ist keine ctable); die Zeile bleibt verwaist stehen und ist nicht erreichbar.
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_newsletter_deny_list WHERE pid = $channel"));

        // Nichts davon hat eine Mail erzeugt.
        $this->assertSame([$this->queue, $this->mails], [$this->queueCount(), $this->mailpitCount()]);
    }

    /**
     * Rechte des Redakteurs: ohne Modul verweigert, mit Modul und Verteilerrecht über den normalen Weg.
     */
    public function testEditorNeedsTheNewsletterModule(): void
    {
        $channel = $this->create('tl_newsletter_channel', [], ['title' => 'acli-nc-rechte', 'sender' => 'acli@example.test']);
        $this->cleanup[] = "DELETE FROM tl_newsletter_channel WHERE id = $channel";
        $newsletter = $this->create('tl_newsletter', ['--into='.$channel], ['subject' => 'acli-nc-r1', 'content' => '<p>Text</p>']);
        $this->cleanup[] = "DELETE FROM tl_newsletter WHERE id = $newsletter";

        foreach ([['agent:record:update', 'tl_newsletter', (string) $newsletter, '--dry-run'], ['agent:record:update', 'tl_newsletter_channel', (string) $channel, '--dry-run']] as $args) {
            foreach (['it-editor', 'it-norights'] as $operator) {
                [$exit, $json] = $this->console([...$args, '--operator='.$operator], ['subject' => 'x', 'title' => 'x']);
                $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
                $this->assertStringContainsString('newsletter', $json['error']);
            }
        }

        // Modul, Verteiler und Feldrecht (Contao 5 schließt Felder aus, solange sie nicht unter „fields“ stehen). Ohne das
        // Feldrecht verweigert Contao das Speichern.
        $this->grant('modules', 'newsletter');
        $this->grant('newsletters', (string) $channel);

        [$exit, $json] = $this->console(['agent:record:update', 'tl_newsletter', (string) $newsletter, '--operator=it-editor', '--dry-run'], ['subject' => 'acli-nc-r2']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        $this->grant('alexf', 'tl_newsletter::subject', 'tl_user_group', "name = 'Editors'");

        [$exit, $json] = $this->console(['agent:record:update', 'tl_newsletter', (string) $newsletter, '--operator=it-editor'], ['subject' => 'acli-nc-r2']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame('acli-nc-r2', $this->sqlValue("SELECT subject FROM tl_newsletter WHERE id = $newsletter"));

        // Löschen eines Verteilers braucht newsletterp=delete; ohne verweigert Contao.
        [$exit, $json] = $this->console(['agent:record:delete', 'tl_newsletter_channel', (string) $channel, '--operator=it-editor']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_newsletter_channel WHERE id = $channel"));
        $this->assertSame([$this->queue, $this->mails], [$this->queueCount(), $this->mailpitCount()]);
    }

    /**
     * Abonnenten: nur lesbar (E-Mail und Status wie bei tl_member), nichts schreibbar, Verteiler mit Abonnenten nicht löschbar,
     * auch nicht über Undo.
     */
    public function testRecipientsAreReadOnlyAndKeepTheChannel(): void
    {
        $channel = (int) $this->sqlValue('SELECT MIN(id) FROM tl_newsletter_channel');
        $recipient = (int) $this->sqlValue("SELECT MIN(id) FROM tl_newsletter_recipients WHERE pid = $channel");
        $this->assertGreaterThan(0, $recipient, 'Demo data: one subscriber');

        [$exit, $json] = $this->console(['agent:record:get', 'tl_newsletter_recipients', (string) $recipient]);
        $this->assertSame(0, $exit);
        $this->assertSame(['id', 'pid', 'tstamp', 'email', 'active'], array_keys($json['record']));
        // addedOn (Zeitpunkt der Anmeldung) hat kein Eingabefeld: verborgen, auch als Filter.
        [$exit, $json] = $this->console(['agent:record:list', 'tl_newsletter_recipients', '--where=addedOn=']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']]);
        // Die Tabelle hat in Contao 5 weder token noch IP; eine Erweiterung hätte kein Eingabefeld und bliebe verborgen.
        $this->assertSame([], $this->sql("SHOW COLUMNS FROM tl_newsletter_recipients WHERE Field REGEXP 'token|ip'"));

        $before = $this->state(['tl_newsletter_recipients', 'tl_newsletter_channel', 'tl_newsletter']);

        foreach ([
            'create' => [['agent:record:create', 'tl_newsletter_recipients', '--into='.$channel], ['email' => 'acli-nc-neu@example.test', 'active' => true]],
            'update' => [['agent:record:update', 'tl_newsletter_recipients', (string) $recipient], ['active' => false]],
            'update-dry-run' => [['agent:record:update', 'tl_newsletter_recipients', (string) $recipient, '--dry-run'], ['active' => false]],
            'delete' => [['agent:record:delete', 'tl_newsletter_recipients', (string) $recipient], null],
            'visibility' => [['agent:record:visibility', 'tl_newsletter_recipients', (string) $recipient, '--hide'], null],
            'move' => [['agent:record:move', 'tl_newsletter_recipients', (string) $recipient, '--into='.$channel], null],
            'version:restore' => [['agent:version:restore', 'tl_newsletter_recipients', (string) $recipient, '1'], null],
        ] as $name => [$args, $stdin]) {
            foreach (['it-admin', 'it-editor'] as $operator) {
                [$exit, $json] = $this->console([...$args, '--operator='.$operator], $stdin);
                $this->assertSame([3, 'denied'], [$exit, $json['code']], $name.' '.json_encode($json));
                $this->assertStringContainsString('read-only', $json['error'], $name);
            }
        }

        // Verteiler mit Abonnenten: Löschen verweigert (Probelauf und echt), nichts geändert, keine Undo-Zeile.
        foreach ([['--dry-run'], []] as $options) {
            [$exit, $json] = $this->console(['agent:record:delete', 'tl_newsletter_channel', (string) $channel, '--operator=it-admin', ...$options]);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
            $this->assertStringContainsString('tl_newsletter_recipients', $json['error']);
        }

        // Undo-Eintrag mit Abonnentenzeilen (z. B. im Backend gelöschter Verteiler): nicht herstellbar, Eintrag bleibt.
        $row = serialize(['tl_newsletter_channel' => [['id' => 999001, 'tstamp' => 1, 'title' => 'x']], 'tl_newsletter_recipients' => [['id' => 999002, 'pid' => 999001, 'tstamp' => 1, 'email' => 'acli-nc-undo@example.test']]]);
        $this->sql(\sprintf("INSERT INTO tl_undo (pid, tstamp, fromTable, data) VALUES ((SELECT id FROM tl_user WHERE username = 'agent'), UNIX_TIMESTAMP(), 'tl_newsletter_channel', FROM_BASE64('%s'))", base64_encode($row)));
        $undo = (int) $this->sqlValue('SELECT MAX(id) FROM tl_undo');
        [$exit, $json] = $this->console(['agent:undo', (string) $undo, '--operator=it-admin']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        $this->assertStringContainsString('tl_newsletter_recipients', $json['error']);
        $this->assertSame('1', $this->sqlValue("SELECT COUNT(*) FROM tl_undo WHERE id = $undo"));

        $this->assertSame($before, $this->state(['tl_newsletter_recipients', 'tl_newsletter_channel', 'tl_newsletter']));
        $this->assertSame([$this->queue, $this->mails], [$this->queueCount(), $this->mailpitCount()]);
    }

    /**
     * Sperrliste (Hashes von Adressen) und Kommentar-Abonnenten (Adressen, Abmelde-Schlüssel): weder lesen noch schreiben.
     */
    public function testDenyListAndSubscribersAreUntouchable(): void
    {
        $channel = (int) $this->sqlValue('SELECT MIN(id) FROM tl_newsletter_channel');
        $this->sql("INSERT INTO tl_newsletter_deny_list (pid, hash) VALUES ($channel, '".md5(self::SUBSCRIBER)."')");
        $this->cleanup[] = "DELETE FROM tl_newsletter_deny_list WHERE pid = $channel AND hash = '".md5(self::SUBSCRIBER)."'";
        $this->sql("INSERT INTO tl_comments_notify (tstamp, source, parent, name, email, url, addedOn, active, tokenRemove) VALUES (1, 'tl_news', 1, 'acli', '".self::SUBSCRIBER."', '/acli', '1', 1, 'acli-nc-schluessel')");
        $this->cleanup[] = "DELETE FROM tl_comments_notify WHERE email = '".self::SUBSCRIBER."'";

        $tables = ['tl_newsletter_deny_list', 'tl_comments_notify'];
        $before = $this->state($tables);

        foreach ($tables as $table) {
            $id = (int) $this->sqlValue("SELECT MAX(id) FROM $table");

            foreach ([
                'get' => [['agent:record:get', $table, (string) $id], null],
                'list' => [['agent:record:list', $table], null],
                'list-filter' => [['agent:record:list', $table, '--where=email=x'], null],
                'versions' => [['agent:version:list', $table, (string) $id], null],
            ] as $name => [$args, $stdin]) {
                [$exit, $json] = $this->console($args, $stdin);
                $this->assertSame([3, 'denied'], [$exit, $json['code']], $table.' '.$name.' '.json_encode($json));
                $this->assertStringNotContainsString(self::SUBSCRIBER, json_encode($json) ?: '');
            }

            foreach ([
                'create' => [['agent:record:create', $table], ['email' => 'acli-nc-neu@example.test']],
                'update' => [['agent:record:update', $table, (string) $id], ['email' => 'acli-nc-neu@example.test']],
                'update-dry-run' => [['agent:record:update', $table, (string) $id, '--dry-run'], ['email' => 'acli-nc-neu@example.test']],
                'delete' => [['agent:record:delete', $table, (string) $id], null],
                'visibility' => [['agent:record:visibility', $table, (string) $id, '--hide'], null],
                'move' => [['agent:record:move', $table, (string) $id, '--into=1'], null],
                'version:restore' => [['agent:version:restore', $table, (string) $id, '1'], null],
            ] as $name => [$args, $stdin]) {
                [$exit, $json] = $this->console([...$args, '--operator=it-admin'], $stdin);
                $this->assertSame([3, 'denied'], [$exit, $json['code']], $table.' '.$name.' '.json_encode($json));
                $this->assertStringNotContainsString(self::SUBSCRIBER, json_encode($json) ?: '');
            }

            $this->sql(\sprintf("INSERT INTO tl_undo (pid, tstamp, fromTable, data) VALUES ((SELECT id FROM tl_user WHERE username = 'agent'), UNIX_TIMESTAMP(), '%s', FROM_BASE64('%s'))", $table, base64_encode(serialize([$table => [['id' => 999003, 'pid' => 1, 'tstamp' => 1]]]))));
            [$exit, $json] = $this->console(['agent:undo', $this->sqlValue('SELECT MAX(id) FROM tl_undo') ?? '0', '--operator=it-admin']);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], $table.' undo '.json_encode($json));
        }

        $this->assertSame($before, $this->state($tables));
    }

    /**
     * Kommentare lesen: Name, Adresse und Text ja (wie die Mitgliederliste im Backend), IP, Zeit, Herkunft und
     * Benachrichtigungsmarken nie, auch nicht als Filter.
     */
    public function testCommentsHidePrivateColumns(): void
    {
        [$exit, $json] = $this->console(['agent:record:get', 'tl_comments', '1']);
        $this->assertSame(0, $exit);
        $this->assertSame(['id', 'tstamp', 'name', 'email', 'website', 'member', 'comment', 'addReply', 'author', 'reply', 'published'], array_keys($json['record']));
        $this->assertStringNotContainsString((string) $this->sqlValue('SELECT ip FROM tl_comments WHERE id = 1'), json_encode($json) ?: '');

        foreach (['ip', 'notified', 'notifiedReply', 'date', 'source', 'parent'] as $field) {
            [$exit, $json] = $this->console(['agent:record:list', 'tl_comments', '--where='.$field.'=1']);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], $field);
        }

        // Neu anlegen ist im Backend gesperrt (closed): Kommentare entstehen nur im Frontend.
        $count = $this->sqlValue('SELECT COUNT(*) FROM tl_comments');
        [$exit, $json] = $this->console(['agent:record:create', 'tl_comments', '--operator=it-admin'], ['name' => 'x', 'email' => 'acli@example.test', 'comment' => 'x']);
        $this->assertNotSame(0, $exit, json_encode($json));
        $this->assertSame($count, $this->sqlValue('SELECT COUNT(*) FROM tl_comments'));
    }

    /**
     * Kommentar freigeben oder beantworten benachrichtigt die Abonnenten. Ohne --force: Konflikt mit Anzahl, auch im Probelauf,
     * nichts gespeichert, nichts eingereiht. Mit --force: Probelauf zählt und verwirft, echt reiht ein (Mailpit nach dem Konsumieren).
     */
    public function testCommentMailsNeedForce(): void
    {
        // Mails aus früheren Läufen zuerst zustellen, damit die Zählung nur diese Mails sieht.
        $this->consume();
        [$this->queue, $this->mails] = [$this->queueCount(), $this->mailpitCount()];
        $this->sql("INSERT INTO tl_comments_notify (tstamp, source, parent, name, email, url, addedOn, active, tokenRemove) VALUES (1, 'tl_news', 1, 'acli', '".self::SUBSCRIBER."', '/acli', '1', 1, 'acli-nc-schluessel')");
        $this->cleanup[] = "DELETE FROM tl_comments_notify WHERE email = '".self::SUBSCRIBER."'";
        // Kommentar 1 (Nachricht 1): nicht freigegeben, mit Antwort, keine Benachrichtigung verschickt.
        $this->sql('UPDATE tl_comments SET published = 0, notified = 0, notifiedReply = 0, addReply = 1 WHERE id = 1');
        $state = fn (): array => $this->sql('SELECT published, notified, notifiedReply, tstamp, comment FROM tl_comments WHERE id = 1');
        $before = $state();

        // Freigeben: eine Mail für die Freigabe, eine für die Antwort. Ohne --force Konflikt (auch Probelauf), nichts verändert.
        foreach ([['--dry-run'], []] as $options) {
            [$exit, $json] = $this->console(['agent:record:visibility', 'tl_comments', '1', '--show', '--operator=it-admin', ...$options]);
            $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
            $this->assertSame(['mails' => '2'], $json['fields']);
            $this->assertSame($before, $state());
            $this->assertSame($this->queue, $this->queueCount());
        }

        // Probelauf mit --force: gezählt, nicht eingereiht, zurückgerollt.
        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_comments', '1', '--show', '--operator=it-admin', '--dry-run', '--force']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertTrue($json['dry_run']);
        $this->assertSame(2, $json['mails_triggered']);
        $this->assertSame($before, $state());
        $this->assertSame([$this->queue, $this->mails], [$this->queueCount(), $this->mailpitCount()]);

        // Echt mit --force: zwei Mails eingereiht, Marken gesetzt, Mailpit bekommt sie nach dem Konsumieren.
        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_comments', '1', '--show', '--operator=it-admin', '--force']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([2, 2, 0], [$json['mails_triggered'], $json['mails_queued'], $json['mails_sent']]);
        $this->assertSame([['1', '1', '1']], $this->sql('SELECT published, notified, notifiedReply FROM tl_comments WHERE id = 1'));
        $this->assertSame($this->queue + 2, $this->queueCount());
        $this->consume();
        $this->assertSame($this->mails + 2, $this->mailpitCount());
        $this->assertSame($this->queue, $this->queueCount());
        $this->assertSame([self::SUBSCRIBER, self::SUBSCRIBER], $this->mailpitRecipients(2));

        // Nur die Antwort: bearbeiten ohne Freigabe-Änderung benachrichtigt, solange notifiedReply fehlt.
        $this->sql('UPDATE tl_comments SET notifiedReply = 0 WHERE id = 1');
        $before = $state();

        foreach ([['--dry-run'], []] as $options) {
            [$exit, $json] = $this->console(['agent:record:update', 'tl_comments', '1', '--operator=it-admin', ...$options], ['reply' => '<p>acli-nc-antwort</p>']);
            $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
            $this->assertSame(['mails' => '1'], $json['fields']);
            $this->assertSame($before, $state());
        }

        [$exit, $json] = $this->console(['agent:record:update', 'tl_comments', '1', '--operator=it-admin', '--dry-run', '--force'], ['reply' => '<p>acli-nc-antwort</p>']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(1, $json['mails_triggered']);
        $this->assertSame($before, $state());

        // Gegenprobe: ohne Abonnenten kein Mail, kein --force nötig; mit Abonnent derselbe Aufruf wie oben wäre ein Konflikt.
        $this->sql('DELETE FROM tl_comments_notify WHERE email = \''.self::SUBSCRIBER.'\'');
        [$exit, $json] = $this->console(['agent:record:update', 'tl_comments', '1', '--operator=it-admin'], ['reply' => '<p>acli-nc-antwort</p>']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(0, $json['mails_triggered']);
        $this->assertSame($this->queue, $this->queueCount());

        // --force ohne Mails ist erlaubt (nur Tabellen mit Folgen nehmen die Option an, andere lehnen sie ab).
        [$exit, $json] = $this->console(['agent:record:update', 'tl_news', '7', '--operator=it-admin', '--dry-run', '--force'], ['teaser' => '<p>x</p>']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], json_encode($json));
        $this->assertStringContainsString('tl_comments', $json['error']);

        // Redakteur ohne Modul „comments“: verweigert.
        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_comments', '1', '--hide', '--operator=it-editor', '--dry-run']);
        $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
    }

    /**
     * Redakteur mit Modul „comments“ und Archivrecht (Nachrichten): bearbeitet Kommentare der Nachricht über den normalen Weg;
     * Mails verlangen --force wie beim Admin.
     */
    public function testEditorWithCommentsModuleNeedsForceForMails(): void
    {
        $this->grant('modules', 'comments');
        $this->grant('alexf', 'tl_comments::comment', 'tl_user_group', "name = 'Editors'");
        $this->grant('alexf', 'tl_comments::published', 'tl_user_group', "name = 'Editors'");
        $this->sql("INSERT INTO tl_comments_notify (tstamp, source, parent, name, email, url, addedOn, active, tokenRemove) VALUES (1, 'tl_news', 7, 'acli', '".self::SUBSCRIBER."', '/acli', '1', 1, 'acli-nc-schluessel')");
        $this->cleanup[] = "DELETE FROM tl_comments_notify WHERE email = '".self::SUBSCRIBER."'";

        // Kommentar 4 (Nachricht 7): schon benachrichtigt; Text bearbeiten ohne Mails.
        $text = (string) $this->sqlValue('SELECT comment FROM tl_comments WHERE id = 4');
        $this->cleanup[] = 'UPDATE tl_comments SET comment = FROM_BASE64(\''.base64_encode($text).'\') WHERE id = 4';
        [$exit, $json] = $this->console(['agent:record:update', 'tl_comments', '4', '--operator=it-editor'], ['comment' => '<p>acli-nc-redakteur</p>']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(0, $json['mails_triggered']);

        // Unpublish/publish: Freigabe benachrichtigt (notified steht auf 0 gesetzt), ohne --force Konflikt.
        $this->cleanup[] = 'UPDATE tl_comments SET published = 1, notified = 1 WHERE id = 4';
        $this->sql('UPDATE tl_comments SET published = 0, notified = 0 WHERE id = 4');
        [$exit, $json] = $this->console(['agent:record:visibility', 'tl_comments', '4', '--show', '--operator=it-editor']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
        $this->assertSame('0', $this->sqlValue('SELECT published FROM tl_comments WHERE id = 4'));
        $this->assertSame($this->queue, $this->queueCount());
    }

    /**
     * version:restore setzt notified und notifiedReply nicht zurück (sonst gingen Mails ein zweites Mal hinaus).
     */
    public function testVersionRestoreKeepsStateFields(): void
    {
        // Kommentar 2 (Inhaltselement 310) hat keine Abonnenten: Bearbeiten legt Version 1 (Stand davor) an und setzt notifiedReply.
        [$exit, $json] = $this->console(['agent:record:update', 'tl_comments', '2', '--operator=it-admin'], ['comment' => '<p>acli-nc-version</p>']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame('1', $this->sqlValue('SELECT notifiedReply FROM tl_comments WHERE id = 2'));
        $first = (string) $this->sqlValue("SELECT MIN(version) FROM tl_version WHERE fromTable = 'tl_comments' AND pid = 2 AND id > $this->versionMax");

        [$exit, $json] = $this->console(['agent:version:restore', 'tl_comments', '2', $first, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertContains('notifiedReply', $json['skipped_fields']);
        $this->assertSame('1', $this->sqlValue('SELECT notifiedReply FROM tl_comments WHERE id = 2'));
        $this->assertSame($this->queue, $this->queueCount());
    }

    /**
     * tl_job (Contao 5.7): nur lesbar; Art, Status und Zeitpunkt sichtbar, jobData, uuid und Besitzer nie (auch nicht als
     * Filter). Unter 5.3 gibt es die Tabelle nicht: not_found, Exit 2.
     */
    public function testJobsAreReadOnly(): void
    {
        if ([] === $this->sql("SHOW TABLES LIKE 'tl_job'")) {
            foreach ([['agent:record:list', 'tl_job'], ['agent:record:get', 'tl_job', '1'], ['agent:record:update', 'tl_job', '1', '--operator=it-admin'], ['agent:record:delete', 'tl_job', '1', '--operator=it-admin']] as $args) {
                [$exit, $json] = $this->console($args, 'agent:record:update' === $args[0] ? ['status' => 'x'] : null);
                $this->assertSame([2, 'not_found'], [$exit, $json['code']], json_encode($json));
            }

            return;
        }

        $this->sql("INSERT INTO tl_job (uuid, pid, tstamp, type, owner, status, public, jobData, createdAt) VALUES ('acli-nc-job-0000-0000-000000000001', 0, UNIX_TIMESTAMP(), 'contao.acli', 1, 'completed', 0, '{\"errors\":[\"acli-nc-geheim /var/www/x\"]}', UNIX_TIMESTAMP())");
        $this->cleanup[] = "DELETE FROM tl_job WHERE uuid = 'acli-nc-job-0000-0000-000000000001'";
        $job = (int) $this->sqlValue("SELECT id FROM tl_job WHERE uuid = 'acli-nc-job-0000-0000-000000000001'");

        [$exit, $json] = $this->console(['agent:record:get', 'tl_job', (string) $job]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(['id', 'pid', 'tstamp', 'type', 'status', 'createdAt'], array_keys($json['record']));
        $this->assertSame('completed', $json['record']['status']);
        $this->assertStringNotContainsString('acli-nc-geheim', json_encode($json) ?: '');

        foreach (['jobData', 'uuid', 'owner'] as $field) {
            foreach ([['agent:record:list', 'tl_job', '--fields='.$field], ['agent:record:list', 'tl_job', '--where='.$field.'=x']] as $args) {
                [$exit, $json] = $this->console($args);
                $this->assertSame([3, 'denied'], [$exit, $json['code']], $field.' '.json_encode($json));
            }
        }

        $before = $this->state(['tl_job']);

        foreach ([
            'create' => [['agent:record:create', 'tl_job'], ['status' => 'completed']],
            'update' => [['agent:record:update', 'tl_job', (string) $job], ['status' => 'failed']],
            'update-dry-run' => [['agent:record:update', 'tl_job', (string) $job, '--dry-run'], ['status' => 'failed']],
            'delete' => [['agent:record:delete', 'tl_job', (string) $job], null],
            'visibility' => [['agent:record:visibility', 'tl_job', (string) $job, '--hide'], null],
            'move' => [['agent:record:move', 'tl_job', (string) $job, '--into=1'], null],
            'version:restore' => [['agent:version:restore', 'tl_job', (string) $job, '1'], null],
        ] as $name => [$args, $stdin]) {
            [$exit, $json] = $this->console([...$args, '--operator=it-admin'], $stdin);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], $name.' '.json_encode($json));
            $this->assertStringContainsString('read-only', $json['error'], $name);
        }

        $this->assertSame($before, $this->state(['tl_job']));
    }

    /**
     * Suchindex und Favoriten: kein DC_Table (tl_search*): invalid_input; Favoriten nur eigene Zeilen schreibbar (Contao), kein Anlegen.
     */
    public function testSearchIndexAndFavorites(): void
    {
        foreach (['tl_search', 'tl_search_index'] as $table) {
            foreach ([['agent:record:list', $table], ['agent:record:get', $table, '1']] as $args) {
                [$exit, $json] = $this->console($args);
                $this->assertSame([2, 'invalid_input'], [$exit, $json['code']], $table);
            }
        }

        $own = (int) $this->sqlValue("SELECT id FROM tl_favorites WHERE user = (SELECT id FROM tl_user WHERE username = 'agent') LIMIT 1");
        $foreign = (int) $this->sqlValue("SELECT MIN(id) FROM tl_favorites WHERE user != (SELECT id FROM tl_user WHERE username = 'agent')");
        $this->assertGreaterThan(0, $foreign, 'Demo data: favorites of another user');
        $before = $this->state(['tl_favorites']);

        [$exit, $json] = $this->console(['agent:record:get', 'tl_favorites', (string) $foreign]);
        $this->assertSame(0, $exit);

        foreach ([['agent:record:update', 'tl_favorites', (string) $foreign], ['agent:record:delete', 'tl_favorites', (string) $foreign]] as $args) {
            [$exit, $json] = $this->console([...$args, '--operator=it-admin'], 'agent:record:update' === $args[0] ? ['title' => 'x'] : null);
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        }

        // Anlegen: Contao 5.3 Exit 3 (notCreatable); 5.7 legt einen Favoriten des Operators an.
        [$exit, $json] = $this->console(['agent:record:create', 'tl_favorites', '--operator=it-admin'], ['title' => 'acli-nc-fav3', 'url' => '/contao?do=page']);

        if (0 === $exit) {
            $this->cleanup[] = 'DELETE FROM tl_favorites WHERE id = '.(int) $json['id'];
            $this->assertSame($this->sqlValue("SELECT id FROM tl_user WHERE username = 'agent'"), $this->sqlValue('SELECT user FROM tl_favorites WHERE id = '.(int) $json['id']));
        } else {
            $this->assertSame([3, 'denied'], [$exit, $json['code']], json_encode($json));
        }

        $before = $this->state(['tl_favorites']);

        if (0 === $own) {
            $this->sql("INSERT INTO tl_favorites (pid, sorting, tstamp, user, title, url) VALUES (0, 999, 1, (SELECT id FROM tl_user WHERE username = 'agent'), 'acli-nc-fav', '/contao?do=page')");
            $own = (int) $this->sqlValue("SELECT MAX(id) FROM tl_favorites WHERE title = 'acli-nc-fav'");
            $this->cleanup[] = "DELETE FROM tl_favorites WHERE id = $own";
        }

        [$exit, $json] = $this->console(['agent:record:update', 'tl_favorites', (string) $own, '--operator=it-admin', '--dry-run'], ['title' => 'acli-nc-fav2']);
        $this->assertSame(0, $exit, json_encode($json));
    }

    /**
     * @param list<string>         $options
     * @param array<string, mixed> $values
     */
    private function create(string $table, array $options, array $values): int
    {
        [$exit, $json] = $this->console(['agent:record:create', $table, ...$options, '--operator=it-admin'], $values);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(0, $json['mails_triggered']);

        return (int) $json['id'];
    }

    /**
     * Rechte nur für diesen Test: ein Wert in die serialisierte Liste einer Benutzerspalte, danach byteweise zurück.
     */
    private function grant(string $column, string $value, string $table = 'tl_user', string $where = "username = 'h.lewis'"): void
    {
        $now = (string) $this->sqlValue("SELECT IFNULL(HEX($column), '') FROM $table WHERE $where");
        $this->rights["$table.$column"] ??= ["$table SET $column = ", $where, $now];
        $list = '' === $now ? [] : (array) unserialize((string) hex2bin($now));
        $this->sql("UPDATE $table SET $column = UNHEX('".bin2hex(serialize([...$list, $value]))."') WHERE $where");
    }

    /**
     * @param list<string> $tables
     *
     * @return list<list<string>> Prüfsumme und nächster AUTO_INCREMENT je Tabelle
     */
    private function state(array $tables): array
    {
        $quoted = "'".implode("', '", $tables)."'";

        return [...$this->sql('CHECKSUM TABLE '.implode(', ', $tables)), ...$this->sql("SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($quoted) ORDER BY TABLE_NAME")];
    }

    private function queueCount(): int
    {
        return (int) $this->sqlValue('SELECT COUNT(*) FROM tl_message_queue');
    }

    private function mailpitCount(): int
    {
        return (int) $this->mailpit('')['messages_count'];
    }

    /**
     * @return list<string> Empfänger der neuesten Mails
     */
    private function mailpitRecipients(int $limit): array
    {
        return array_map(static fn (array $message): string => (string) $message['To'][0]['Address'], \array_slice((array) $this->mailpit('?limit='.$limit)['messages'], 0, $limit));
    }

    private function consume(): void
    {
        $output = $this->exec(['ddev', 'exec', 'contao-console', 'messenger:consume', 'contao_prio_high', '--limit=5', '--time-limit=10'], null, $exit);
        $this->assertSame(0, $exit, $output);
    }

    /**
     * Die Mails dieses Tests aus Mailpit nehmen (Empfänger SUBSCRIBER); fremde bleiben.
     */
    private function removeMails(): void
    {
        $ids = array_column((array) $this->mailpit('/search?query='.rawurlencode('to:'.self::SUBSCRIBER))['messages'], 'ID');

        if ([] !== $ids) {
            $this->exec(['ddev', 'exec', 'curl', '-s', '-X', 'DELETE', '-H', 'Content-Type: application/json', '-d', json_encode(['IDs' => $ids], JSON_THROW_ON_ERROR), 'http://localhost:8025/api/v1/messages'], null, $exit);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function mailpit(string $query): array
    {
        $path = str_starts_with($query, '/search') ? 'http://localhost:8025/api/v1'.$query : 'http://localhost:8025/api/v1/messages'.$query;
        $output = $this->exec(['ddev', 'exec', 'curl', '-s', $path], null, $exit);
        $this->assertSame(0, $exit, $output);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}
