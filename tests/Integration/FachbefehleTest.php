<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * M7: event:search, page:anchors, log:list an eigenen Testdaten (über record:create angelegt, danach gelöscht).
 */
class FachbefehleTest extends IntegrationTestCase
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

    /**
     * Plan M7: beide Referenzdateien nennen genau die Befehle, die die Instanz unter agent registriert hat.
     */
    public function testReadmesMatchRegisteredCommands(): void
    {
        $output = $this->exec(['ddev', 'exec', 'contao-console', 'list', 'agent', '--format=json'], null, $exitCode);
        $this->assertSame(0, $exitCode, $output);
        $registered = array_values(array_filter(array_column(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['commands'], 'name'), static fn (string $name): bool => str_starts_with($name, 'agent:')));
        sort($registered);
        $this->assertContains('agent:log:list', $registered);

        foreach (['docs/referenz.md', 'docs/reference.en.md'] as $readme) {
            preg_match_all('/(?<![\w-])agent:[a-z:-]*[a-z]/', (string) file_get_contents(__DIR__.'/../../'.$readme), $matches);
            $named = array_values(array_unique($matches[0]));
            sort($named);
            $this->assertSame($registered, $named, $readme);
        }
    }

    public function testEventSearchResolvesRecurrences(): void
    {
        // Datum in Contaos Zeitzone (aus der Antwort), sonst verschiebt sich der Tag.
        [, $json] = $this->console(['agent:event:search', '--limit=1']);
        $zone = new \DateTimeZone($json['timezone']);
        $first = new \DateTimeImmutable('2030-03-04', $zone);
        $place = 'acli-'.bin2hex(random_bytes(3));

        $source = $this->sqlValue("SELECT id FROM tl_calendar_events WHERE alias = 'annual-contao-conference'");
        [, $json] = $this->console(['agent:record:get', 'tl_calendar_events', (string) $source, '--palette', '--operator=it-admin']);
        $payload = ['title' => 'Testtermin '.$place, 'alias' => '', 'location' => $place, 'addTime' => false, 'startDate' => $first->getTimestamp(), 'endDate' => null,
            'recurring' => true, 'repeatEach' => ['unit' => 'weeks', 'value' => '2'], 'recurrences' => 3, 'published' => false] + $json['record'];

        [$exit, $json] = $this->console(['agent:record:create', 'tl_calendar_events', '--into='.$this->sqlValue("SELECT pid FROM tl_calendar_events WHERE id = $source"), '--operator=it-admin'], $payload);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_calendar_events', $event = $json['id']];

        // 1 + 3 Wiederholungen alle zwei Wochen; der Zeitraum schneidet die ersten zwei ab.
        [$exit, $json] = $this->console(['agent:event:search', '--place='.$place, '--from=2030-03-20', '--to=2030-12-31', '--with-content']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertSame([$event], array_column($json['events'], 'id'));
        $this->assertSame([['start' => '2030-04-01', 'end' => '2030-04-01'], ['start' => '2030-04-15', 'end' => '2030-04-15']], $json['events'][0]['occurrences']);
        $this->assertSame(['unit' => 'weeks', 'value' => 2, 'recurrences' => 3], $json['events'][0]['recurring']);
        $this->assertSame([], $json['events'][0]['elements']);

        // Unveröffentlicht: nicht mit --published, und nach der letzten Wiederholung nichts mehr.
        [, $json] = $this->console(['agent:event:search', '--place='.$place, '--from=2030-03-01', '--to=2030-12-31', '--published']);
        $this->assertSame(0, $json['count']);
        [, $json] = $this->console(['agent:event:search', '--place='.$place, '--from=2030-04-16', '--to=2031-12-31']);
        $this->assertSame(0, $json['count']);

        [$exit, $json] = $this->console(['agent:event:search', '--from=2030-02-30']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);
    }

    public function testPageAnchorsAndLog(): void
    {
        [$article, $page] = $this->sql("SELECT a.id, a.pid FROM tl_article a JOIN tl_page p ON p.id = a.pid WHERE p.type = 'regular' ORDER BY a.id LIMIT 1")[0];
        $anchor = 'acli-'.bin2hex(random_bytes(3));

        // Zweimal dieselbe ID: page:anchors meldet sie als doppelt.
        foreach ([1, 2] as $n) {
            [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => 'text', 'headline' => ['value' => "Anker $n", 'unit' => 'h2'], 'text' => '<p>x</p>', 'cssID' => [$anchor, '']]);
            $this->assertSame(0, $exit, json_encode($json));
            $this->created[] = ['tl_content', $element = $json['id']];
        }

        [$exit, $json] = $this->console(['agent:page:anchors', (string) $page]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->assertContains((int) $article, array_column(array_filter($json['anchors'], static fn (array $a): bool => 'article' === $a['kind']), 'id'));
        $mine = array_values(array_filter($json['anchors'], static fn (array $a): bool => $anchor === $a['anchor']));
        $this->assertCount(2, $mine);
        $this->assertSame('{{link_url::'.$page.'}}#'.$anchor, $mine[1]['link']);
        $this->assertSame([$element, 'text', 'Anker 2'], [$mine[1]['id'], $mine[1]['type'], $mine[1]['headline']]);
        $this->assertSame(['{{link_url::'.$page.'}}#'.$anchor], $json['duplicates']);

        // Kinder rendert Contao nur unter Typen mit verschachtelten Fragmenten: unter der Elementgruppe ja, unter einem
        // Text-Element nie (Altdaten, per SQL angelegt).
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => 'element_group']);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_content', $group = $json['id']];
        [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$group, '--ptable=tl_content', '--operator=it-admin'], ['type' => 'text', 'text' => '<p>x</p>', 'cssID' => [$anchor.'-kind', '']]);
        $this->assertSame(0, $exit, json_encode($json));
        $this->created[] = ['tl_content', $json['id']];
        $css = serialize([$anchor.'-waise', '']);
        $this->sql("INSERT INTO tl_content (pid, ptable, sorting, tstamp, type, cssID) VALUES ($element, 'tl_content', 128, UNIX_TIMESTAMP(), 'text', '$css')");

        try {
            [$exit, $json] = $this->console(['agent:page:anchors', (string) $page]);
            $this->assertSame(0, $exit, json_encode($json));
            $names = array_column($json['anchors'], 'anchor');
            $this->assertContains($anchor.'-kind', $names);
            $this->assertNotContains($anchor.'-waise', $names);

            // Alias ohne eigene CSS-ID übernimmt die des Ziels (ContentAlias.php:43).
            [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => 'alias', 'cteAlias' => (int) $element]);
            $this->assertSame(0, $exit, json_encode($json));
            $this->created[] = ['tl_content', $alias = $json['id']];
            [, $json] = $this->console(['agent:page:anchors', (string) $page]);
            $mine = array_values(array_filter($json['anchors'], static fn (array $a): bool => $alias === $a['id']));
            $this->assertSame([$anchor, 'alias'], [$mine[0]['anchor'] ?? null, $mine[0]['type'] ?? null]);

            // Alias auf Alias: Contao rendert das Ziel über getContentElement(), die ID kommt durch (ContentAlias.php:59).
            [$exit, $json] = $this->console(['agent:record:create', 'tl_content', '--into='.$article, '--operator=it-admin'], ['type' => 'alias', 'cteAlias' => (int) $alias]);
            $this->assertSame(0, $exit, json_encode($json));
            $this->created[] = ['tl_content', $chain = $json['id']];
            [, $json] = $this->console(['agent:page:anchors', (string) $page]);
            $mine = array_values(array_filter($json['anchors'], static fn (array $a): bool => $chain === $a['id']));
            $this->assertSame($anchor, $mine[0]['anchor'] ?? null);
        } finally {
            $this->sql("DELETE FROM tl_content WHERE ptable = 'tl_content' AND pid = $element");
        }

        // Protokoll: Eintrag des Operators, Token in der URL geschwärzt, Text dekodiert.
        [$exit, $json] = $this->console(['agent:log:list', '--operator=it-admin', '--search=tl_content.id='.$element, '--limit=5']);
        $this->assertSame(0, $exit, json_encode($json));
        $mine = array_values(array_filter($json['entries'], static fn (array $e): bool => str_contains($e['text'], 'operator "it-admin" created tl_content.id='.$element)));
        $this->assertCount(1, $mine, json_encode($json));
        $entry = $mine[0];
        $this->assertSame(['it-admin', 'BE'], [$entry['operator'], $entry['source']]);
        $this->assertMatchesRegularExpression('/[?&]rt=\*\*\*(&|$)/', $entry['uri']);
        $this->assertArrayNotHasKey('browser', $entry);

        [$exit, $json] = $this->console(['agent:log:list', '--source=XX']);
        $this->assertSame([2, 'invalid_input'], [$exit, $json['code']]);
    }

    /**
     * Die Suche läuft auf dem geschwärzten Text: ein geschwärzter Wert ist weder über Treffer noch über `more` erkennbar.
     */
    public function testLogSearchIgnoresRedactedValues(): void
    {
        $marker = 'zq'.bin2hex(random_bytes(4));
        $source = 'BE';

        try {
            // Zwei ältere Zeilen zeigen den Suchbegriff, drei neuere tragen ihn nur als geheimen Wert (erscheint als ***).
            foreach (['note '.$marker.' shown A', 'note '.$marker.' shown B', 'reset failed token='.$marker.'&x=1', 'reset failed token='.$marker.'&x=2', 'reset failed token='.$marker.'&x=3'] as $text) {
                $this->sql("INSERT INTO tl_log (tstamp, source, action, username, text, func, uri) VALUES (UNIX_TIMESTAMP(), '$source', 'ACLITEST', '', '$text', '', '')");
            }

            $json = $this->listLog('--search='.$marker);
            $this->assertSame(2, $json['count'], json_encode($json));
            $this->assertFalse($json['more']);
            $this->assertSame(['note '.$marker.' shown B', 'note '.$marker.' shown A'], array_column($json['entries'], 'text'));

            // Zu wenige Treffer im ersten Stapel von limit+1 Zeilen: more muss trotzdem stimmen.
            $json = $this->listLog('--search='.$marker, '--limit=1');
            $this->assertSame([1, true], [$json['count'], $json['more']], json_encode($json));

            // Teile des geheimen Werts finden nichts; der übrige Text derselben Zeile schon.
            $this->assertSame(0, $this->listLog('--search=token='.$marker)['count']);
            $this->assertSame(0, $this->listLog('--search=reset failed token='.$marker)['count']);
            $json = $this->listLog('--search=reset failed', '--limit=10');
            $this->assertSame(3, $json['count'], json_encode($json));
            $this->assertSame(['reset failed token=***&x=3', 'reset failed token=***&x=2', 'reset failed token=***&x=1'], array_column($json['entries'], 'text'));

            // Sichtbarer Text, der erst durch Dekodieren entsteht, wird gefunden, unabhängig vom geschwärzten Wert daneben
            // (ein Vorfilter auf dem Rohtext träfe nur die Zeile, deren Geheimnis den Begriff enthält).
            foreach (['probe '.$marker.' y=%77 token=www', 'probe '.$marker.' y=%77 token=kkk'] as $text) {
                $this->sql("INSERT INTO tl_log (tstamp, source, action, username, text, func, uri) VALUES (UNIX_TIMESTAMP(), '$source', 'ACLITEST', '', '$text', '', '')");
            }

            $json = $this->listLog('--search=y=w', '--limit=10');
            $this->assertSame(2, $json['count'], json_encode($json));
        } finally {
            $this->sql("DELETE FROM tl_log WHERE source = '$source' AND action = 'ACLITEST' AND text LIKE '%$marker%'");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function listLog(string ...$options): array
    {
        [$exit, $json] = $this->console(['agent:log:list', '--action=ACLITEST', ...$options]);
        $this->assertSame(0, $exit, json_encode($json));

        return $json;
    }
}
