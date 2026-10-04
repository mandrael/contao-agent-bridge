<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * T2b: template:create und restore einer Neuanlage. Angelegt werden nur Dateien, die es in der Instanz nicht gibt
 * (sonst übersprungen): templates/event_upcoming.html5 (Terminliste der Startseite), templates/event_upcoming_acli.html5
 * (Kopie ohne stdin) und templates/content_element/text.html.twig (jedes Textelement der Startseite). Nachweise:
 * Datei und Manifest im Container, Frontend per curl (vorher fresh, nachher miss), tl_log per SQL. tearDown entfernt nur,
 * was der Test angelegt hat und noch liegt, schließt den Schalter und entfernt die Sicherungen der Tests.
 */
class TemplateCreateTest extends IntegrationTestCase
{
    use SwitchFormTrait;

    private const KEY = 'agentBridgeTemplatesUntil';

    private const ADMIN = '.acli-rsce-user';

    private const HTML5 = 'templates/event_upcoming.html5';

    private const COPY = 'templates/event_upcoming_acli.html5';

    private const TWIG = 'templates/content_element/text.html.twig';

    private const CORE_HTML5 = 'vendor/contao/calendar-bundle/contao/templates/events/event_upcoming.html5';

    private const BACKUPS = 'var/agent-bridge/template-backups';

    private string $marker;

    /** @var array<string, string> Pfad => sha256 des Angelegten; vor dem Aufruf eingetragen, tearDown entfernt nur genau das */
    private array $created = [];

    /** @var list<string> Sicherungen dieses Tests */
    private array $backups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSwitchForm();
        $this->marker = 'acli-t2b-'.bin2hex(random_bytes(4));

        foreach ([self::HTML5, self::COPY, self::TWIG] as $path) {
            if (file_exists($this->dir.'/'.$path)) {
                $this->markTestSkipped($path.' exists in the instance; the test does not touch it.');
            }
        }

        $this->shell('contao-console contao:automator purgePageCache');
    }

    protected function tearDown(): void
    {
        if (isset($this->format)) {
            $this->assertSame([0, []], $this->save(self::ADMIN, ['']), 'Could not clear the switch');
        }

        $left = [];

        foreach ($this->created as $path => $sha) {
            if (file_exists($this->dir.'/'.$path)) {
                // Nur entfernen, was genau so angelegt wurde; eine fremde Fassung bleibt (und fällt hier auf).
                $this->assertSame($sha, hash_file('sha256', $this->dir.'/'.$path), $path.' differs from what the test created; left in place');
                $left[] = $path;
            }
        }

        if ([] !== $left) {
            // Notweg nach einem Abbruch: Datei von Hand entfernen, Caches samt Hierarchie neu.
            $this->shell('rm '.implode(' ', $left).' && contao-console cache:clear');
        }

        if ([] !== $this->backups) {
            // Eine als „removed“ bewahrte fremde Fassung nie wegräumen: Test schlägt fehl, Sicherung bleibt.
            $kept = $this->shell('cd '.self::BACKUPS.' && ls -d '.implode(' ', array_map(static fn (string $id): string => $id.'/removed', $this->backups)).' 2>/dev/null || true');
            $this->assertSame('', $kept, 'Backup keeps a foreign version; left in place');
            $this->shell('cd '.self::BACKUPS.' && rm -r '.implode(' ', $this->backups));
        }

        if (isset($this->marker)) {
            $this->shell('contao-console contao:automator purgePageCache');
            $this->assertSame('', $this->shell('find templates -name ".agent-*"'), 'Partial files left behind');
        }

        parent::tearDown();
    }

    public function testRefusals(): void
    {
        $this->assertSame([0, []], $this->save(self::ADMIN, ['']));
        [$exit, $json] = $this->console(['agent:template:create', self::HTML5, '--from=event_upcoming', '--operator=it-admin'], 'x');
        $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], json_encode($json));

        $this->open();

        foreach (['it-editor', 'it-norights'] as $operator) {
            [$exit, $json] = $this->console(['agent:template:create', self::HTML5, '--from=event_upcoming', '--operator='.$operator], 'x');
            $this->assertSame([3, 'denied'], [$exit, $json['code'] ?? null], $operator.' '.json_encode($json));
        }

        $backups = $this->shell('ls -A '.self::BACKUPS.' 2>/dev/null || true');

        foreach ([
            // Datei existiert: put benutzen.
            ['templates/mod_article.html.twig', 'mod_article', 'template:put'],
            ['templates/rsce_acli_simple.html5', 'rsce_acli_simple', 'template:put'],
            // --from: unbekannt, Pfad, fehlt.
            ['templates/acli_does_not_exist.html5', 'acli_does_not_exist', 'no core template'],
            [self::HTML5, '../event_upcoming', 'never a path'],
            [self::HTML5, 'vendor/contao/x', 'never a path'],
            [self::HTML5, '', '--from is required'],
            // Name nicht abgeleitet, Ordner nicht von Contao durchsucht bzw. nicht vorhanden, Muster.
            ['templates/acli_other.html5', 'event_upcoming', 'named event_upcoming.html5'],
            ['templates/content_element/event_upcoming.html5', 'event_upcoming', 'theme template folder'],
            ['templates/acli-nope/event_upcoming.html5', 'event_upcoming', 'does not exist'],
            ['templates/Event_upcoming.html5', 'event_upcoming', 'lower case'],
            ['templates/be_acli.html5', 'be_acli', 'backend'],
            ['templates/event_upcoming.php', 'event_upcoming', 'lower case'],
            ['templates/content_element/acli.html.twig', 'content_element/text', 'variant'],
        ] as [$path, $from, $message]) {
            [$exit, $json] = $this->console(['agent:template:create', $path, ...('' === $from ? [] : ['--from='.$from]), '--operator=it-admin'], "x\n");
            $this->assertSame(2, $exit, $path.' '.$from.' '.json_encode($json));
            $this->assertStringContainsString($message, $json['error'], $path);
        }

        // Lint-Fehler: nichts angelegt, auch im Probelauf, keine Teildatei.
        foreach ([[self::HTML5, 'event_upcoming', "<?php if ( ?>\n", 'syntax error'], [self::TWIG, 'content_element/text', "{% extends '@Contao/acli_does_not_exist.html.twig' %}\n", 'acli_does_not_exist']] as [$path, $from, $content, $message]) {
            foreach ([[], ['--dry-run']] as $options) {
                [$exit, $json] = $this->console(['agent:template:create', $path, '--from='.$from, ...$options, '--operator=it-admin'], $content);
                $this->assertSame(2, $exit, $path.' '.json_encode($json));
                $this->assertStringContainsString($message, $json['error'], $path);
                $this->assertFileDoesNotExist($this->dir.'/'.$path);
            }
        }

        // Neue Variantenkennung (nicht in der Hierarchie): Lint über den nächsten bekannten Namen.
        $variant = 'templates/content_element/text/acli.html.twig';
        [$exit, $json] = $this->console(['agent:template:create', $variant, '--from=content_element/text', '--dry-run', '--operator=it-admin'], "{% extends '@Contao/content_element/text.html.twig' %}\n");
        $this->assertSame([0, 'ok'], [$exit, $json['lint'] ?? null], json_encode($json));
        [$exit, $json] = $this->console(['agent:template:create', $variant, '--from=content_element/text', '--operator=it-admin'], "{% extends '@Contao/content_element/text.html.twig' %}\n{% if %}\n");
        $this->assertSame([2, 'validation'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertFileDoesNotExist($this->dir.'/'.$variant);

        $this->assertSame($backups, $this->shell('ls -A '.self::BACKUPS.' 2>/dev/null || true'), 'A refused create left a backup');
    }

    public function testCreateHtml5OverridesTheCoreOnTheStartPageAndRestoreRemovesIt(): void
    {
        $this->open();
        $core = $this->shell('cat '.self::CORE_HTML5);
        $new = str_replace('<div class="event layout_upcoming', '<div data-acli="'.$this->marker.'" class="event layout_upcoming', $core);
        $this->assertNotSame($core, $new);
        $this->roundTrip(self::HTML5, 'event_upcoming', $new, 'class="event layout_upcoming');
    }

    public function testCreateTwigOverridesTheCoreOnTheStartPage(): void
    {
        $this->open();
        $new = "{% extends '@Contao/content_element/text.html.twig' %}\n{% block content %}<i data-acli=\"".$this->marker."\"></i>{{ parent() }}{% endblock %}\n";
        $this->roundTrip(self::TWIG, 'content_element/text', $new, 'class="content-text');
    }

    public function testCreateWithoutStdinCopiesTheCoreTemplate(): void
    {
        $this->open();
        $this->created[self::COPY] = $this->sha(self::CORE_HTML5);
        [$exit, $json] = $this->console(['agent:template:create', self::COPY, '--from=event_upcoming', '--operator=it-admin']);
        $this->track($json);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame(self::CORE_HTML5, $json['from']);
        $this->assertSame($this->sha(self::CORE_HTML5), $this->sha(self::COPY));

        [$exit, $json] = $this->console(['agent:template:restore', $json['backup'], '--operator=it-admin']);
        $this->track($json);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertFileDoesNotExist($this->dir.'/'.self::COPY);
    }

    private function roundTrip(string $path, string $from, string $new, string $core): void
    {
        $this->warmCache('');
        $count = substr_count($this->http('')[1], $core);
        $this->assertGreaterThan(0, $count);
        $this->assertStringNotContainsString($this->marker, $this->http('')[1]);

        // Probelauf: nichts angelegt, Cache unberührt.
        [$exit, $json] = $this->console(['agent:template:create', $path, '--from='.$from, '--dry-run', '--operator=it-admin'], $new);
        $this->assertSame([0, true, 'ok'], [$exit, $json['dryRun'] ?? null, $json['lint'] ?? null], json_encode($json));
        $this->assertFileDoesNotExist($this->dir.'/'.$path);
        $this->assertMatchesRegularExpression('/contao-cache: fresh/i', $this->http('')[0]);

        $this->created[$path] = hash('sha256', $new);
        [$exit, $json] = $this->console(['agent:template:create', $path, '--from='.$from, '--operator=it-admin'], $new);
        $this->track($json);
        $this->assertSame(0, $exit, json_encode($json));
        $id = $json['backup'];
        $this->assertSame([true, null, hash('sha256', $new), $this->sha($path)], [$json['created'], $json['sha256Before'], $json['sha256After'], $json['sha256After']]);
        $this->assertSame('rebuilt', $json['caches']['hierarchy']);
        $this->assertSame(substr($json['mode'], 1), trim($this->shell('stat -c "%a" '.$path)));

        // Manifest: Neuanlage ohne Vorgänger, keine Datei „before“.
        $manifest = json_decode($this->shell('cat '.self::BACKUPS.'/'.$id.'/manifest.json'), true);
        $this->assertSame([$path, null, hash('sha256', $new), 'it-admin'], [$manifest['path'], $manifest['sha256Before'], $manifest['sha256After'], $manifest['operator']]);
        $this->assertSame('', $this->shell('ls '.self::BACKUPS.'/'.$id.' | grep -v manifest.json || true'));

        // Frontend: die neue Datei überschreibt den Kern.
        [$head, $body] = $this->http('');
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $head);
        $this->assertTrue(str_contains($body, $this->marker), 'New template missing on the frontend: '.$head);

        $log = $this->sql("SELECT username, text FROM tl_log WHERE text LIKE '%".$path."%".$id."%' ORDER BY id DESC LIMIT 1");
        $this->assertSame('agent', $log[0][0] ?? null);
        $this->assertStringContainsString('operator "it-admin" created template "'.$path.'"', html_entity_decode($log[0][1]));

        // Noch einmal anlegen: existiert, also put.
        [$exit, $json] = $this->console(['agent:template:create', $path, '--from='.$from, '--operator=it-admin'], $new);
        $this->assertSame(2, $exit, json_encode($json));

        // Nach create von Hand geändert: restore verweigert (Exit 4), die Bytes bleiben.
        $this->shell('printf " " >> '.$path);
        $changed = $this->sha($path);
        [$exit, $json] = $this->console(['agent:template:restore', $id, '--operator=it-admin']);
        $this->track($json);
        $this->assertSame([4, 'conflict'], [$exit, $json['code'] ?? null], json_encode($json));
        $this->assertSame($changed, $this->sha($path));
        $this->shell('truncate -s -1 '.$path);
        $this->assertSame(hash('sha256', $new), $this->sha($path));

        // restore entfernt die Datei; die Seite zeigt wieder den Kern.
        $this->warmCache('');
        [$exit, $json] = $this->console(['agent:template:restore', $id, '--operator=it-admin']);
        $this->track($json);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([true, null], [$json['removed'], $json['sha256After']]);
        $this->assertFileDoesNotExist($this->dir.'/'.$path);
        [$head, $body] = $this->http('');
        $this->assertMatchesRegularExpression('~^HTTP/[12](\.\d)? 200~', $head);
        $this->assertMatchesRegularExpression('/contao-cache: miss/i', $head);
        $this->assertStringNotContainsString($this->marker, $body);
        $this->assertSame($count, substr_count($body, $core), 'Core template must render again');

        // Die entfernte Neuanlage lässt sich nicht noch einmal zurücknehmen.
        [$exit] = $this->console(['agent:template:restore', $id, '--operator=it-admin']);
        $this->assertSame(2, $exit);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function track(array $json): void
    {
        if (\is_string($id = $json['backup'] ?? $json['fields']['backup'] ?? null)) {
            $this->backups[] = $id;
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
