<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Controller;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DC_Table;
use Contao\StringUtil;
use Contao\Validator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\BinaryType;
use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * Liest Datensätze im selben Format, das record:create und record:update annehmen: serialisierte Arrays als Arrays,
 * Datumsfelder als Zeitstempel, einfache Checkboxen als bool, binäre UUIDs als Text, virtuelle Felder (5.7) aufgelöst.
 */
class RecordReader
{
    public const BLOCKED_TABLES = ['tl_user', 'tl_user_group'];

    // Lesend zusätzlich gesperrt: Kopien ganzer Datensätze (auch gesperrter Tabellen mit Passwort-Hashes) und Tokens.
    // tl_preview_link.url ist eine signierte URL, die ohne Anmeldung unveröffentlichte Inhalte zeigt; tl_agent_bridge_token
    // hält die Hashes der MCP-Zugangsschlüssel (Verwaltung nur über agent:mcp:token); tl_agent_bridge_oauth und
    // tl_agent_bridge_oauth_token die OAuth-Freigaben und Token-Hashes (Verwaltung nur über agent:mcp:oauth).
    // tl_newsletter_deny_list hält MD5-Hashes von Adressen (mit Wörterbuch erratbar), tl_comments_notify Adressen und
    // Abmelde-Schlüssel der Kommentar-Abonnenten.
    // Auch schreibend gesperrt (RecordWriter::assertWritable(), assertUndoAllowed()).
    public const UNREADABLE_TABLES = ['tl_undo', 'tl_version', 'tl_opt_in', 'tl_opt_in_related', 'tl_preview_link', 'tl_agent_bridge_token', 'tl_agent_bridge_oauth', 'tl_agent_bridge_oauth_token', 'tl_newsletter_deny_list', 'tl_comments_notify'];

    // Widgets, die ihren Wert als serialisiertes Array speichern.
    // rowWizard-Spalten, die Agenten schreiben: einfache Werte ohne eigene Pfad-, Rechte- oder Zeilenlogik.
    public const ROW_COLUMN_INPUTS = ['text', 'textarea', 'select', 'checkbox', 'radio'];

    public const ARRAY_WIDGETS = ['inputUnit', 'imageSize', 'trbl', 'timePeriod', 'keyValueWizard', 'listWizard', 'optionWizard', 'tableWizard', 'moduleWizard', 'sectionWizard', 'metaWizard', 'checkboxWizard', 'rowWizard', 'rootPageDependentSelect'];

    private const STRUCTURE_FIELDS = ['id', 'pid', 'ptable', 'sorting', 'tstamp'];

    // Spalten ohne Eingabefeld, einzeln geprüft und freigegeben (lesbar, nie schreibbar): Antragsstatus von
    // contao-member-directory (unconfirmed, pending), damit Agenten Antragsteller nicht für Mitglieder halten; terminal42/
    // contao-leads: Bezug einer Einsendung auf Hauptformular, Formular, Mitglied und Formularfeld, Zeitpunkt, Sprache und
    // Feldname (Struktur, kein Geheimnis; Entscheidung 06.10.2026). post_data (Rohdaten) bleibt verborgen.
    // tl_job (Contao 5.7): Art, Status und Zeitpunkt eines Hintergrundauftrags; jobData (Fehlertexte, Pfade), uuid und Besitzer bleiben verborgen.
    private const READABLE_WITHOUT_INPUT = ['tl_member' => ['dirApplication'], 'tl_lead' => ['main_id', 'form_id', 'member_id', 'created', 'language'], 'tl_lead_data' => ['main_id', 'field_id', 'name'], 'tl_job' => ['type', 'status', 'createdAt']];

    // Einsendungen von terminal42/contao-leads: je Formularfeld eine Zeile (name, value, label).
    private const LEAD_DATA = 'tl_lead_data';

    /** @var array<int, bool> secretLeadRows() je ID */
    private array $leadSecrets = [];

    // Die uuid einer Anmeldung (inspiredminds/contao-event-registration) ist der Schlüssel der Bestätigungs- und
    // Storno-Links. Hat ein Formular zugleich reg_form und ein Feld vom Typ event_registration, schreibt die Erweiterung
    // sie unter diesen Schlüsseln in form_data (EventRegistrationFormListener.php:79,88; MultipleEventRegistrationFormListener.php:93,102).
    private const REGISTRATION_UUID_KEYS = ['event_registration_uuid', 'event_registration_uuids'];

    // Formulardaten einer Anmeldung: Feldnamen, die nach Zugangsdaten klingen (zusätzlich zu Namen auf „token“).
    private const SECRET_FORM_KEY = '/(passwor[dt]|kennwort|secret|geheim|api_?key|^pin|[_-]pin)$/i';

    /** @var list<string>|null Namen der Formularfelder vom Typ password (alle Formulare, kleingeschrieben) */
    private array|null $passwordFormFields = null;

    // ponytail: feste Übersicht statt DCA-Labelkonfiguration; --fields wählt beliebige Spalten.
    private const LIST_FIELDS = ['id', 'pid', 'ptable', 'sorting', 'type', 'title', 'name', 'headline', 'alias', 'invisible', 'published', 'tstamp'];

    // MultiColumnWizard (menatwork/contao-multicolumnwizard-bundle) und Unterklassen; als Text, weil das Paket nicht überall
    // installiert ist (z. B. 3.6.17, mitgebracht von terminal42/contao-leads 3.2).
    private const MULTI_COLUMN_WIDGET = 'MenAtWork\\MultiColumnWizardBundle\\Contao\\Widgets\\MultiColumnWizard';

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly Connection $connection,
        private readonly CustomElementData $customElements,
        private readonly RowFingerprint $fingerprints,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $table, int $id): array
    {
        $this->load($table);

        $row = $this->connection->fetchAssociative('SELECT * FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$id]);

        if (false === $row) {
            throw new AgentException('not_found', \sprintf('Record %s.id=%d does not exist.', $table, $id));
        }

        return ['table' => $table, 'id' => $id, 'fingerprint' => $this->fingerprint($row), 'record' => (object) $this->decodeRow($table, $row)];
    }

    /**
     * @param array<string, string> $where Gleichheitsfilter Spalte => Wert
     * @param list<string>|null     $fields
     *
     * @return array<string, mixed>
     */
    public function list(string $table, array $where, array|null $fields, int $limit): array
    {
        $this->load($table);

        // Die Schlüssel sind kleingeschrieben (singlesrc); maßgeblich ist der echte Spaltenname (singleSRC).
        $schemaColumns = $this->connection->createSchemaManager()->listTableColumns($table);
        $columns = array_values(array_map(static fn (Column $column): string => $column->getName(), $schemaColumns));
        // UUID-Spalten (binary(16), z. B. singleSRC): UUID-Text im Filter in Binär umwandeln, sonst trifft er nie.
        $uuidColumns = array_values(array_map(static fn (Column $column): string => $column->getName(), array_filter($schemaColumns, static fn (Column $column): bool => $column->getType() instanceof BinaryType && 16 === $column->getLength())));
        $fields ??= array_values(array_filter(array_intersect(self::LIST_FIELDS, $columns), fn (string $field): bool => !$this->isHidden($table, $field)));
        $requested = array_values(array_unique([...array_keys($where), ...$fields]));
        $unknown = array_values(array_diff($requested, $columns));

        if ([] !== $unknown) {
            throw new AgentException('unknown_field', \sprintf('Unknown columns of %s: %s', $table, implode(', ', $unknown)), array_fill_keys($unknown, 'unknown'));
        }

        // Auch als Filter nicht: sonst ließen sich verborgene Werte erraten.
        $hidden = array_values(array_filter($requested, fn (string $field): bool => $this->isHidden($table, $field)));

        if ([] !== $hidden) {
            throw new AgentException('denied', \sprintf('Columns of %s not available to agents: %s', $table, implode(', ', $hidden)), array_fill_keys($hidden, 'hidden'));
        }

        $quote = $this->connection->quoteIdentifier(...);
        $order = array_values(array_intersect(['pid', 'sorting', 'id'], $columns));

        $conditions = [];
        $params = [];

        foreach ($where as $column => $value) {
            $isUuid = \in_array($column, $uuidColumns, true) && Validator::isStringUuid(strtolower($value));
            $conditions[] = $quote($column).($isUuid ? ' = UNHEX(?)' : ' = ?');
            $params[] = $isUuid ? str_replace('-', '', strtolower($value)) : $value;
        }

        // Einsendungen: value und label sind je Zeile geschwärzt (redactLeadData()); als Filter verrieten sie die Werte.
        if (self::LEAD_DATA === $table && [] !== ($probed = array_values(array_intersect(array_keys($where), ['value', 'label'])))) {
            throw new AgentException('denied', \sprintf('Columns of %s cannot be used as filters (values of secret form fields are redacted): %s', $table, implode(', ', $probed)), array_fill_keys($probed, 'hidden'));
        }

        // rsce_data dekodiert nur mit dem Typ der Zeile, Einsendungswerte nur mit der ID: intern mitlesen, nicht ausgeben.
        $extra = \in_array('rsce_data', $fields, true) && !\in_array('type', $fields, true) && \in_array('type', $columns, true) ? ['type'] : [];
        $extra = [...$extra, ...(self::LEAD_DATA === $table && !\in_array('id', $fields, true) ? ['id'] : [])];

        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.implode(', ', array_map($quote, [...$fields, ...$extra])).' FROM '.$quote($table)
            .([] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions))
            .' ORDER BY '.implode(', ', array_map($quote, $order)).' LIMIT '.($limit + 1),
            $params,
        );

        if (self::LEAD_DATA === $table) {
            $this->secretLeadRows(array_map(static fn (array $row): int => (int) $row['id'], \array_slice($rows, 0, $limit)));
        }

        return [
            'table' => $table,
            'count' => min(\count($rows), $limit),
            'more' => \count($rows) > $limit,
            'rows' => array_map(fn (array $row): object => (object) array_diff_key($this->decodeRow($table, $row), array_flip($extra)), \array_slice($rows, 0, $limit)),
        ];
    }

    /**
     * Gesperrt (Backend-Benutzer), unbekannt oder nicht vorhanden: vor jedem weiteren Zugriff ablehnen.
     */
    public function assertTable(string $table): void
    {
        if (\in_array($table, self::BLOCKED_TABLES, true)) {
            throw new AgentException('denied', \sprintf('Table "%s" is not available to agents.', $table));
        }

        if (!preg_match('/^tl_[a-z0-9_]+$/', $table) || !$this->connection->createSchemaManager()->tablesExist([$table])) {
            throw new AgentException('not_found', \sprintf('Table "%s" does not exist.', $table));
        }
    }

    /**
     * Verschachtelte Elemente (ptable = eigene Tabelle): Das Backend-Modul richtet sich nach der obersten Elterntabelle,
     * z. B. News statt Artikel.
     */
    public function rootPtable(string $table, string|null $ptable, int $parentId): string|null
    {
        for ($depth = 0; $ptable === $table && $depth < 32; ++$depth) {
            $parent = $this->connection->fetchAssociative('SELECT pid, ptable FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$parentId]);

            if (false === $parent) {
                break;
            }

            [$ptable, $parentId] = [(string) $parent['ptable'], (int) $parent['pid']];
        }

        return $ptable;
    }

    /**
     * Nie ausgeben (fail-closed): Passwörter, Felder, die das Backend selbst verbirgt (2FA-Geheimnis, Backup-Codes, Sitzung),
     * Spalten ohne DCA-Definition und interne Spalten ohne Eingabefeld (Tokens wie tl_comments_notify.tokenRemove,
     * Protokoll-URLs mit rt) und jedes Feld, dessen Name auf „token“ endet (auch virtuelle Felder, auch mit Eingabefeld).
     * Sichtbar bleiben die Struktur und alles, was das Backend als Formularfeld zeigt.
     */
    public function isHidden(string $table, string $field): bool
    {
        if (self::isSecretName($field)) {
            return true;
        }

        $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null;

        // Die JSON-Zielspalte virtueller Felder (5.7) nur aufgelöst ausgeben, nie roh.
        if (!\is_array($config) || self::flaggedHidden($config) || ($config['virtualTarget'] ?? false)) {
            return true;
        }

        // Virtuelle Felder erben die Verbergung ihrer Zielspalte (nicht deren Markierung als Zielspalte).
        if (isset($config['targetColumn'])) {
            return self::flaggedHidden($GLOBALS['TL_DCA'][$table]['fields'][$config['targetColumn']] ?? []);
        }

        return !isset($config['inputType']) && !\in_array($field, self::STRUCTURE_FIELDS, true) && !\in_array($field, self::READABLE_WITHOUT_INPUT[$table] ?? [], true);
    }

    /**
     * Einsendung (terminal42/contao-leads): value und label als [redacted], wenn die Zeile ein Geheimnis tragen kann
     * (secretLeadRows()). Ohne ID fail-closed geschwärzt. Freitext in anderen Feldern bleibt lesbar (docs/grenzen.md).
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function redactLeadData(array $row): array
    {
        $shown = array_intersect_key($row, ['value' => true, 'label' => true]);

        if ([] === $shown) {
            return $row;
        }

        $secret = !isset($row['id']) || ($this->leadSecrets[(int) $row['id']] ?? $this->secretLeadRows([(int) $row['id']])[(int) $row['id']] ?? true);

        return $secret ? array_map(static fn ($value) => null === $value ? null : '[redacted]', $shown) + $row : $row;
    }

    /**
     * Zeilen von tl_lead_data, deren value/label geschwärzt werden (fail-closed): Name auf „token“; ein zugehöriges
     * Formularfeld (field_id, main_id oder Name im Formular bzw. Hauptformular) vom Typ password oder mit Namen auf „token“;
     * Einsendung oder Formular gibt es nicht mehr oder kein Formularfeld ist mehr zuzuordnen (Typ nicht mehr feststellbar);
     * value oder label ist ein Passwort-Hash (password_get_info(), z. B. nach Umstellen des Felds auf text). Eine Abfrage für
     * alle IDs; das Ergebnis bleibt für decodeRow() im Prozess gemerkt.
     *
     * @param list<int> $ids
     *
     * @return array<int, bool> ID => geschwärzt (nicht vorhandene IDs fehlen)
     */
    public function secretLeadRows(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $match = '(f.id IN (d.field_id, d.main_id) OR (f.name = d.name AND f.pid IN (l.form_id, l.main_id)))';
        $rows = $this->connection->fetchAllAssociative(
            "SELECT d.id, d.value, d.label, (LOWER(d.name) LIKE '%token' OR l.id IS NULL
                OR NOT EXISTS (SELECT 1 FROM tl_form fm WHERE fm.id = l.form_id)
                OR NOT EXISTS (SELECT 1 FROM tl_form_field f WHERE $match)
                OR EXISTS (SELECT 1 FROM tl_form_field f WHERE $match AND (f.type = 'password' OR LOWER(f.name) LIKE '%token'))) AS secret
            FROM tl_lead_data d LEFT JOIN tl_lead l ON l.id = d.pid WHERE d.id IN (?)",
            [array_values(array_unique($ids))],
            [ArrayParameterType::INTEGER],
        );
        $hash = static fn (mixed $value): bool => \is_string($value) && null !== password_get_info($value)['algo'];

        foreach ($rows as $row) {
            $this->leadSecrets[(int) $row['id']] = (bool) $row['secret'] || $hash($row['value']) || $hash($row['label']);
        }

        return array_intersect_key($this->leadSecrets, array_flip($ids));
    }

    /**
     * Zugangsmerkmal nach Namen (Groß-/Kleinschreibung egal): nie lesbar, nie schreibbar, Werte nur als [redacted].
     */
    public static function isSecretName(string $field): bool
    {
        return str_ends_with(strtolower($field), 'token');
    }

    /**
     * Mehrspaltige Eingabe (MultiColumnWizard, multiColumnEditor oder eval.columnFields): das Widget erwartet
     * feld[zeile][spalte]; ein einfacher POST verlöre still Zeilen. Gilt auch für Felder in RSCE-Konfigurationen.
     *
     * @param array<string, mixed> $config
     */
    public static function isMultiColumn(array $config): bool
    {
        $input = $config['inputType'] ?? null;
        $class = \is_string($input) ? ($GLOBALS['BE_FFL'][$input] ?? null) : null;

        return \in_array($input, ['multiColumnWizard', 'multiColumnEditor'], true) || isset($config['eval']['columnFields']) || (\is_string($class) && '' !== $class && is_a($class, self::MULTI_COLUMN_WIDGET, true));
    }

    /**
     * Agenten schreiben das Feld nicht (fail-closed): mehrspaltige Eingabe oder ein inputType ohne vorhandene
     * Widget-Klasse in BE_FFL (das Backend könnte das Feld auch nicht anzeigen, DataContainer::row()).
     *
     * @param array<string, mixed> $config
     */
    public static function unsupportedWidget(array $config): bool
    {
        $input = $config['inputType'] ?? null;

        if (!\is_string($input) || '' === $input) {
            return false;
        }

        $class = $GLOBALS['BE_FFL'][$input] ?? null;

        // og_properties (numero2/contao-opengraph3) nur mit einer gemessenen Widget-Klasse (OpenGraphProperties::post()).
        return self::isMultiColumn($config) || !\is_string($class) || '' === $class || !class_exists($class) || (OpenGraphProperties::applies($config) && !OpenGraphProperties::supported($class)) || ('rowWizard' === $input && !self::simpleRows($config));
    }

    /**
     * rowWizard nur mit einfachen Spalten (ROW_COLUMN_INPUTS): Datei-, Seiten-, Picker- und verschachtelte Spalten umgingen
     * Pfad-, Mount- und Formprüfung der Bridge (Spaltenwerte laufen nicht durch toPost()); Spalten ohne inputType
     * (input_field_callback) verwirft das Widget still.
     *
     * @param array<string, mixed> $config
     */
    public static function simpleRows(array $config): bool
    {
        if ([] === self::rowColumns($config)) {
            return false;
        }

        foreach (self::rowColumns($config) as $column) {
            if (!\is_array($column) || !\in_array($column['inputType'] ?? null, self::ROW_COLUMN_INPUTS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Spalten eines rowWizard: fields oder eval.fields (RowWizard::getAttributesFromDca() nimmt beide).
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function rowColumns(array $config): array
    {
        return (array) ($config['fields'] ?? $config['eval']['fields'] ?? []);
    }

    /**
     * Werte unter Schlüsseln auf „token“ (beliebig tief) als [redacted]; null bleibt null.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function redactSecretKeys(array $data): array
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && self::isSecretName($key) && null !== $value) {
                $data[$key] = '[redacted]';
            } elseif (\is_array($value)) {
                $data[$key] = self::redactSecretKeys($value);
            }
        }

        return $data;
    }

    /**
     * Gespeicherter JSON-Text ohne bekannte Struktur (rsce_data ohne Konfiguration): Werte unter Schlüsseln auf „token“ als
     * [redacted]; Text, der sich nicht dekodieren lässt und „token“ enthält, ganz (fail-closed). Sonst unverändert.
     */
    public static function redactSecretJson(mixed $raw): mixed
    {
        if (!\is_string($raw)) {
            return $raw;
        }

        $data = json_decode($raw, true);

        if (\is_array($data)) {
            $redacted = self::redactSecretKeys($data);

            return $redacted === $data ? $raw : (string) json_encode($redacted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return 1 === preg_match('/token/i', $raw) ? '[redacted]' : $raw;
    }

    /**
     * Wie load(), für Befehle mit eigenem Backend-Kontext (record:get --palette).
     */
    public function assertReadable(string $table): void
    {
        $this->load($table);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function flaggedHidden(array $config): bool
    {
        return 'password' === ($config['inputType'] ?? null) || ($config['eval']['doNotShow'] ?? false) || ($config['eval']['hideInput'] ?? false);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function fingerprint(array $row): string
    {
        return $this->fingerprints->of($row);
    }

    /**
     * Virtuelle Felder (Contao 5.7, targetColumn) aus ihrer JSON-Spalte holen; die Spalte selbst entfällt.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function expandVirtual(string $table, array $row): array
    {
        $targets = [];

        foreach ($GLOBALS['TL_DCA'][$table]['fields'] ?? [] as $field => $config) {
            $target = $config['targetColumn'] ?? null;

            if (\is_string($target) && \array_key_exists($target, $row)) {
                $json = json_decode((string) $row[$target], true);
                $row[$field] = \is_array($json) ? ($json[$field] ?? null) : null;
                $targets[$target] = true;
            }
        }

        return array_diff_key($row, $targets);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function decodeRow(string $table, array $row): array
    {
        $decoded = [];

        if (self::LEAD_DATA === $table) {
            $row = $this->redactLeadData($row);
        }

        foreach ($this->expandVirtual($table, $row) as $field => $value) {
            if (!$this->isHidden($table, (string) $field)) {
                $decoded[$field] = $this->decodeField($table, (string) $field, $value, $row);
            }
        }

        return $decoded;
    }

    /**
     * Gespeicherten Wert für JSON lesbar machen. Serialisierte Arrays nur bei Feldern, die laut DCA Arrays speichern
     * (ein Textfeld mit serialisiertem Inhalt bleibt Text). rsce_data eines rsce_*-Typs mit Konfiguration als Objekt.
     *
     * @param array<string, mixed> $row Datensatz (für den Typ bei rsce_data)
     */
    public function decodeField(string $table, string $field, mixed $value, array $row = []): mixed
    {
        if ('tl_event_registration' === $table && 'form_data' === $field && \is_string($value)) {
            $value = $this->redactFormData($value);
        }

        if ('rsce_data' === $field) {
            return $this->customElements->decode((string) ($row['type'] ?? ''), $value);
        }

        return self::decodeValue($GLOBALS['TL_DCA'][$table]['fields'][$field] ?? [], $value);
    }

    /**
     * Wert nach Feldkonfiguration (DCA oder RSCE-Konfiguration).
     *
     * @param array<string, mixed> $config
     */
    public static function decodeValue(array $config, mixed $value): mixed
    {
        $eval = $config['eval'] ?? [];
        $inputType = $config['inputType'] ?? null;
        $multiple = (bool) ($eval['multiple'] ?? false);

        // Einfache Checkbox: die Datenbank liefert 0/1 oder ''/'1', ein virtuelles Feld (5.7) true oder nichts.
        if ('checkbox' === $inputType && !$multiple && !isset($config['options']) && !isset($config['options_callback']) && !isset($config['foreignKey']) && (null === $value || \is_scalar($value))) {
            return \in_array($value, [1, '1', true], true);
        }

        if (OpenGraphProperties::applies($config)) {
            return OpenGraphProperties::decode($value);
        }

        if (!\is_string($value)) {
            return $value;
        }

        if (\in_array($eval['rgxp'] ?? null, ['date', 'time', 'datim'], true) && ctype_digit($value)) {
            return (int) $value;
        }

        // Binäre UUIDs (Dateiauswahl) als Text; 16 Null-Bytes bedeuten „keine Datei“.
        if ('fileTree' === $inputType && !$multiple) {
            return self::uuid($value);
        }

        if (($multiple || \in_array($inputType, self::ARRAY_WIDGETS, true)) && str_starts_with($value, 'a:')) {
            $array = @unserialize($value, ['allowed_classes' => false]);

            if (\is_array($array)) {
                if ('rowWizard' === $inputType) {
                    // Datei-Spalten (Feld gesperrt, simpleRows()) speichern binäre UUIDs; als Text, sonst ersetzte die
                    // JSON-Ausgabe sie durch U+FFFD.
                    array_walk_recursive($array, static function (mixed &$cell): void {
                        $cell = \is_string($cell) && !mb_check_encoding($cell, 'UTF-8') ? self::uuid($cell) : $cell;
                    });
                }

                return 'fileTree' === $inputType ? array_map(self::uuid(...), $array) : $array;
            }
        }

        // Mehrfachauswahl mit eval.csv (z. B. countryselect_exclude): als Liste, wie record:create sie annimmt; sonst
        // scheiterte der Rundlauf an „Ungültige Auswahl“ (Matrix Formular-Erweiterungen 07.10.2026). Widgets, die selbst
        // einen Komma-Text lesen (LIST_AS_STRING_WIDGETS), bleiben Text.
        if ($multiple && isset($eval['csv']) && '' !== $eval['csv'] && '' !== $value && !\in_array($inputType, RecordWriter::LIST_AS_STRING_WIDGETS, true)) {
            return explode($eval['csv'], $value);
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            return 16 === \strlen($value) ? self::uuid($value) : base64_encode($value);
        }

        return $value;
    }

    /**
     * Formulardaten einer Anmeldung ohne Storno-Schlüssel: die Schlüssel event_registration_uuid(s) entfallen, jeder Wert,
     * der die uuid einer Anmeldung enthält, wird geschwärzt (fail-closed, auch unter anderem Namen oder verschachtelt),
     * ebenso jeder Wert unter einem Schlüssel auf „token“ (z. B. bookingToken).
     */
    public function redactFormData(string $formData): string
    {
        $data = json_decode($formData, true);

        if (!\is_array($data)) {
            return $this->redactValues([$formData])[0];
        }

        return (string) json_encode($this->redactValues(self::redactHashes(self::redactSecretKeys($this->redactFormSecrets(array_diff_key($data, array_flip(self::REGISTRATION_UUID_KEYS)))))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Werte von Formularfeldern vom Typ password und unter Namen wie apiKey, pin, secret als [redacted], beliebig tief. Die Anmeldung
     * nennt ihr Formular nicht verlässlich, darum zählen password-Felder aller Formulare (fail-closed).
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function redactFormSecrets(array $data): array
    {
        $this->passwordFormFields ??= array_map(static fn ($name): string => strtolower((string) $name), $this->connection->fetchFirstColumn("SELECT DISTINCT name FROM tl_form_field WHERE type = 'password'"));

        foreach ($data as $key => $value) {
            if (null !== $value && (\in_array(strtolower((string) $key), $this->passwordFormFields, true) || preg_match(self::SECRET_FORM_KEY, (string) $key))) {
                $data[$key] = '[redacted]';
            } elseif (\is_array($value)) {
                $data[$key] = $this->redactFormSecrets($value);
            }
        }

        return $data;
    }

    /**
     * Jeder Textwert, der ein Passwort-Hash ist (password_get_info(), wie secretLeadRows()), beliebig tief als [redacted].
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function redactHashes(array $data): array
    {
        foreach ($data as $key => $value) {
            if (\is_array($value)) {
                $data[$key] = self::redactHashes($value);
            } elseif (\is_string($value) && null !== password_get_info($value)['algo']) {
                $data[$key] = '[redacted]';
            }
        }

        return $data;
    }

    /**
     * Prüft jeden Schlüssel und Text nach JSON-, URL- und HTML-Dekodierung, mit und ohne Bindestriche; ein Treffer
     * schwärzt den ganzen Wert (ein Teil ersetzen ließe kodierte Reste stehen).
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function redactValues(array $data): array
    {
        $candidates = [];
        array_walk_recursive($data, static function (mixed $value) use (&$candidates): void {
            if (\is_string($value)) {
                $candidates[] = $value;
            }
        });
        $candidates = [...$candidates, ...array_map('strval', array_keys($data))];
        $found = [];

        foreach ($candidates as $text) {
            foreach (self::uuidsIn($text) as $uuid) {
                $found[$uuid] = true;
            }
        }

        if ([] === $found) {
            return $data;
        }

        $known = array_map('strtolower', array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT uuid FROM tl_event_registration WHERE uuid IN (?)',
            [array_keys($found)],
            [ArrayParameterType::STRING],
        )));

        if ([] === $known) {
            return $data;
        }

        $walk = static function (array $values) use (&$walk, $known): array {
            $result = [];

            foreach ($values as $key => $value) {
                if (array_intersect(self::uuidsIn((string) $key), $known)) {
                    $key = '[redacted]';
                }

                $result[$key] = \is_array($value) ? $walk($value) : (\is_string($value) && array_intersect(self::uuidsIn($value), $known) ? '[redacted]' : $value);
            }

            return $result;
        };

        return $walk($data);
    }

    /**
     * @return list<string> UUIDs in kanonischer Form (klein, mit Bindestrichen)
     */
    private static function uuidsIn(string $text): array
    {
        $plain = strtolower(html_entity_decode(rawurldecode(rawurldecode($text)), ENT_QUOTES | ENT_HTML5));
        $plain = preg_replace('/[^0-9a-f]/', '', $plain) ?? '';
        $uuids = [];

        // Jede 32-stellige Hex-Folge in der um Trennzeichen bereinigten Fassung (fängt auch fehlende oder kodierte Bindestriche).
        for ($i = 0, $n = \strlen($plain) - 31; $i < $n; ++$i) {
            $hex = substr($plain, $i, 32);
            $uuids[] = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        }

        return array_values(array_unique($uuids));
    }

    private static function uuid(mixed $value): mixed
    {
        if (!\is_string($value) || 16 !== \strlen($value)) {
            return $value;
        }

        return str_repeat("\0", 16) === $value ? '' : StringUtil::binToUuid($value);
    }

    private function load(string $table): void
    {
        $this->assertTable($table);

        if (\in_array($table, self::UNREADABLE_TABLES, true)) {
            throw new AgentException('denied', \sprintf('Table "%s" holds copies of other records or tokens and is not readable by agents.', $table));
        }

        $this->framework->initialize();
        Controller::loadDataContainer($table);

        if (DC_Table::class !== ($GLOBALS['TL_DCA'][$table]['config']['dataContainer'] ?? null)) {
            throw new AgentException('invalid_input', \sprintf('Table "%s" is not edited with DC_Table.', $table));
        }
    }
}
