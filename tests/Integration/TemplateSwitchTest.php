<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

use Symfony\Component\Process\Process;

/**
 * T1: Schalter „Templates schreiben erlaubt bis“ in den Systemeinstellungen. Gesetzt wird er wie im Browser über das
 * Backend (be.py): Admin = acli-rsce (.acli-rsce-user), Nicht-Admin mit nur dem Modul „Einstellungen“ = acli-settings
 * (.acli-settings-user, angelegt von tests/live/settings-switch/aufbauen.sh). Gelesen wird über template:list und das
 * Formular. Die Einstellungen liegen in einer Datei, die Snapshots nicht zurücksetzen: tearDown leert den Wert wieder.
 * Die Seite /contao?do=settings enthält weitere, teils geheime Werte: nie die Seite oder das Formular ausgeben.
 */
class TemplateSwitchTest extends IntegrationTestCase
{
    private const KEY = 'agentBridgeTemplatesUntil';

    private const ADMIN = '.acli-rsce-user';

    private const EDITOR = '.acli-settings-user';

    private string $dir;

    private string $format;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = (string) getenv('ACLI_DDEV');
        $this->assertFileExists($this->dir.'/'.self::ADMIN, 'Admin login for be.py is missing');
        $this->exec([__DIR__.'/../live/settings-switch/aufbauen.sh', $this->dir], null, $exit);
        $this->assertSame(0, $exit, 'aufbauen.sh failed');

        // Datumsformat der Instanz aus dem Datepicker des Feldes (z. B. %Y-%m-%d %H:%M) in PHP-Schreibweise.
        $this->assertSame(1, preg_match('/ctrl_'.self::KEY.'".*?format: "([^"]+)"/s', $this->page(self::ADMIN), $m), 'Field or date picker missing');
        $this->format = strtr($m[1], ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%M' => 'i', '%S' => 's']);
        $this->assertStringNotContainsString('%', $this->format);

        // Pflichtfeld: Die Demo-Instanzen haben keine Admin-Adresse, ohne sie speichert das Formular nichts (auch im Browser).
        if ('' === $this->formValue(self::ADMIN, 'adminEmail')) {
            $this->assertSame([0, []], $this->save(self::ADMIN, null, ['adminEmail' => 'admin@example.test']));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->format)) {
            $this->assertSame([0, []], $this->save(self::ADMIN, ['']), 'Could not clear the switch');
            $this->assertSame(['enabled' => false, 'until' => null, 'source' => null], $this->state());
        }

        parent::tearDown();
    }

    public function testAdminSetsSwitchAndBridgeReportsIt(): void
    {
        $this->assertSame(['enabled' => false, 'until' => null, 'source' => null], $this->state());

        $value = date($this->format, time() + 2 * 86400);
        $this->assertSame([0, []], $this->save(self::ADMIN, [$value]));
        $this->assertSame($value, $this->formValue(self::ADMIN));

        $state = $this->state();
        $this->assertTrue($state['enabled'], json_encode($state));
        $this->assertSame('settings', $state['source']);
        // ISO 8601 in Contaos Zeitzone: dieselbe Wanduhrzeit wie im Formular.
        $this->assertSame($value, (new \DateTimeImmutable($state['until']))->format($this->format));

        // Vergangenheit: gespeichert, aber aus.
        $past = date($this->format, time() - 2 * 86400);
        $this->assertSame([0, []], $this->save(self::ADMIN, [$past]));
        $state = $this->state();
        $this->assertSame([false, 'expired'], [$state['enabled'], $state['note']]);
        $this->assertSame($past, (new \DateTimeImmutable($state['until']))->format($this->format));
    }

    public function testMoreThanSevenDaysIsRefusedForAdmins(): void
    {
        $value = date($this->format, time() + 86400);
        $this->assertSame([0, []], $this->save(self::ADMIN, [$value]));

        [$exit, $errors] = $this->save(self::ADMIN, [date($this->format, time() + 9 * 86400)]);
        $this->assertSame(1, $exit);
        $this->assertContains('Höchstens 7 Tage im Voraus.', $errors);
        $this->assertSame($value, $this->formValue(self::ADMIN));
        $this->assertTrue($this->state()['enabled']);
    }

    public function testNonAdminWithSettingsModuleCannotChangeTheSwitch(): void
    {
        $value = date($this->format, time() + 86400);
        $this->assertSame([0, []], $this->save(self::ADMIN, [$value]));
        $before = $this->state();

        // Ändern, Leeren, anderes Datum in der Vergangenheit: jeweils abgelehnt, Wert unverändert.
        foreach ([date($this->format, time() + 3 * 86400), '', date($this->format, time() - 86400)] as $attempt) {
            [$exit, $errors] = $this->save(self::EDITOR, [$attempt]);
            $this->assertSame(1, $exit, $attempt);
            $this->assertContains('Nur Administratoren dürfen „Templates schreiben erlaubt bis“ ändern.', $errors, $attempt);
            $this->assertSame($value, $this->formValue(self::EDITOR));
            $this->assertSame($before, $this->state());
        }

        // Andere Einstellung speichern (Schalter unverändert mitgesendet wie im Browser): gelingt.
        $results = $this->formValue(self::EDITOR, 'resultsPerPage');
        $other = (string) ((int) $results + 1);

        try {
            $this->assertSame([0, []], $this->save(self::EDITOR, null, ['resultsPerPage' => $other]));
            $this->assertSame($other, $this->formValue(self::ADMIN, 'resultsPerPage'));
            $this->assertSame($before, $this->state());
        } finally {
            $this->assertSame([0, []], $this->save(self::EDITOR, null, ['resultsPerPage' => $results]));
        }

        $this->assertSame($results, $this->formValue(self::ADMIN, 'resultsPerPage'));
    }

    public function testBridgeCannotWriteSettings(): void
    {
        foreach (['agent:record:update', 'agent:record:create'] as $command) {
            [$exit, $json] = $this->console([$command, 'tl_settings', ...('agent:record:update' === $command ? ['1'] : []), '--operator=it-admin'], [self::KEY => '1999999999']);
            $this->assertSame(2, $exit, $command.' '.json_encode($json));
        }

        $this->assertSame(['enabled' => false, 'until' => null, 'source' => null], $this->state());
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        [$exit, $json] = $this->console(['agent:template:list', '--operator=it-admin']);
        $this->assertSame(0, $exit, json_encode($json));

        return $json['writeSwitch'];
    }

    /**
     * Speichert das Einstellungsformular wie ein Browser. $switch = [Wert] oder null (Feld unverändert lassen).
     *
     * @param list<string>|null     $switch
     * @param array<string, string> $other
     *
     * @return array{int, list<string>} Exit-Code von be.py (0 = gespeichert) und Fehlermeldungen
     */
    private function save(string $creds, array|null $switch, array $other = []): array
    {
        $values = $other + (null === $switch ? [] : [self::KEY => $switch[0]]);
        $out = $this->be($creds, 'edit', ['path' => '/contao?do=settings', 'values' => $values], $exit);
        $json = json_decode($out, true);
        $this->assertIsArray($json, 'be.py edit gave no JSON');

        return [$exit, array_map(static fn (string $e): string => html_entity_decode(strip_tags($e)), $json['errors'])];
    }

    private function formValue(string $creds, string $field = self::KEY): string
    {
        $this->assertSame(1, preg_match('/<input[^>]*name="'.$field.'"[^>]*value="([^"]*)"/', $this->page($creds), $m), $field.' missing in form');

        return html_entity_decode($m[1]);
    }

    private function page(string $creds): string
    {
        $page = $this->be($creds, 'page', ['path' => '/contao?do=settings'], $exit);
        $this->assertSame(0, $exit, 'be.py page failed');
        // Nicht assertStringContainsString: die Fehlermeldung enthielte die ganze Seite.
        $this->assertTrue(str_contains($page, 'id="tl_settings"'), 'Settings form not reachable');

        return $page;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function be(string $creds, string $command, array $spec, int|null &$exit): string
    {
        $process = new Process(
            ['python3', __DIR__.'/../live/rsce-backend/be.py', $this->dir, $command],
            null,
            ['BE_CREDS' => $creds],
            json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            120,
        );
        $process->run();
        $exit = $process->getExitCode();

        return $process->getOutput();
    }
}
