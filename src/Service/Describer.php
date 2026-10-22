<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Config;
use Contao\Controller;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DataContainer;
use Contao\DC_Table;
use Contao\System;
use Contao\Widget;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Backend\BackendContext;
use Mandrael\ContaoAgentBridgeBundle\Backend\DcAgent;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Beschreibt, was ein Agent schreiben kann: erlaubte Typen und je Palette die Felder mit Eingabeformat, Pflicht,
 * Optionen und Subpaletten. Rechte wie im Backend des zugeordneten Benutzers; nur lesend.
 */
class Describer
{
    // Tabellen, deren Palette ein Typ ist, für den das Backend eigene Rechte kennt.
    private const TYPE_PERMISSIONS = [
        'tl_content' => ContaoCorePermissions::USER_CAN_ACCESS_ELEMENT_TYPE,
        'tl_module' => ContaoCorePermissions::USER_CAN_ACCESS_FRONTEND_MODULE_TYPE,
        'tl_form_field' => ContaoCorePermissions::USER_CAN_ACCESS_FIELD_TYPE,
    ];

    // Wofür eine RSCE-Konfiguration gilt (`types`, Standard alle drei).
    private const RSCE_KINDS = ['tl_content' => 'content', 'tl_module' => 'module', 'tl_form_field' => 'form'];

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly BackendContext $backend,
        private readonly Connection $connection,
        private readonly RecordReader $reader,
        private readonly Security $security,
        private readonly CustomElementData $customElements,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function types(string $operator): array
    {
        $this->backend->assertOperator($operator);
        // BE_MOD (für moduleFor) ist erst nach der Initialisierung bekannt.
        $this->framework->initialize();

        // Typrechte gelten modulübergreifend; ein Benutzer ohne Artikelmodul darf z. B. Modultypen sehen.
        return $this->inBackend($operator, $this->backend->moduleFor('tl_content', 'tl_article'), 'tl_content', [], function (): array {
            System::loadLanguageFile('modules');

            return [
                'content_elements' => $this->typeList($GLOBALS['TL_CTE'] ?? [], ContaoCorePermissions::USER_CAN_ACCESS_ELEMENT_TYPE, 'CTE'),
                'frontend_modules' => $this->typeList($GLOBALS['FE_MOD'] ?? [], ContaoCorePermissions::USER_CAN_ACCESS_FRONTEND_MODULE_TYPE, 'FMD'),
                'form_fields' => $this->typeList($GLOBALS['TL_FFL'] ?? [], ContaoCorePermissions::USER_CAN_ACCESS_FIELD_TYPE, 'FFL'),
            ];
        }, false);
    }

    /**
     * Ohne Palette: Liste der Paletten. Mit Palette (bei tl_content der Typ): Felder in Backend-Reihenfolge.
     *
     * @return array<string, mixed>
     */
    public function table(string $table, string|null $palette, string|null $ptable, string $operator): array
    {
        $this->backend->assertOperator($operator);
        // BE_MOD (für moduleFor) ist erst nach der Initialisierung bekannt.
        $this->framework->initialize();
        $this->reader->assertTable($table);
        $ptable ??= 'tl_content' === $table ? 'tl_article' : null;

        $query = $ptable === $table ? ['ptable' => $table] : [];

        return $this->inBackend($operator, $this->backend->moduleFor($table, $ptable), $table, $query, function () use ($table, $palette, $ptable): array {
            $dca = $GLOBALS['TL_DCA'][$table] ?? [];

            if (DC_Table::class !== ($dca['config']['dataContainer'] ?? null)) {
                throw new AgentException('invalid_input', \sprintf('Table "%s" is not edited with DC_Table.', $table));
            }

            $palettes = array_filter(array_diff_key($dca['palettes'] ?? [], ['__selector__' => true]), 'is_string');

            if (null === $palette) {
                return ['table' => $table, 'ptable' => $dca['config']['ptable'] ?? $ptable, 'palettes' => array_keys($palettes), 'selectors' => $dca['palettes']['__selector__'] ?? []];
            }

            // RSCE-Typen haben keine statische Palette; RSCE baut sie erst für einen Datensatz. Hier aus der Konfiguration.
            $rsce = isset($palettes[$palette]) ? null : $this->customElements->config($palette);

            if (!isset($palettes[$palette]) && (null === $rsce || !\in_array(self::RSCE_KINDS[$table] ?? null, $rsce['types'] ?? ['content', 'module', 'form'], true))) {
                throw new AgentException('invalid_input', \sprintf('Unknown palette "%s" of %s (describe %s lists them).', $palette, $table, $table));
            }

            $this->assertTypeAllowed($table, $palette);

            $dc = null === $rsce ? null : new DcAgent($table);
            $legends = $this->legends($table, $palettes[$palette] ?? $this->rscePalette($dc, $rsce));
            $dc ??= new DcAgent($table);

            // Optionen hängen oft vom Datensatz ab (Typ, Elterntabelle): Muster mit Standardwerten.
            $defaults = array_map(static fn ($config) => $config['default'] ?? null, $dca['fields'] ?? []);
            $dc->setActiveRecord(['id' => 0, 'pid' => 0, 'ptable' => $ptable, 'type' => $palette] + array_filter($defaults, static fn ($value) => is_scalar($value)));

            $fields = [];
            $queue = array_merge(...array_values($legends));

            while (null !== ($field = array_shift($queue))) {
                if (!isset($fields[$field])) {
                    $fields[$field] = null !== $rsce && 'rsce_data' === $field ? $this->rsceData($palette, $rsce) : $this->field($table, $field, $dc);
                    array_push($queue, ...array_merge(...array_values($fields[$field]['subpalettes'] ?? [])));
                }
            }

            return ['table' => $table, 'palette' => $palette, 'ptable' => $dc->parentTable, 'legends' => $legends, 'fields' => $fields];
        });
    }

    /**
     * Palette, die RSCE für den Typ baut (generatePalette: Standardfelder, Vorlage, Schutz, Sichtbarkeit), mit rsce_data als
     * einzigem RSCE-Feld in eigener Legende. Die rsce_field_*-Felder entstehen erst zum Datensatz; sie stehen in rsce_data.
     *
     * @param array<string, mixed> $config
     */
    private function rscePalette(DcAgent $dc, array $config): string
    {
        return str_replace(',rsce_data', ';{rsce_legend},rsce_data', $this->customElements->palette($dc, $config));
    }

    /**
     * Das Feld rsce_data: Schema der Konfiguration und Beispielobjekt im Format von record:get.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function rsceData(string $type, array $config): array
    {
        // Ein Unterfeld mit nicht unterstütztem Widget (irgendwo in der Konfiguration) sperrt rsce_data des ganzen Typs.
        $locked = $this->customElements->hasUnsupportedWidget($type) ? ['writable' => false, 'reason' => 'unsupported_widget'] : [];

        return [
            'label' => self::label($config['label'] ?? null, $type),
            'input' => 'rsce_data',
            'json' => 'object with the keys of "schema"; send only the keys that change, a list always whole (every entry with all its fields)',
            'schema' => (object) $this->rsceSchema($config['fields']),
            'example' => $this->customElements->example($type),
        ] + $locked;
    }

    /**
     * Felder der RSCE-Konfiguration: Gruppen und Standardfelder stehen nicht in rsce_data und fehlen.
     *
     * @param array<mixed> $fields
     * @param bool         $inSecret unterhalb einer geheimen Liste: alle Unterfelder gelten als geheim
     *
     * @return array<string, mixed>
     */
    private function rsceSchema(array $fields, bool $inSecret = false): array
    {
        $schema = [];

        foreach ($fields as $name => $config) {
            if (!CustomElementData::isData($config)) {
                continue;
            }

            $eval = $config['eval'] ?? [];
            $input = $config['inputType'];
            $default = $config['default'] ?? null;
            $depends = $config['dependsOn'] ?? null;
            $depends = \is_string($depends) ? ['field' => $depends] : $depends;
            $file = 'fileTree' === $input;
            $multiple = (bool) ($eval['multiple'] ?? false);
            // Token-Unterfelder: kein Standardwert, keine Optionen (beides könnte das Geheimnis zeigen), nicht schreibbar.
            $secret = $inSecret || CustomElementData::isSecretSubfield((string) $name, $config);

            // Standardwerte von Listen können geheime Unterfelder enthalten: wie beim Lesen schwärzen.
            if (!$secret && 'list' === $input && \is_array($default)) {
                $sub = \is_array($config['fields'] ?? null) ? $config['fields'] : [];
                $default = RecordReader::redactSecretKeys(array_map(static fn ($entry) => \is_array($entry) ? CustomElementData::redactConfigured($sub, $entry) : $entry, $default));
            }

            $schema[$name] = array_filter([
                'label' => self::label($config['label'] ?? null, (string) $name),
                'description' => \is_array($config['label'] ?? null) && '' !== ($config['label'][1] ?? '') ? $config['label'][1] : null,
                'input' => $input,
                'json' => match (true) {
                    'list' === $input => 'list of objects'.(isset($config['minItems']) ? '; minItems '.(int) $config['minItems'].' is informational, not enforced' : ''),
                    $file => ($multiple ? 'list of ' : '').'path under files/, UUID or {uuid, path}',
                    default => self::jsonFormat($config),
                },
                'mandatory' => ($eval['mandatory'] ?? false) ? true : null,
                'rgxp' => $eval['rgxp'] ?? null,
                'maxlength' => $eval['maxlength'] ?? null,
                'default' => !$secret && ((is_scalar($default) && '' !== $default) || (\is_array($default) && [] !== $default)) ? $default : null,
                'options' => $secret || 'bool' === self::jsonFormat($config) ? null : self::rsceOptions($config['options'] ?? null),
                'writable' => $secret || CustomElementData::unsupportedSubfield($config) ? false : null,
                'reason' => $secret ? 'secret' : (CustomElementData::unsupportedSubfield($config) ? 'unsupported_widget' : null),
                'dependsOn' => \is_array($depends) ? $depends : null,
                'extensions' => $file ? ($eval['extensions'] ?? null) : null,
                'filesOnly' => $file && ($eval['filesOnly'] ?? false) ? true : null,
                'maxItems' => isset($config['maxItems']) ? (int) $config['maxItems'] : null,
                'minItems' => isset($config['minItems']) ? (int) $config['minItems'] : null,
                'fields' => 'list' === $input ? (object) $this->rsceSchema(\is_array($config['fields'] ?? null) ? $config['fields'] : [], $secret) : null,
            ], static fn ($value) => null !== $value && [] !== $value);
        }

        return $schema;
    }

    /**
     * Optionen aus der RSCE-Konfiguration (Liste von Werten oder Wert => Bezeichnung, auch gruppiert); Callbacks fehlen.
     */
    private static function rsceOptions(mixed $options): object|null
    {
        if (!\is_array($options) || [] === $options) {
            return null;
        }

        $result = [];

        foreach ($options as $key => $option) {
            $value = array_is_list($options) && !\is_array($option) ? $option : $key;
            $result[(string) $value] = \is_array($option) ? (self::rsceOptions($option) ?? (object) []) : (string) $option;
        }

        return (object) $result;
    }

    /**
     * Datensatz nur mit den Feldern seiner aktiven Palette (samt aktiver Subpaletten), die der Benutzer bearbeiten darf:
     * genau die Nutzlast, die record:create für eine Kopie und record:update annehmen.
     *
     * @return array<string, mixed>
     */
    public function recordPalette(string $table, int $id, string $operator): array
    {
        $this->backend->assertOperator($operator);
        // BE_MOD (für moduleFor) ist erst nach der Initialisierung bekannt.
        $this->framework->initialize();
        $this->reader->assertReadable($table);

        $raw = $this->connection->fetchAssociative('SELECT * FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$id]);

        if (false === $raw) {
            throw new AgentException('not_found', \sprintf('Record %s.id=%d does not exist.', $table, $id));
        }

        $ptable = ($raw['ptable'] ?? '') ?: null;
        $module = $this->backend->moduleFor($table, $this->reader->rootPtable($table, $ptable, (int) ($raw['pid'] ?? 0)));
        $query = ['act' => 'edit', 'id' => $id] + ($ptable === $table ? ['ptable' => $table] : []);

        return $this->inBackend($operator, $module, $table, $query, function () use ($table, $id, $raw): array {
            // Wie das Bearbeiten im Backend: Konstruktor (Leserecht, onload_callback) und getPalette() (Kombination
            // aller Schalter, aktive Subpaletten, onpalette_callback).
            $dc = new DcAgent($table);

            if (!$this->security->isGranted(ContaoCorePermissions::DC_PREFIX.$table, new UpdateAction($table, $raw))) {
                throw new AgentException('denied', \sprintf('The backend user may not edit %s.id=%d.', $table, $id));
            }

            $this->assertTypeAllowed($table, (string) ($raw['type'] ?? ''));

            // Widgets, die nichts übermitteln (dcaWizard), kann kein Update schreiben; sie gehören nicht in die Nutzlast.
            // Nur ohne Wert weglassen: ein eigenes Widget, das erst im Konstruktor übermittelt, behält so seinen Wert
            // in der Kopie (der Klassenstandard ist dann falsch, ein gespeicherter Wert belegt das Gegenteil).
            $decoded = $this->reader->decodeRow($table, $raw);
            $fields = array_filter(array_merge(...array_values($this->legends($table, $dc->getPalette()))), static fn (string $field): bool => self::submitsInput($GLOBALS['TL_DCA'][$table]['fields'][$field]['inputType'] ?? null) || !\in_array($decoded[$field] ?? null, [null, '', []], true));
            $dca = $GLOBALS['TL_DCA'][$table]['fields'] ?? [];
            // Felder der Palette, die kein Agent schreiben kann (MultiColumnWizard, Widget ohne Klasse): nicht in die
            // Nutzlast (die Kopie scheiterte sonst an der Sperre), sondern als Namen in locked_fields; die Kopie verliert sie.
            $locked = array_values(array_filter($fields, static fn (string $field): bool => RecordReader::unsupportedWidget($dca[$field] ?? [])));
            $record = array_diff_key(array_intersect_key($decoded, array_flip($fields)), array_flip($locked));

            // Eine Kopie mit dieser Nutzlast verliert jeden gespeicherten Wert außerhalb (inaktive Subpalette, kein Feldrecht,
            // Spalte ohne DCA); dort gilt dann der Standard. Ohne Vergleich mit Standards (Closures, oncreate_callback): jeder
            // Wert außer NULL, leere Texte getrennt. Verborgene Felder (Passwort, 2FA, ohne Eingabefeld) kann keine Kopie schreiben.
            $outside = array_filter(
                $this->reader->expandVirtual($table, $raw),
                fn ($value, $field): bool => null !== $value && !\array_key_exists($field, $record) && !\in_array($field, ['id', 'pid', 'ptable', 'sorting', 'tstamp', ...$locked], true) && (!isset($dca[$field]) || !$this->reader->isHidden($table, (string) $field)),
                ARRAY_FILTER_USE_BOTH,
            );
            $empty = array_keys(array_filter($outside, static fn ($value): bool => '' === $value));
            $notInPayload = array_values(array_diff(array_keys($outside), $empty));

            // Duplizieren im Backend setzt doNotCopy- und fallback-Felder zurück (z. B. tl_news.published); eine Kopie per create übernimmt sie.
            $doNotCopy = array_keys(array_filter($record, static fn ($value, $field): bool => (bool) (($dca[$field]['eval']['doNotCopy'] ?? false) || ($dca[$field]['eval']['fallback'] ?? false)), ARRAY_FILTER_USE_BOTH));

            return ['table' => $table, 'id' => $id, 'fingerprint' => $this->reader->fingerprint($raw), 'record' => (object) $record, 'not_in_payload' => $notInPayload, 'not_in_payload_empty' => $empty, 'not_in_payload_count' => \count($outside), 'do_not_copy' => $doNotCopy, 'locked_fields' => $locked];
        });
    }

    /**
     * Nur lesen: Transaktion, die immer zurückgerollt wird, falls Callbacks beim Laden schreiben.
     *
     * @param array<string, string|int>        $query
     * @param \Closure(): array<string, mixed> $work
     *
     * @return array<string, mixed>
     */
    private function inBackend(string $operator, string $module, string $table, array $query, \Closure $work, bool $checkModule = true): array
    {
        $this->connection->beginTransaction();

        try {
            $this->backend->enter($operator, ['do' => $module, 'table' => $table] + $query);

            // Wie das Backend: ohne Zugriff auf das Modul keine Einsicht in dessen Tabellen.
            if ($checkModule && !$this->security->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, $module)) {
                throw new AgentException('denied', \sprintf('The backend user may not access module "%s".', $module));
            }

            Controller::loadDataContainer($table);
            System::loadLanguageFile('default');
            System::loadLanguageFile($table);

            return $work();
        } catch (AccessDeniedException $e) {
            throw new AgentException('denied', $e->getMessage());
        } finally {
            $this->connection->rollBack();
        }
    }

    private function assertTypeAllowed(string $table, string $type): void
    {
        if (isset(self::TYPE_PERMISSIONS[$table]) && !$this->security->isGranted(self::TYPE_PERMISSIONS[$table], $type)) {
            throw new AgentException('denied', \sprintf('The backend user may not use type "%s".', $type));
        }
    }

    /**
     * @param array<mixed> $types
     *
     * @return array<string, mixed>
     */
    private function typeList(array $types, string $permission, string $language): array
    {
        $result = [];

        foreach ($types as $key => $value) {
            if (\is_array($value)) {
                if ([] !== ($group = $this->typeList($value, $permission, $language))) {
                    $result[$key] = $group;
                }
            } elseif ($this->security->isGranted($permission, $key)) {
                $result[$key] = self::label($GLOBALS['TL_LANG'][$language][$key] ?? null, (string) $key);
            }
        }

        return $result;
    }

    /**
     * Palette „{legend},a,b;{legend2:hide},c“ in Legenden mit den Feldern, die der Benutzer bearbeiten darf.
     *
     * @return array<string, list<string>>
     */
    private function legends(string $table, string $palette): array
    {
        $legends = [];

        foreach (explode(';', $palette) as $group) {
            $legend = 'fields';
            $fields = [];

            // getPalette() rahmt aktive Subpaletten mit [schalter] … [EOF]; die Marker sind keine Felder.
            foreach (array_map('trim', explode(',', $group)) as $token) {
                if (preg_match('/^\{(\w+)(:\w+)?\}$/', $token, $match)) {
                    $legend = $match[1];
                } elseif ($this->editable($table, $token)) {
                    $fields[] = $token;
                }
            }

            if ([] !== $fields) {
                $legends[$legend] = [...$legends[$legend] ?? [], ...$fields];
            }
        }

        return $legends;
    }

    private function editable(string $table, string $field): bool
    {
        return isset($GLOBALS['TL_DCA'][$table]['fields'][$field])
            && (!DataContainer::isFieldExcluded($table, $field) || $this->security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table.'::'.$field));
    }

    /**
     * @return array<string, mixed>
     */
    private function field(string $table, string $field, DcAgent $dc): array
    {
        $config = $GLOBALS['TL_DCA'][$table]['fields'][$field];
        $eval = $config['eval'] ?? [];
        // Verborgene Felder (Token, Passwort, 2FA): weder Standardwert noch Optionen, beides könnte den Wert zeigen.
        $hidden = $this->reader->isHidden($table, $field);
        $default = $hidden ? null : ($config['default'] ?? null);
        $json = self::jsonFormat($config);
        $reason = match (true) {
            RecordReader::isSecretName($field) => 'secret',
            RecordReader::unsupportedWidget($config) => 'unsupported_widget',
            default => null,
        };

        return array_filter([
            'label' => self::label(($config['label'] ?? null) ?: ($GLOBALS['TL_LANG'][$table][$field] ?? null), $field),
            'input' => $config['inputType'] ?? null,
            'json' => $json,
            'mandatory' => ($eval['mandatory'] ?? false) ? true : null,
            'unique' => ($eval['unique'] ?? false) ? true : null,
            'rgxp' => $eval['rgxp'] ?? null,
            'maxlength' => $eval['maxlength'] ?? null,
            'default' => (is_scalar($default) && '' !== $default) || (\is_array($default) && [] !== $default) ? $default : null,
            'options' => 'bool' === $json || $hidden ? null : $this->options($table, $field, $config, $dc),
            // og_properties (numero2/contao-opengraph3): erlaubte property je og_type ('' = ohne og_type).
            'properties' => OpenGraphProperties::applies($config) && null === $reason ? (object) OpenGraphProperties::catalog($table) : null,
            'subpalettes' => $this->subpalettes($table, $field),
            // Contao speichert readonly- und disabled-Felder nicht (Widget::submitInput); record:update meldet not_in_palette.
            'readonly' => ($eval['readonly'] ?? false) ? true : null,
            'disabled' => ($eval['disabled'] ?? false) ? true : null,
            'writable' => null !== $reason || 'password' === ($config['inputType'] ?? null) || ($eval['readonly'] ?? false) || ($eval['disabled'] ?? false) || !self::submitsInput($config['inputType'] ?? null) ? false : null,
            'reason' => $reason,
        ], static fn ($value) => null !== $value && [] !== $value);
    }

    /**
     * Optionen wie das Backend-Widget (options, options_callback, foreignKey, reference).
     *
     * @param array<string, mixed> $config
     */
    private function options(string $table, string $field, array $config, DcAgent $dc): object|null
    {
        if (!isset($config['options']) && !isset($config['options_callback']) && !isset($config['foreignKey'])) {
            return null;
        }

        try {
            $attributes = Widget::getAttributesFromDca($config, $field, null, $field, $table, $dc);
        } catch (\Throwable) {
            // ponytail: Optionen, die einen gespeicherten Datensatz brauchen, fehlen hier; record:get zeigt den Wert.
            return null;
        }

        $options = self::compactOptions($attributes['options'] ?? []);

        // Leer heißt hier meist: die Optionen hängen von einem gespeicherten Datensatz ab.
        return [] === get_object_vars($options) ? null : $options;
    }

    /**
     * [{value, label}] zu {value: label}; Gruppen bleiben verschachtelt. Objekt, damit JSON die Werte als Schlüssel behält.
     *
     * @param array<mixed> $options
     */
    private static function compactOptions(array $options): object
    {
        $result = [];

        foreach ($options as $key => $option) {
            if (\is_array($option) && \array_key_exists('value', $option)) {
                $result[(string) $option['value']] = (string) ($option['label'] ?? $option['value']);
            } elseif (\is_array($option)) {
                $result[(string) $key] = self::compactOptions($option);
            }
        }

        return (object) $result;
    }

    /**
     * Subpaletten eines Schalterfelds: Checkbox → Schlüssel "1", Auswahl → Schlüssel = Wert.
     *
     * @return array<string, list<string>>
     */
    private function subpalettes(string $table, string $field): array
    {
        if (!\in_array($field, $GLOBALS['TL_DCA'][$table]['palettes']['__selector__'] ?? [], true)) {
            return [];
        }

        $result = [];

        foreach ($GLOBALS['TL_DCA'][$table]['subpalettes'] ?? [] as $key => $fields) {
            $value = $key === $field ? '1' : (str_starts_with((string) $key, $field.'_') ? substr((string) $key, \strlen($field) + 1) : null);

            if (null !== $value && \is_string($fields)) {
                $result[$value] = array_values(array_filter(array_map('trim', explode(',', $fields)), fn (string $name): bool => $this->editable($table, $name)));
            }
        }

        return $result;
    }

    /**
     * Ob das Backend-Widget seinen Wert übermittelt (Widget::submitInput(), Standard der Klasse). dcaWizard tut es nie:
     * Contao ruft save() nicht auf; die Daten liegen in Kindtabellen. Am Widget ermittelt, nicht über eine Namensliste.
     */
    private static function submitsInput(mixed $input): bool
    {
        $class = \is_string($input) ? ($GLOBALS['BE_FFL'][$input] ?? null) : null;

        if (null === $class || !class_exists($class)) {
            return true;
        }

        $reflection = new \ReflectionClass($class);

        // Überschreibt die Klasse submitInput(), entscheidet sie zur Laufzeit; dann im Zweifel schreibbar.
        return (bool) $reflection->getDefaultProperties()['blnSubmitInput'] || Widget::class !== $reflection->getMethod('submitInput')->getDeclaringClass()->getName();
    }

    /**
     * Wie der Wert im JSON für record:create/update anzugeben ist (dasselbe Format liefert record:get).
     *
     * @param array<string, mixed> $config
     */
    private static function jsonFormat(array $config): string
    {
        $eval = $config['eval'] ?? [];
        $input = $config['inputType'] ?? '';
        $multiple = (bool) ($eval['multiple'] ?? false);
        $rgxp = $eval['rgxp'] ?? null;

        return match (true) {
            \in_array($rgxp, ['date', 'time', 'datim'], true) => 'timestamp (int) or string "'.Config::get($rgxp.'Format').'"',
            'checkbox' === $input && !$multiple && !isset($config['options']) && !isset($config['options_callback']) && !isset($config['foreignKey']) => 'bool',
            'inputUnit' === $input, 'timePeriod' === $input => 'object {value, unit}',
            'trbl' === $input => 'object {top, right, bottom, left, unit}',
            'imageSize' === $input => 'list [width, height, mode]',
            'keyValueWizard' === $input => 'list of {key, value}',
            'optionWizard' === $input => 'list of {value, label, default, group}',
            'tableWizard' === $input => 'list of rows (list of strings)',
            'rowWizard' === $input => 'list of rows {'.implode(', ', [...array_map(self::rowColumn(...), array_keys(RecordReader::rowColumns($config)), RecordReader::rowColumns($config)), ...(\in_array('enable', (array) ($eval['actions'] ?? []), true) ? ['enable: "1" or null'] : [])]).'}, every column in every row'.(isset($eval['min']) || isset($eval['max']) ? ', '.($eval['min'] ?? 0).' to '.($eval['max'] ?? 'any number of').' rows' : ''),
            'moduleWizard' === $input => 'list of {mod, col, enable}',
            'sectionWizard' === $input => 'list of {title, id, template, position}',
            'metaWizard' === $input => 'object per language {'.implode(', ', array_keys($eval['metaFields'] ?? [])).'}',
            OpenGraphProperties::INPUT === $input => 'list of {property, value}; property from "properties" for the og_type saved with it, value a string (date properties also a timestamp)',
            \in_array($input, ['fileTree', 'pageTree', 'picker'], true) || isset($eval['fieldType']) => $multiple ? 'list of '.('fileTree' === $input ? 'UUIDs' : 'IDs') : ('fileTree' === $input ? 'UUID string' : 'ID'),
            'listWizard' === $input => 'list of strings',
            $multiple && 'text' !== $input => 'list of option values',
            $multiple => 'list of '.($eval['size'] ?? 2).' strings',
            default => 'string',
        };
    }

    /**
     * Spalte eines rowWizard: Datum und Zeit speichert das Unter-Widget als Text (kein Zeitstempel), Checkbox als "1",
     * Pflicht markiert, feste Optionen genannt (auch gruppierte).
     *
     * @param array<string, mixed> $column
     */
    private static function rowColumn(int|string $name, array $column): string
    {
        $rgxp = $column['eval']['rgxp'] ?? null;
        $format = match (true) {
            \in_array($rgxp, ['date', 'time', 'datim'], true) => 'string "'.Config::get($rgxp.'Format').'"',
            // record:get liefert die gespeicherte Zelle unverändert ("1" bzw. null), update nimmt auch true/false.
            'bool' === ($json = self::jsonFormat($column)) => '"1" or null',
            default => $json,
        };
        $values = [];

        // Gruppierte Optionen (optgroup): die Werte liegen eine Ebene tiefer.
        foreach (\is_array($column['options'] ?? null) ? $column['options'] : [] as $key => $option) {
            array_push($values, ...(\is_array($option) ? (array_is_list($option) ? $option : array_keys($option)) : [array_is_list($column['options']) ? $option : $key]));
        }

        $options = [] !== $values ? ' one of '.implode('|', $values) : '';

        return $name.': '.$format.$options.(($column['eval']['mandatory'] ?? false) ? ' (required)' : '');
    }

    private static function label(mixed $label, string $fallback): string
    {
        return (string) ((\is_array($label) ? ($label[0] ?? null) : $label) ?: $fallback);
    }
}
