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
    ) {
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
