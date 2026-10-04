<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Integration;

use Symfony\Component\Process\Process;

/**
 * Schalter „Templates schreiben erlaubt bis“ wie im Browser über das Backend setzen (be.py, Admin = acli-rsce aus
 * .acli-rsce-user). Die Seite /contao?do=settings enthält weitere, teils geheime Werte: nie die Seite oder das Formular
 * ausgeben. Die verwendende Klasse definiert KEY (Feldname) und ADMIN (Zugangsdatei); Konstanten in Traits erst ab PHP 8.2.
 */
trait SwitchFormTrait
{
    private string $dir;

    private string $format;

    private function setUpSwitchForm(): void
    {
        $this->dir = (string) getenv('ACLI_DDEV');
        $this->assertFileExists($this->dir.'/'.self::ADMIN, 'Admin login for be.py is missing');

        // Datumsformat der Instanz aus dem Datepicker des Feldes (z. B. %Y-%m-%d %H:%M) in PHP-Schreibweise.
        $this->assertSame(1, preg_match('/ctrl_'.self::KEY.'".*?format: "([^"]+)"/s', $this->page(self::ADMIN), $m), 'Field or date picker missing');
        $this->format = strtr($m[1], ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%M' => 'i', '%S' => 's']);
        $this->assertStringNotContainsString('%', $this->format);

        // Pflichtfeld: Die Demo-Instanzen haben keine Admin-Adresse, ohne sie speichert das Formular nichts (auch im Browser).
        if ('' === $this->formValue(self::ADMIN, 'adminEmail')) {
            $this->assertSame([0, []], $this->save(self::ADMIN, null, ['adminEmail' => 'admin@example.test']));
        }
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
