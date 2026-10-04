<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * T2: template:put und template:restore. Schalter wie im Browser (be.py, SwitchFormTrait), Nachweise unabhängig:
 * sha256sum und stat im Container, Frontend per curl (Startseite unter Root-Seite 1, cache=86400, vorher gewärmt),
 * tl_log per SQL. Geschrieben werden nur templates/mod_article.html.twig (Demo, rendert jeden Artikel der Startseite)
 * und die Fixture templates/event_upcoming.html5 (Kopie des Kern-Templates, Modus 0640; rendert die Terminliste der
 * Startseite; Anlegen und Entfernen mit cache:clear); tearDown stellt den Ausgangsstand byte-gleich her und entfernt Fixtures und die Sicherungen der Tests.
 */
class TemplateWriteTest extends IntegrationTestCase
{
    use SwitchFormTrait;

    private const KEY = 'agentBridgeTemplatesUntil';

    private const ADMIN = '.acli-rsce-user';

    private const TWIG = 'templates/mod_article.html.twig';

    private const HTML5 = 'templates/event_upcoming.html5';

    private const FIX = 'templates/acli-t2';

    /** Vorhandenes .html5 der RSCE-Tests (kein TAO), nur für Lint-Fehler: bleibt unverändert. */
    private const LINT_HTML5 = 'templates/rsce_acli_simple.html5';

    private const BACKUPS = 'var/agent-bridge/template-backups';

    private string $twigOriginal;

    private string $marker;

    /** Nur was der Test selbst angelegt hat, wird entfernt. */
    private bool $html5Created = false;

    private bool $bundlesCreated = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSwitchForm();
        $this->twigOriginal = (string) file_get_contents($this->dir.'/'.self::TWIG);
        $this->marker = 'acli-t2-'.bin2hex(random_bytes(4));
        $this->shell(
            'mkdir -p '.self::FIX.'/backend && cd '.self::FIX
            .' && printf "x" > x.php && printf "x" > rsce_x_config.php && printf "x" > rsce_x_compile.php && printf "x" > be_x.html5'
            .' && printf "x" > backend/b.html5 && printf "x" > Upper.html5 && printf "x" > x.tpl && printf "x" > plain.twig'
            .' && ln -sfn ../mod_article.html.twig link.html.twig && ln -sfn .. linkdir',
        );
        $this->shell('contao-console contao:automator purgePageCache');
    }

    protected function tearDown(): void
    {
        if (isset($this->format)) {
            $this->assertSame([0, []], $this->save(self::ADMIN, ['']), 'Could not clear the switch');
        }

        if (isset($this->twigOriginal)) {
            // Notweg, falls ein Test vor dem restore abbrach: Ausgangsstand von Hand, dann Caches wie die Bridge.
            if ($this->twigOriginal !== file_get_contents($this->dir.'/'.self::TWIG)) {
                file_put_contents($this->dir.'/'.self::TWIG, $this->twigOriginal);
                $this->shell('contao-console cache:clear');
            }

            $this->removeHtml5Fixture();
            $this->shell('cd '.self::FIX.' && rm -f x.php rsce_x_config.php rsce_x_compile.php be_x.html5 backend/b.html5 Upper.html5 x.tpl plain.twig link.html.twig linkdir && rmdir backend && cd .. && rmdir acli-t2');
            $this->shell('contao-console contao:automator purgePageCache');
            $this->assertSame($this->twigOriginal, file_get_contents($this->dir.'/'.self::TWIG));
            $this->assertSame('', $this->shell('find templates -name ".agent-*"'), 'Partial files left behind');
        }

        parent::tearDown();
    }

    public function testSwitchOffAndNonAdminsAreRefused(): void
    {
        $this->assertSame([0, []], $this->save(self::ADMIN, ['']));
        $sha = $this->sha(self::TWIG);

        foreach ([['agent:template:put', self::TWIG, '--dry-run'], ['agent:template:put', self::TWIG, '--expect-sha256='.$sha], ['agent:template:restore', '20261004T120000-0123abcd']] as $args) {
            [$exit, $json] = $this->console([...$args, '--operator=it-admin'], 'x');
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));
            $this->assertStringContainsString('switched off', $json['error']);
        }

        $this->open();

        foreach (['it-editor', 'it-norights', 'unknown'] as $operator) {
            [$exit, $json] = $this->console(['agent:template:put', self::TWIG, '--expect-sha256='.$sha, '--operator='.$operator], 'x');
            $this->assertSame([3, 'denied'], [$exit, $json['code']], $operator.' '.json_encode($json));
            [$exit] = $this->console(['agent:template:restore', '20261004T120000-0123abcd', '--operator='.$operator]);
            $this->assertSame(3, $exit, $operator);
        }

        $this->assertSame($sha, $this->sha(self::TWIG));
    }

    public function testBadPathsAndInputsExitTwo(): void
    {
        $this->open();
        $sha = $this->sha(self::TWIG);

        // templates/bundles/ mit gültigem Muster: abgewiesen über unwritableReason, nicht über das Muster.
        if (!file_exists($this->dir.'/templates/bundles')) {
            $this->shell('mkdir -p templates/bundles/acli && printf "x" > templates/bundles/acli/x.html.twig');
            $this->bundlesCreated = true;
            [$exit, $json] = $this->console(['agent:template:put', 'templates/bundles/acli/x.html.twig', '--expect-sha256='.$sha, '--operator=it-admin'], "x\n");
            $this->assertSame(2, $exit, json_encode($json));
            $this->assertStringContainsString('container rebuild', $json['error']);
        }

        // list/get: writable nur, wenn put den Pfad annähme.
        [, $list] = $this->console(['agent:template:list', '--operator=it-admin']);
        $writable = array_column($list['templates'], 'writable', 'path');
        $this->assertFalse($writable[self::FIX.'/Upper.html5']);
        $this->assertFalse($writable[self::FIX.'/be_x.html5']);
        $this->assertTrue($writable[self::TWIG]);

        foreach ([
            self::FIX.'/x.php', self::FIX.'/rsce_x_config.php', self::FIX.'/rsce_x_compile.php', self::FIX.'/x.tpl',
            self::FIX.'/plain.twig', self::FIX.'/Upper.html5', self::FIX.'/upper.html5', 'templates/X.HTML5',
            self::FIX.'/be_x.html5', self::FIX.'/backend/b.html5', 'templates/be_main.html5',
            'templates/bundles/ContaoCoreBundle/x.html.twig', 'templates/bundles/contaocorebundle/x.html.twig',
            self::FIX.'/link.html.twig', self::FIX.'/linkdir/mod_article.html.twig', 'templates/../files/x.html5',
            'Templates/mod_article.html.twig', 'templatesx/mod_article.html.twig', 'files/x.html5', '/etc/x.html5',
            'templates/does_not_exist.html5', self::FIX.'/nope/x.html5', 'templates/.twig-root', 'templates',
        ] as $path) {
            [$exit, $json] = $this->console(['agent:template:put', $path, '--expect-sha256='.$sha, '--operator=it-admin'], "x\n");
            $this->assertSame(2, $exit, $path.' '.json_encode($json));
        }

        // Ohne --expect-sha256 (außer im Probelauf), ungültige Prüfsumme, leerer Inhalt.
        foreach ([[[], "x\n"], [['--expect-sha256=abc'], "x\n"], [['--expect-sha256='.$sha], '']] as [$options, $stdin]) {
            [$exit, $json] = $this->console(['agent:template:put', self::TWIG, ...$options, '--operator=it-admin'], $stdin);
            $this->assertSame(2, $exit, json_encode($options).' '.json_encode($json));
        }

        // restore: nie ein Pfad, unbekannte Kennung.
        foreach (['../x', 'files/x.txt', self::TWIG, '20000101T000000-00000000'] as $id) {
            [$exit, $json] = $this->console(['agent:template:restore', $id, '--operator=it-admin']);
            $this->assertSame(2, $exit, $id.' '.json_encode($json));
        }

        $this->assertSame($sha, $this->sha(self::TWIG));
        $this->assertFileDoesNotExist($this->dir.'/'.self::FIX.'/does_not_exist.html5');
    }

    public function testLintErrorsAndWrongShaLeaveTheFileUnchanged(): void
    {
        $this->open();
        $backups = $this->shell('ls -A '.self::BACKUPS.' 2>/dev/null || true');

        foreach ([
            [self::LINT_HTML5, "<?php if ( ?>\n", 'syntax error'],
            [self::TWIG, "{% if %}\n", ''],
            // Erst beim Kompilieren erkannt (fehlendes Pflichtargument), wie lint:twig.
            [self::TWIG, "{{ 'x'|replace }}\n", 'from'],
            [self::TWIG, "{% extends '@Contao/acli_does_not_exist' %}\n", 'acli_does_not_exist'],
        ] as [$path, $content, $message]) {
            $sha = $this->sha($path);

            foreach ([['--dry-run'], ['--expect-sha256='.$sha]] as $options) {
                [$exit, $json] = $this->console(['agent:template:put', $path, ...$options, '--operator=it-admin'], $content);
                $this->assertSame([2, 'validation'], [$exit, $json['code']], $path.' '.json_encode($json));
                $this->assertStringContainsString($message, $json['error']);
            }

            $this->assertSame($sha, $this->sha($path), $path);
        }

        [$exit, $json] = $this->console(['agent:template:put', self::TWIG, '--expect-sha256='.str_repeat('0', 64), '--operator=it-admin'], $this->twigOriginal."{# x #}\n");
        $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
        [$exit] = $this->console(['agent:template:put', self::TWIG, '--dry-run', '--expect-sha256='.str_repeat('0', 64), '--operator=it-admin'], 'x');
        $this->assertSame(4, $exit);
        $this->assertSame($this->twigOriginal, file_get_contents($this->dir.'/'.self::TWIG));
        $this->assertSame($backups, $this->shell('ls -A '.self::BACKUPS.' 2>/dev/null || true'), 'A refused write left a backup');
    }

    /**
     * Exakter Name und daneben derselbe Name in anderer Schreibweise. Auf einem Dateisystem ohne Unterscheidung der
     * Groß-/Kleinschreibung (macOS-Mount der Testinstanzen) lassen sich beide nicht anlegen: dann übersprungen.
     */
    public function testNameCollisionInAnotherSpellingExitsTwo(): void
    {
        $this->open();
        if ('' !== $this->shell('cd '.self::FIX.' && ls dup.html5 DUP.html5 2>/dev/null || true')) {
            $this->markTestSkipped('dup.html5 or DUP.html5 already exists.');
        }
        $this->shell('cd '.self::FIX.' && printf a > dup.html5 && printf b > DUP.html5');

        try {
            if ('a' !== $this->shell('cat '.self::FIX.'/dup.html5')) {
                $this->markTestSkipped('The file system does not distinguish dup.html5 from DUP.html5.');
            }

            [$exit, $json] = $this->console(['agent:template:put', self::FIX.'/dup.html5', '--expect-sha256='.hash('sha256', 'a'), '--operator=it-admin'], "c\n");
            $this->assertSame(2, $exit, json_encode($json));
            $this->assertStringContainsString('another spelling', $json['error']);
            $this->assertSame('a', $this->shell('cat '.self::FIX.'/dup.html5'));
        } finally {
            $this->shell('cd '.self::FIX.' && rm -f dup.html5 DUP.html5');
        }
    }

    public function testHtml5PutShowsOnTheFrontendAndRestores(): void
    {
        // Fixture als vorhandenes Template: Kopie des Kern-Templates, danach Cache-Neuaufbau, damit es in Contaos
        // Template-Hierarchie steht (5.7 rendert sonst das Twig-Surrogat des Kerns; neue Dateien sind T2b).
        if (file_exists($this->dir.'/'.self::HTML5)) {
            $this->markTestSkipped(self::HTML5.' exists in the instance; the test does not touch it.');
        }

        $this->shell('cp vendor/contao/calendar-bundle/contao/templates/events/event_upcoming.html5 '.self::HTML5.' && chmod 640 '.self::HTML5);
        $this->html5Created = true;
        $this->shell('contao-console cache:clear');
        $this->open();
        $original = $this->shell('cat '.self::HTML5);
        $new = str_replace('<div class="event layout_upcoming', '<div data-acli="'.$this->marker.'" class="event layout_upcoming', $original);
        $this->assertNotSame($original, $new);
        $this->roundTrip(self::HTML5, $original, $new, '640');
    }

    public function testTwigPutShowsOnTheFrontendAndRestores(): void
    {
        $this->open();
        $new = str_replace('<div class="mod_article__inner">', '<div class="mod_article__inner" data-acli="'.$this->marker.'">', $this->twigOriginal);
        $this->assertNotSame($this->twigOriginal, $new);
        $this->roundTrip(self::TWIG, $this->twigOriginal, $new, '644');
    }

    private function roundTrip(string $path, string $original, string $new, string $mode): void
    {
        $sha = $this->sha($path);
        $stat = $this->shell('stat -c "%a %u %g" '.$path);
        $this->assertStringStartsWith($mode.' ', $stat);

        $this->warmCache('');
        $this->assertStringNotContainsString($this->marker, $this->http('')[1]);

        // Probelauf: Diff und Lint, nichts geschrieben.
        [$exit, $json] = $this->console(['agent:template:put', $path, '--dry-run', '--operator=it-admin'], $new);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([true, 'ok', $sha, hash('sha256', $new)], [$json['changed'], $json['lint'], $json['sha256Before'], $json['sha256After']]);
        $this->assertStringContainsString('+++ b/'.$path, $json['diff']);
        $this->assertStringContainsString($this->marker, $json['diff']);
        $this->assertSame($sha, $this->sha($path));
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http('')[0], 'The dry run must not clear the cache');

        [$exit, $json] = $this->console(['agent:template:put', $path, '--expect-sha256='.$sha, '--operator=it-admin'], $new);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$sha, hash('sha256', $new), $this->sha($path), $mode], [$json['sha256Before'], $json['sha256After'], $json['sha256After'], substr($json['mode'], 1)]);
        $this->assertSame($stat, $this->shell('stat -c "%a %u %g" '.$path), 'Mode, owner and group must stay');
        $this->assertSame(['opcache', 'twig', 'http'], array_keys($json['caches']));
        $this->assertSame('cleared', $json['caches']['http']);
        $id = $json['backup'];

        // Sicherung und Manifest unabhängig im Container.
        $manifest = json_decode($this->shell('cat '.self::BACKUPS.'/'.$id.'/manifest.json'), true);
        $this->assertSame([$id, $path, $sha, hash('sha256', $new), 'it-admin', null], [$manifest['id'], $manifest['path'], $manifest['sha256Before'], $manifest['sha256After'], $manifest['operator'], $manifest['restoredFrom']]);
        $this->assertSame($sha, $this->sha(self::BACKUPS.'/'.$id.'/before'));

        // Frontend: neu gerendert (miss) mit neuem Inhalt.
        [$head, $body] = $this->http('');
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $head);
        $this->assertTrue(str_contains($body, $this->marker), 'New content missing on the frontend: '.$head.substr_count($body, 'mod_article__inner'));

        // Protokoll mit Operator und Backend-Benutzer.
        $log = $this->sql("SELECT username, text FROM tl_log WHERE text LIKE '%".$path."%".$id."%' ORDER BY id DESC LIMIT 1");
        $this->assertSame('agent', $log[0][0] ?? null);
        $this->assertStringContainsString('operator "it-admin" changed template "'.$path.'"', html_entity_decode($log[0][1]));

        // Von Hand geändert: restore verweigert (Exit 4), nichts überschrieben.
        $this->shell('printf " " >> '.$path);
        [$exit, $json] = $this->console(['agent:template:restore', $id, '--operator=it-admin']);
        $this->assertSame([4, 'conflict'], [$exit, $json['code']], json_encode($json));
        $this->shell('truncate -s -1 '.$path);
        $this->assertSame(hash('sha256', $new), $this->sha($path));

        // restore: byte-gleich zurück, Rechte gleich, Frontend wieder alt, Sicherung des überschriebenen Stands.
        $this->warmCache('');
        [$exit, $json] = $this->console(['agent:template:restore', $id, '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$id, hash('sha256', $new), $sha], [$json['restoredFrom'], $json['sha256Before'], $json['sha256After']]);
        $this->assertSame($sha, $this->sha($path));
        $this->assertSame($original, $this->shell('cat '.$path));
        $this->assertSame($stat, $this->shell('stat -c "%a %u %g" '.$path));
        $this->assertSame($id, json_decode($this->shell('cat '.self::BACKUPS.'/'.$json['backup'].'/manifest.json'), true)['restoredFrom']);
        [$head, $body] = $this->http('');
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $head);
        $this->assertStringNotContainsString($this->marker, $body);

        // Ein zweites restore derselben Sicherung: die Datei ist nicht mehr im geschriebenen Stand.
        [$exit] = $this->console(['agent:template:restore', $id, '--operator=it-admin']);
        $this->assertSame(4, $exit);

        $this->shell('rm -r '.self::BACKUPS.'/'.$id.' '.self::BACKUPS.'/'.$json['backup']);
    }

    private function removeHtml5Fixture(): void
    {
        if ($this->html5Created) {
            $this->shell('rm '.self::HTML5.' && contao-console cache:clear');
            $this->html5Created = false;
        }

        if ($this->bundlesCreated) {
            $this->shell('rm templates/bundles/acli/x.html.twig && rmdir templates/bundles/acli templates/bundles');
            $this->bundlesCreated = false;
        }
    }

    private function open(): void
    {
        $this->assertSame([0, []], $this->save(self::ADMIN, [date($this->format, time() + 86400)]));
    }

    private function shell(string $command): string
    {
        $out = $this->exec(['ddev', 'exec', 'bash', '-c', $command], null, $exit);
        $this->assertSame(0, $exit, $command.': '.$out);

        return $out;
    }

    private function sha(string $path): string
    {
        return explode(' ', trim($this->shell('sha256sum '.escapeshellarg($path))))[0];
    }
}
