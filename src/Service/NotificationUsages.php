<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\SmallIntType;

/**
 * Wer verwendet eine Benachrichtigung (terminal42/notification_center)? Ohne Klassen des Notification Centers, damit der
 * Löschschutz in RecordWriter auch ohne die Erweiterung lädt. Verwender = feste Liste (Felder, deren Optionen nur ein
 * Callback liefert, keine Relation in der DCA) plus jedes Feld mit relation.table oder foreignKey auf tl_nc_notification
 * (z. B. tl_calendar_events.reg_waitingListAdvancementNotification), jeweils nur mit vorhandener Spalte (Phantomfelder
 * wie tl_module.reg_confirm_notification haben keine). Kindtabellen des Notification Centers (tl_nc_*) zählen nicht.
 * Dazu fail-safe jedes Auswahlfeld (select/radio) auf …notification mit Ganzzahlspalte: lieber zu viel sperren als eine
 * verwendete Benachrichtigung löschen lassen.
 */
class NotificationUsages
{
    public const TABLE = 'tl_nc_notification';

    // Erweiterbar: weitere Verwender ohne Relation in der DCA hier eintragen.
    public const FIELDS = [
        'tl_form' => ['nc_notification'],
        'tl_module' => ['nc_notification', 'nc_activation_notification'],
        // markocupic/calendar-event-booking-bundle: Optionen nur per options_callback
        // (contao/dca/tl_calendar.php:90-163, src/DataContainer/Calendar.php:49-127).
        'tl_calendar' => [
            'subscribeNotification', 'unsubscribeNotification', 'waitingListAdvancementNotification', 'paymentSuccessNotification',
            'paymentPendingNotification', 'paymentFailedNotification', 'optInInvitationNotification', 'optInSuccessNotification',
        ],
    ];

    /** @var list<array{table: string, field: string, multiple: bool}>|null */
    private array|null $fields = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly FileUsages $files,
    ) {
    }

    /**
     * Verweise auf eine Benachrichtigung, ohne Rechtefilter (Löschschutz).
     *
     * @return list<array{table: string, id: int, field: string, notification: int}>
     */
    public function references(int $notification): array
    {
        return array_values(array_filter($this->all(), static fn (array $usage): bool => $usage['notification'] === $notification));
    }

    /**
     * Alle Verweise (Wert ≠ 0), ohne Rechtefilter; auch solche auf gelöschte Benachrichtigungen.
     * ponytail: liest alle verweisenden Zeilen; bei sehr vielen Formularen/Modulen eine Abfrage je ID.
     *
     * @return list<array{table: string, id: int, field: string, notification: int}>
     */
    public function all(): array
    {
        $quote = $this->connection->quoteIdentifier(...);
        $usages = [];

        foreach ($this->fields() as ['table' => $table, 'field' => $field, 'multiple' => $multiple]) {
            $where = $multiple ? $quote($field).' IS NOT NULL AND '.$quote($field)." <> ''" : $quote($field).' > 0';

            foreach ($this->connection->fetchAllAssociative('SELECT id, '.$quote($field).' AS value FROM '.$quote($table).' WHERE '.$where.' ORDER BY id') as $row) {
                foreach (self::values($row['value'], $multiple) as $value) {
                    $usages[] = ['table' => $table, 'id' => (int) $row['id'], 'field' => $field, 'notification' => $value];
                }
            }
        }

        return $usages;
    }

    /**
     * @return list<array{table: string, field: string, multiple: bool}>
     */
    public function fields(): array
    {
        if (null !== $this->fields) {
            return $this->fields;
        }

        $fields = [];

        foreach ($this->files->tables() as $table => $columns) {
            if (str_starts_with($table, 'tl_nc_')) {
                continue;
            }

            foreach ($GLOBALS['TL_DCA'][$table]['fields'] ?? [] as $field => $config) {
                if (isset($columns[$field]) && \is_array($config) && self::isUsageField($table, (string) $field, $config, $columns[$field])) {
                    $fields[] = ['table' => $table, 'field' => (string) $field, 'multiple' => (bool) ($config['eval']['multiple'] ?? false)];
                }
            }
        }

        return $this->fields = $fields;
    }

    /**
     * @param array<string, mixed> $config DCA des Feldes
     */
    public static function isUsageField(string $table, string $field, array $config, Column $column): bool
    {
        if (str_starts_with($table, 'tl_nc_')) {
            return false;
        }

        $listed = \in_array($field, self::FIELDS[$table] ?? [], true);
        $related = self::TABLE === ($config['relation']['table'] ?? null) || str_starts_with((string) ($config['foreignKey'] ?? ''), self::TABLE.'.');
        $type = $column->getType();
        $guessed = preg_match('/notification$/i', $field) && \in_array($config['inputType'] ?? null, ['select', 'radio'], true)
            && ($type instanceof IntegerType || $type instanceof SmallIntType || $type instanceof BigIntType);

        return $listed || $related || $guessed;
    }

    /**
     * Benachrichtigungs-IDs eines gespeicherten Werts: einzeln oder als serialisierte Liste (eval.multiple); 0 und Leeres zählen nicht.
     *
     * @return list<int>
     */
    public static function values(mixed $raw, bool $multiple): array
    {
        $values = [];

        foreach ($multiple ? StringUtil::deserialize($raw, true) : [$raw] as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $values[] = (int) $value;
            }
        }

        return $values;
    }
}
