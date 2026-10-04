<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

/**
 * T1: Schalter „Templates schreiben erlaubt bis“ in den Systemeinstellungen. Gesetzt wird er wie im Browser über das
 * Backend (be.py): Admin = acli-rsce (.acli-rsce-user), Nicht-Admin mit nur dem Modul „Einstellungen“ = acli-settings
 * (.acli-settings-user, angelegt von tests/live/settings-switch/aufbauen.sh). Gelesen wird über template:list und das
 * Formular. Die Einstellungen liegen in einer Datei, die Snapshots nicht zurücksetzen: tearDown leert den Wert wieder.
 * Die Seite /contao?do=settings enthält weitere, teils geheime Werte: nie die Seite oder das Formular ausgeben.
 */
class TemplateSwitchTest extends IntegrationTestCase
{
    use SwitchFormTrait;

    private const KEY = 'agentBridgeTemplatesUntil';

    private const ADMIN = '.acli-rsce-user';

    private const EDITOR = '.acli-settings-user';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec([__DIR__.'/../live/settings-switch/aufbauen.sh', (string) getenv('ACLI_DDEV')], null, $exit);
        $this->assertSame(0, $exit, 'aufbauen.sh failed');

        $this->setUpSwitchForm();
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
}
