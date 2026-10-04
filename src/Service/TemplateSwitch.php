<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DataContainer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Schalter „Templates schreiben erlaubt bis“ (tl_settings, DC_File). Die Bridge liest ihn nur; gesetzt wird er im Backend.
 * DC_File prüft keine Feldrechte (DataContainer::isFieldExcluded() ist für DC_File immer false), darum schützt allein
 * der save_callback: Nur Admins dürfen den Wert ändern, höchstens 7 Tage im Voraus.
 */
class TemplateSwitch
{
    public const KEY = 'agentBridgeTemplatesUntil';

    public const MAX_SECONDS = 7 * 86400;

    /**
     * @param array<string, mixed> $localconfig
     */
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Security $security,
        #[Autowire('%contao.localconfig%')]
        private readonly array $localconfig,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * Wie isOpen(), aber mit dem Wert, der jetzt in system/config/localconfig.php steht (nicht dem beim Prozessstart
     * geladenen): ein Widerruf im Backend während eines laufenden Befehls zählt. Unmittelbar vor dem Austausch aufrufen.
     */
    public function isOpenNow(): bool
    {
        $this->framework->initialize();

        try {
            $value = self::readFresh($this->projectDir.'/system/config/localconfig.php');
        } catch (\RuntimeException) {
            return false;
        }

        return self::evaluate($value, \array_key_exists(self::KEY, $this->localconfig), time())['enabled'];
    }

    /**
     * Liest den Schalter so, wie Contao die Datei lädt (include, setzt $GLOBALS['TL_CONFIG']), ohne Contaos geladene
     * Konfiguration zu verändern; nur der eine Wert verlässt die Methode. OPcache der CLI vorher verwerfen, sonst
     * käme dieselbe Fassung wie beim Start.
     */
    public static function readFresh(string $file): mixed
    {
        if (!is_file($file)) {
            return null;
        }

        // Fail-closed: lässt sich eine im CLI-OPcache liegende Fassung nicht verwerfen (z. B. restrict_api), käme der alte Wert.
        if (\function_exists('opcache_invalidate') && filter_var(\ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL)
            && !@opcache_invalidate($file, true) && ('' !== (string) \ini_get('opcache.restrict_api') || @opcache_is_script_cached($file))) {
            throw new \RuntimeException('Cannot reread the system settings (OPcache).');
        }

        $saved = $GLOBALS['TL_CONFIG'] ?? null;
        $GLOBALS['TL_CONFIG'] = [];

        try {
            (static function (string $file): void {
                include $file;
            })($file);

            return $GLOBALS['TL_CONFIG'][self::KEY] ?? null;
        } finally {
            if (null === $saved) {
                unset($GLOBALS['TL_CONFIG']);
            } else {
                $GLOBALS['TL_CONFIG'] = $saved;
            }
        }
    }

    /**
     * Vor jedem Schreiben erneut aufrufen (Zeit läuft ab). Der Wert selbst ist der Stand beim Prozessstart.
     */
    public function isOpen(): bool
    {
        return $this->state()['enabled'];
    }

    /**
     * @return array{enabled: bool, until: string|null, source: string|null, note?: string}
     */
    public function state(): array
    {
        $this->framework->initialize();

        // initialize() setzt Contaos Zeitzone; date('c') zeigt den Zeitpunkt darin.
        return self::evaluate(Config::get(self::KEY), \array_key_exists(self::KEY, $this->localconfig), time());
    }

    /**
     * @return array{enabled: bool, until: string|null, source: string|null, note?: string}
     */
    public static function evaluate(mixed $value, bool $fromConfig, int $now): array
    {
        $numeric = \is_int($value) || (\is_string($value) && ctype_digit($value));
        $until = $numeric ? date('c', (int) $value) : null;

        if ($fromConfig) {
            return ['enabled' => false, 'until' => $until, 'source' => 'config', 'note' => 'set via contao.localconfig in config.yaml: ignored, only the system settings count'];
        }

        if (null === $value || '' === $value || false === $value) {
            return ['enabled' => false, 'until' => null, 'source' => null];
        }

        $note = match (true) {
            !$numeric => 'invalid value',
            (int) $value <= $now => 'expired',
            (int) $value > $now + self::MAX_SECONDS => 'more than 7 days ahead',
            default => null,
        };

        return ['enabled' => null === $note, 'until' => $until, 'source' => 'settings'] + (null === $note ? [] : ['note' => $note]);
    }

    /**
     * save_callback (tl_settings): Nicht-Admins dürfen den Wert nicht ändern (andere Einstellungen speichern sie weiter),
     * niemand darf ihn mehr als 7 Tage in die Zukunft setzen. DC_File speichert nur, wenn der Wert vom geladenen abweicht;
     * hier wird strenger verglichen (als Zeichenkette), also nie „unverändert“, wo DC_File „geändert“ sieht.
     */
    public function onSave(mixed $value, DataContainer $dc): mixed
    {
        if ((string) $dc->value === (string) $value) {
            return $value;
        }

        if (!$this->security->isGranted('ROLE_ADMIN')) {
            throw new \RuntimeException($GLOBALS['TL_LANG']['tl_settings']['agentBridgeAdminOnly'] ?? 'Only administrators may change this setting.');
        }

        if ('' !== (string) $value && (!is_numeric($value) || (int) $value > time() + self::MAX_SECONDS)) {
            throw new \RuntimeException($GLOBALS['TL_LANG']['tl_settings']['agentBridgeMaxDays'] ?? 'At most 7 days ahead.');
        }

        return $value;
    }
}
