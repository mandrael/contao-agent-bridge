<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * RockSolid Custom Elements (madeyourday/contao-rocksolid-custom-elements 2.5.1): rsce_data lesbar machen und den POST
 * bauen, den das Backend-Formular senden würde. RSCE speichert nur, was einzeln als rsce_field_* gepostet wird
 * (saveCallback/saveDataCallback); deshalb postet die Bridge immer den ganzen Stand (gespeichert + Änderung).
 * Feldarten, Validierung, UUIDs und Serialisierung bleiben bei Contao und RSCE; nachgebaut ist nur dependsOn.
 */
class CustomElementData
{
    private const RSCE = 'MadeYourDay\RockSolidCustomElements\CustomElements';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Konfiguration des Typs (templates/…/<typ>_config.php), null ohne RSCE oder ohne Konfiguration.
     *
     * @return array<string, mixed>|null
     */
    public function config(string $type): array|null
    {
        if (!str_starts_with($type, 'rsce_') || !class_exists(self::RSCE)) {
            return null;
        }

        $config = \call_user_func([self::RSCE, 'getConfigByType'], $type);

        return \is_array($config) ? $config : null;
    }

    /**
     * rsce_data für record:get: Objekt mit allen Schlüsseln der Konfiguration (fehlende als null) und allen gespeicherten
     * (auch denen, die die Konfiguration nicht mehr kennt). Listen als Arrays, Dateien als {uuid, path}, serialisierte
     * Werte als Arrays, einfache Checkboxen als bool. Ohne Konfiguration oder ohne JSON: unverändert. Werte unter
     * Schlüsseln auf „token“ (auch in Listen und Altschlüsseln) als [redacted].
     */
    public function decode(string $type, mixed $raw): mixed
    {
        $config = $this->config($type);
        $data = \is_string($raw) && str_starts_with($raw, '{') ? json_decode($raw, true) : null;

        // Ohne Konfiguration (Typ gewechselt, Datei entfernt) oder ohne JSON: Token-Schlüssel trotzdem schwärzen.
        if (null === $config || !\is_array($data)) {
            return RecordReader::redactSecretJson($raw);
        }

        return $this->readable($config['fields'], $data);
    }

    /**
     * Beispielobjekt im Format von record:get: Standardwerte der Konfiguration, je Liste ein Eintrag mit allen Unterfeldern,
     * alles ohne Standardwert null. Nur für describe; null ohne Konfiguration.
     */
    public function example(string $type): object|null
    {
        $fields = $this->config($type)['fields'] ?? null;

        return null === $fields ? null : $this->readable($fields, $this->defaults($fields));
    }

    /**
     * @param array<mixed> $fields
     * @param array<mixed> $data
     */
    private function readable(array $fields, array $data): object
    {
        return $this->objects($fields, RecordReader::redactSecretKeys(self::redactConfigured($fields, $this->decodeFields($fields, $data))));
    }

    /**
     * Werte geheimer Unterfelder (isSecretSubfield(), auch in Listen) als [redacted]; null bleibt null.
     *
     * @param array<mixed> $fields
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function redactConfigured(array $fields, array $data): array
    {
        foreach ($data as $key => $value) {
            $config = $fields[$key] ?? null;

            if (null === $value || !self::isData($config)) {
                continue;
            }

            if (self::isSecretSubfield((string) $key, $config)) {
                $data[$key] = '[redacted]';
            } elseif ('list' === $config['inputType'] && \is_array($value)) {
                $data[$key] = array_map(static fn ($entry) => \is_array($entry) ? self::redactConfigured(\is_array($config['fields'] ?? null) ? $config['fields'] : [], $entry) : $entry, $value);
            }
        }

        return $data;
    }

    /**
     * Geheimes Unterfeld: Name auf „token“ oder Konfiguration password, hideInput, doNotShow (wie DCA-Felder).
     */
    public static function isSecretSubfield(string $name, mixed $config): bool
    {
        return RecordReader::isSecretName($name) || (\is_array($config) && RecordReader::flaggedHidden($config));
    }

    /**
     * Enthält die Konfiguration irgendwo (auch in Listen) ein Unterfeld, das die Bridge nicht schreiben kann
     * (MultiColumnWizard, Widget ohne Klasse)? RSCE baut rsce_data bei jedem Speichern aus allen geposteten Unterfeldern neu;
     * ein solches Feld ginge dabei verloren.
     */
    public function hasUnsupportedWidget(string $type): bool
    {
        return self::containsUnsupported($this->config($type)['fields'] ?? []);
    }

    /**
     * Unterfeld wie RecordReader::unsupportedWidget(); list und url baut RSCE selbst um (CustomElements::createDcaItem()),
     * Gruppen und Standardfelder sind keine Wertfelder.
     *
     * @param array<string, mixed> $config
     */
    public static function unsupportedSubfield(array $config): bool
    {
        return RecordReader::isMultiColumn($config) || (self::isData($config) && !\in_array($config['inputType'], ['list', 'url'], true) && RecordReader::unsupportedWidget($config));
    }

    /**
     * @param array<mixed> $fields
     */
    private static function containsUnsupported(array $fields): bool
    {
        foreach ($fields as $config) {
            if (\is_array($config) && (self::unsupportedSubfield($config) || (\is_array($config['fields'] ?? null) && self::containsUnsupported($config['fields'])))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pfade unter Schlüsseln auf „token“ oder mit geheimer Konfiguration (isSecretSubfield(), $fields) in der Eingabe des
     * Agenten (beliebig tief): solche Unterfelder schreibt kein Agent.
     *
     * @param array<mixed> $data
     * @param array<mixed> $fields Konfiguration der Ebene (Listeneinträge: die Unterfelder der Liste)
     *
     * @return list<string>
     */
    public static function secretPaths(array $data, string $path = 'rsce_data', array $fields = []): array
    {
        $paths = [];

        foreach ($data as $key => $value) {
            $here = \is_int($key) ? $path.'['.$key.']' : $path.'.'.$key;
            $config = \is_int($key) ? null : ($fields[$key] ?? null);

            if (\is_string($key) && self::isSecretSubfield($key, $config)) {
                $paths[] = $here;
            } elseif (\is_array($value)) {
                $sub = \is_int($key) ? $fields : (\is_array($config) && \is_array($config['fields'] ?? null) ? $config['fields'] : []);
                array_push($paths, ...self::secretPaths($value, $here, $sub));
            }
        }

        return $paths;
    }

    /**
     * Palette, die RSCE für den Typ baut (generatePalette ist protected), mit rsce_data als einzigem RSCE-Feld. Nur für describe.
     *
     * @param array<string, mixed> $config
     */
    public function palette(object $dc, array $config): string
    {
        $standard = \is_array($config['standardFields'] ?? null) ? $config['standardFields'] : [];

        return (string) (new \ReflectionMethod(self::RSCE, 'generatePalette'))->invoke(null, $dc, ['rsce_data'], $standard);
    }

    /**
     * @param array<mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function defaults(array $fields): array
    {
        $out = [];

        foreach ($fields as $name => $config) {
            if (!self::isData($config)) {
                continue;
            }

            if ('list' === $config['inputType']) {
                $out[$name] = [$this->defaults(\is_array($config['fields'] ?? null) ? $config['fields'] : [])];
            } elseif (isset($config['default'])) {
                $out[$name] = $config['default'];
            }
        }

        return $out;
    }

    /**
     * Zusammenführen und POST planen. Oberste Ebene Schlüssel für Schlüssel über den gespeicherten Stand, Listen ganz
     * ersetzen (jeder Eintrag vollständig), unbekannte Schlüssel und Listen über maxItems → Exit 2. Felder hinter
     * nicht erfülltem dependsOn werden nicht gepostet (wie das Backend-JavaScript).
     *
     * @param array<mixed>         $input  rsce_data des Agenten
     * @param array<string, mixed> $record Spalten des Datensatzes (Werte des Agenten über dem gespeicherten Stand), für dependsOn auf Spalten
     *
     * @return array{post: array<string, mixed>, form_fields: list<string>, merged: array<string, mixed>, stored: array<string, mixed>}
     */
    public function plan(string $type, array $input, string|null $stored, array $record): array
    {
        $fields = $this->config($type)['fields'] ?? throw new AgentException('invalid_input', \sprintf('Type "%s" has no RockSolid Custom Elements configuration.', $type));

        if ([] !== $input && array_is_list($input)) {
            throw new AgentException('invalid_input', 'Field "rsce_data" expects an object.', ['rsce_data' => 'object expected']);
        }

        $raw = null !== $stored && str_starts_with($stored, '{') ? json_decode($stored, true) : null;
        $base = $this->decodeFields($fields, \is_array($raw) ? $raw : []);
        $merged = $base;
        $strict = [];

        foreach ($input as $key => $value) {
            $key = (string) $key;

            if (self::isData($fields[$key] ?? null)) {
                $value = self::withSecretsChecked($key, $fields[$key], $value, $base[$key] ?? null);
                $merged[$key] = $value;
                // Unverändert zurückgeschickte Listen dürfen Altschlüssel enthalten; geänderte müssen vollständig sein.
                $strict[$key] = $value !== ($base[$key] ?? null);
            } elseif (!\array_key_exists($key, $base) || $value !== $base[$key]) {
                // Altschlüssel ohne Konfiguration nur unverändert (wird dann nicht gepostet, also dropped).
                throw new AgentException('unknown_field', \sprintf('rsce_data.%s is not a field of %s.', $key, $type), ['rsce_data.'.$key => 'unknown']);
            }
        }

        $nodes = [];
        $this->walk($fields, $merged, 'rsce_field_', '', null, $strict, $nodes);

        $active = [];
        $post = [];
        $entries = [];

        foreach ($nodes as $name => $node) {
            if ($node['list'] || !$this->isActive($name, $nodes, $record, $active)) {
                continue;
            }

            $value = $node['value'] ?? $node['config']['default'] ?? null;

            // Wie das Formular: leeres Feld als ''; zusammengesetzte Widgets (imageSize …) ohne Wert nicht, außer Pflicht:
            // dann leer posten, damit das Widget die Pflicht prüft.
            if (null === $value) {
                if (\in_array($node['config']['inputType'] ?? null, RecordReader::ARRAY_WIDGETS, true)) {
                    if (!($node['config']['eval']['mandatory'] ?? false)) {
                        continue;
                    }

                    $value = [];
                } else {
                    $value = '';
                }
            }

            $post[$name] = $value;

            // FORM_FIELDS[] je Listeneintrag (wie be_main.js): RSCE legt nur Einträge an, für die ein Feld gemeldet ist.
            if (preg_match_all('/__\d+__/', $name, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$marker, $offset]) {
                    $entries[substr($name, 0, $offset + \strlen($marker))][] = $name;
                }
            }
        }

        return ['post' => $post, 'form_fields' => array_values(array_map(static fn (array $names): string => implode(',', $names), $entries)), 'merged' => $merged, 'stored' => $this->flatten($fields, $base, 'rsce_field_')];
    }

    /**
     * Token-Unterfelder in Listen schickt kein Agent (Exit 3, secretPaths()). Eine Liste ohne sie, sonst gleich der
     * gespeicherten, gilt als unverändert (gespeicherter Stand mit Tokens). Eine geänderte Liste ersetzt RSCE ganz; trägt ein
     * gespeicherter Eintrag dort einen Token, ist sie gesperrt (fail-closed: ob Einträge eingefügt, gelöscht oder getauscht
     * wurden, ist nicht erkennbar, ein Token wanderte sonst zu einem anderen Eintrag). Ohne gespeicherte Tokens werden die
     * Token-Unterfelder leer gepostet.
     *
     * @param array<string, mixed> $config
     */
    private static function withSecretsChecked(string $key, array $config, mixed $value, mixed $stored): mixed
    {
        if ('list' !== $config['inputType'] || !self::hasSecretSubfield($config)) {
            return $value;
        }

        if (self::withoutSecrets($config, $value) === self::withoutSecrets($config, $stored)) {
            return $stored;
        }

        if (self::storedSecret($config, $stored)) {
            throw new AgentException('denied', \sprintf('rsce_data.%s holds stored secrets (subfields ending in "token"); agents cannot change this list without moving or losing them. Edit it in the backend; other fields stay writable.', $key), ['rsce_data.'.$key => 'secret']);
        }

        return self::withEmptySecrets($config, $value);
    }

    /**
     * @param array<string, mixed> $config Liste
     */
    private static function hasSecretSubfield(array $config): bool
    {
        foreach (\is_array($config['fields'] ?? null) ? $config['fields'] : [] as $name => $sub) {
            if (self::isData($sub) && (self::isSecretSubfield((string) $name, $sub) || ('list' === $sub['inputType'] && self::hasSecretSubfield($sub)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Listenwert ohne Token-Unterfelder (auch in Listen in Listen), zum Vergleich.
     *
     * @param array<string, mixed> $config
     */
    private static function withoutSecrets(array $config, mixed $value): mixed
    {
        if ('list' !== $config['inputType'] || !\is_array($value)) {
            return $value;
        }

        $subFields = \is_array($config['fields'] ?? null) ? $config['fields'] : [];

        return array_map(static function (mixed $entry) use ($subFields): mixed {
            if (!\is_array($entry)) {
                return $entry;
            }

            foreach ($subFields as $name => $sub) {
                if (!self::isData($sub) || !\array_key_exists($name, $entry)) {
                    continue;
                }

                if (self::isSecretSubfield((string) $name, $sub)) {
                    unset($entry[$name]);
                } else {
                    $entry[$name] = self::withoutSecrets($sub, $entry[$name]);
                }
            }

            return $entry;
        }, array_values($value));
    }

    /**
     * Trägt ein gespeicherter Eintrag (auch verschachtelt) ein nicht leeres Token-Unterfeld?
     *
     * @param array<string, mixed> $config
     */
    private static function storedSecret(array $config, mixed $stored): bool
    {
        if ('list' !== $config['inputType'] || !\is_array($stored)) {
            return false;
        }

        foreach ($stored as $entry) {
            foreach (\is_array($config['fields'] ?? null) ? $config['fields'] : [] as $name => $sub) {
                $value = \is_array($entry) ? ($entry[$name] ?? null) : null;

                if (self::isData($sub) && (self::isSecretSubfield((string) $name, $sub) ? !\in_array($value, [null, '', []], true) : self::storedSecret($sub, $value))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fehlende Token-Unterfelder als null (wird leer gepostet), damit die Einträge vollständig sind.
     *
     * @param array<string, mixed> $config
     */
    private static function withEmptySecrets(array $config, mixed $value): mixed
    {
        if ('list' !== $config['inputType'] || !\is_array($value) || !array_is_list($value)) {
            return $value;
        }

        $subFields = \is_array($config['fields'] ?? null) ? $config['fields'] : [];

        foreach ($value as $i => $entry) {
            if (!\is_array($entry)) {
                continue;
            }

            foreach ($subFields as $name => $sub) {
                if (!self::isData($sub)) {
                    continue;
                }

                if (self::isSecretSubfield((string) $name, $sub)) {
                    $entry[$name] ??= null;
                } elseif (\array_key_exists($name, $entry)) {
                    $entry[$name] = self::withEmptySecrets($sub, $entry[$name]);
                }
            }

            $value[$i] = $entry;
        }

        return $value;
    }

    /**
     * Gespeicherte Werte je POST-Name (für „unverändert an diesem Pfad“).
     *
     * @param array<mixed> $fields
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private function flatten(array $fields, array $data, string $prefix): array
    {
        $out = [];

        foreach ($fields as $name => $config) {
            if (!self::isData($config) || !\array_key_exists($name, $data)) {
                continue;
            }

            if ('list' !== $config['inputType']) {
                $out[$prefix.$name] = $data[$name];
            } elseif (\is_array($data[$name])) {
                foreach (array_values($data[$name]) as $i => $entry) {
                    $out += \is_array($entry) ? $this->flatten(\is_array($config['fields'] ?? null) ? $config['fields'] : [], $entry, $prefix.$name.'__'.$i.'__') : [];
                }
            }
        }

        return $out;
    }

    /**
     * Pfade mit Wert, die nach dem Speichern fehlen (Felder hinter inaktivem dependsOn, Altschlüssel, verlorene Einträge).
     *
     * @param array<string, mixed> $merged
     *
     * @return list<string>
     */
    public function dropped(string $type, array $merged, mixed $saved): array
    {
        $fields = $this->config($type)['fields'] ?? [];
        $raw = \is_string($saved) ? json_decode($saved, true) : null;
        $after = $this->paths($fields, $this->decodeFields($fields, \is_array($raw) ? $raw : []), '');

        return array_values(array_diff($this->paths($fields, $merged, ''), $after));
    }

    /**
     * @param array<mixed> $fields
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private function decodeFields(array $fields, array $data): array
    {
        $out = [];

        foreach ($fields as $name => $config) {
            if (!self::isData($config)) {
                continue;
            }

            if (!\array_key_exists($name, $data)) {
                $out[$name] = null;
                continue;
            }

            $value = $data[$name];

            if ('list' === $config['inputType']) {
                $out[$name] = \is_array($value) ? array_map(fn ($entry) => \is_array($entry) ? $this->decodeFields($config['fields'] ?? [], $entry) : $entry, array_values($value)) : $value;
            } else {
                $out[$name] = $this->decodeLeaf($config, $value);
            }
        }

        // Gespeicherte Schlüssel ohne Konfiguration (und rsce_empty) roh, damit nichts unsichtbar verloren geht.
        foreach ($data as $key => $value) {
            if (!\array_key_exists($key, $out) && 'rsce_empty' !== $key) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function decodeLeaf(array $config, mixed $value): mixed
    {
        $multiple = (bool) ($config['eval']['multiple'] ?? false);

        if ('fileTree' !== $config['inputType']) {
            return RecordReader::decodeValue($config, $value);
        }

        if ('' === $value || null === $value) {
            return $multiple ? [] : '';
        }

        $value = RecordReader::decodeValue($config, $value);

        return \is_array($value) ? array_map($this->file(...), array_values($value)) : $this->file($value);
    }

    /**
     * Datei wie in M8: UUID und Pfad (null, wenn die UUID in tl_files fehlt).
     *
     * @return array{uuid: mixed, path: string|null}
     */
    private function file(mixed $uuid): array
    {
        $path = \is_string($uuid) && 36 === \strlen($uuid) ? $this->connection->fetchOne('SELECT path FROM tl_files WHERE uuid = UNHEX(?)', [str_replace('-', '', strtolower($uuid))]) : false;

        return ['uuid' => $uuid, 'path' => false === $path ? null : (string) $path];
    }

    /**
     * Listeneinträge als JSON-Objekte (auch leere).
     *
     * @param array<mixed>         $fields
     * @param array<string, mixed> $data
     */
    private function objects(array $fields, array $data): object
    {
        foreach ($data as $key => $value) {
            $config = $fields[$key] ?? null;

            if (\is_array($value) && \is_array($config) && 'list' === ($config['inputType'] ?? null)) {
                $data[$key] = array_map(fn ($entry) => \is_array($entry) ? $this->objects($config['fields'] ?? [], $entry) : $entry, $value);
            }
        }

        return (object) $data;
    }

    /**
     * Ebene für Ebene: Knoten in Formularreihenfolge (Name → Konfiguration, Wert), Prüfung von Listen und Einträgen.
     *
     * @param array<mixed>                     $fields
     * @param array<mixed>                     $data
     * @param array<string, bool>              $strict Nur oberste Ebene: Schlüssel vom Agenten geändert
     * @param array<string, array<string, mixed>> $nodes
     */
    private function walk(array $fields, array $data, string $prefix, string $path, bool|null $entryStrict, array $strict, array &$nodes): void
    {
        if (true === $entryStrict) {
            foreach (array_keys($data) as $key) {
                if (!self::isData($fields[$key] ?? null)) {
                    throw new AgentException('unknown_field', \sprintf('rsce_data.%s.%s is not a field of this list.', $path, $key), ['rsce_data.'.$path.'.'.$key => 'unknown']);
                }
            }

            foreach ($fields as $name => $config) {
                if (self::isData($config) && !\array_key_exists($name, $data)) {
                    throw new AgentException('invalid_input', \sprintf('rsce_data.%s.%s is missing: every list entry needs all fields (null for none), otherwise its stored value would be lost.', $path, $name), ['rsce_data.'.$path.'.'.$name => 'missing']);
                }
            }
        }

        foreach ($fields as $name => $config) {
            // dependsOn an Gruppen: das Backend verbirgt alle Felder bis zur nächsten Gruppe (Fieldset, GroupStart.php:64);
            // lieber ablehnen als die Fieldset-Grenzen nachbauen. In Testtypen und TAO nicht vorhanden.
            if (\is_array($config) && 'group' === ($config['inputType'] ?? null) && isset($config['dependsOn'])) {
                throw new AgentException('invalid_input', \sprintf('Group "%s" uses dependsOn; agents cannot write such RockSolid Custom Elements types (which fields the backend hides is not reproduced), use the backend.', $name));
            }

            if (!self::isData($config)) {
                continue;
            }

            $value = $data[$name] ?? null;
            $here = '' === $path ? (string) $name : $path.'.'.$name;

            if ('list' !== $config['inputType']) {
                $nodes[$prefix.$name] = ['list' => false, 'config' => $config, 'value' => $value, 'prefix' => $prefix];
                continue;
            }

            $value ??= [];

            if (!\is_array($value) || !array_is_list($value)) {
                throw new AgentException('invalid_input', \sprintf('rsce_data.%s expects a list.', $here), ['rsce_data.'.$here => 'list expected']);
            }

            $max = isset($config['maxItems']) ? (int) $config['maxItems'] : null;

            // RSCE legt über maxItems keine Felder an und verwirft still (CustomElements.php:819, auch bei 0); auch Bestandslisten.
            if (null !== $max && \count($value) > $max) {
                throw new AgentException('invalid_input', \sprintf('rsce_data.%s has %d entries, at most %d are allowed (RockSolid Custom Elements would drop the rest).', $here, \count($value), $max), ['rsce_data.'.$here => 'maxItems '.$max]);
            }

            $nodes[$prefix.$name] = ['list' => true, 'config' => $config, 'prefix' => $prefix];
            $subFields = \is_array($config['fields'] ?? null) ? $config['fields'] : [];
            // Wie createDcaItem() (:788-801): Einträge ohne eigene Wertfelder tragen das versteckte Feld rsce_empty.
            $hasFields = [] !== array_filter($subFields, static fn ($sub): bool => isset($sub['inputType']) && 'list' !== $sub['inputType']);

            foreach ($value as $i => $entry) {
                if (!\is_array($entry) || ([] !== $entry && array_is_list($entry))) {
                    throw new AgentException('invalid_input', \sprintf('rsce_data.%s[%d] expects an object.', $here, $i), ['rsce_data.'.$here.'['.$i.']' => 'object expected']);
                }

                $entryPrefix = $prefix.$name.'__'.$i.'__';

                if (!$hasFields) {
                    $nodes[$entryPrefix.'rsce_empty'] = ['list' => false, 'config' => ['inputType' => 'text'], 'value' => '', 'prefix' => $entryPrefix];
                }

                $this->walk($subFields, $entry, $entryPrefix, $here.'['.$i.']', $entryStrict ?? ($strict[$name] ?? false), $strict, $nodes);
            }
        }
    }

    /**
     * Sichtbar im Backend-Formular? Wie updateDependingFields() in be_main.js (RSCE 2.5.1, :797-911): ein Feld mit
     * nicht erfüllter Bedingung, eines unter einer verborgenen Liste und eines, dessen Bedingungsfeld selbst verborgen
     * ist (`!input.disabled`), wird nicht gepostet. Bedingungsfeld nicht im Formular → sichtbar (das Skript bricht ab).
     * ponytail: dependsOn an Gruppen wird nicht ausgewertet (die Felder darin werden gepostet, wie ohne JavaScript).
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, mixed>               $record
     * @param array<string, bool>                $active
     */
    private function isActive(string $name, array $nodes, array $record, array &$active): bool
    {
        if (isset($active[$name])) {
            return $active[$name];
        }

        $active[$name] = false; // Zyklen gelten als verborgen.
        $node = $nodes[$name];
        $parent = preg_replace('/__\d+__$/', '', $node['prefix']);

        if ('rsce_field_' !== $node['prefix'] && isset($nodes[$parent]) && !$this->isActive($parent, $nodes, $record, $active)) {
            return false;
        }

        $dependsOn = $node['config']['dependsOn'] ?? null;
        $dependsOn = \is_string($dependsOn) ? ['field' => $dependsOn] : $dependsOn;

        if (!\is_array($dependsOn) || '' === ($field = self::dependingFieldName($dependsOn, $node['prefix']))) {
            return $active[$name] = true;
        }

        if (str_starts_with($field, 'rsce_field_')) {
            if (!isset($nodes[$field]) || $nodes[$field]['list']) {
                return $active[$name] = true;
            }

            if (!$this->isActive($field, $nodes, $record, $active)) {
                return false;
            }

            $actual = self::formValue($nodes[$field]['value'] ?? $nodes[$field]['config']['default'] ?? null);

            // Mehrfach-Select: be_main.js nimmt den letzten Wert aus FormData (getAll(name).pop()); der Browser postet
            // die Auswahl in der Reihenfolge der Optionen, nicht in der Reihenfolge der Daten.
            if (\is_array($actual) && 'select' === ($nodes[$field]['config']['inputType'] ?? null)) {
                $actual = [] === $actual ? '' : self::lastInOptionOrder($actual, $nodes[$field]['config']['options'] ?? null, $field);
            }
        } elseif (\array_key_exists($field, $record)) {
            // Spalte des Datensatzes: wie prepareSaveData() deserialisiert.
            $actual = self::formValue(\is_string($record[$field]) ? (@unserialize($record[$field], ['allowed_classes' => false]) ?: $record[$field]) : $record[$field]);
        } else {
            return $active[$name] = true;
        }

        return $active[$name] = self::dependingValueMatches($dependsOn['value'] ?? true, $actual);
    }

    /**
     * Letzter gewählter Wert in der Reihenfolge der Optionen (Optgroups flach). Ohne feste Optionsliste (Callback)
     * ist die Reihenfolge unbekannt: dann lieber ablehnen als ein abhängiges Feld falsch verwerfen.
     *
     * @param list<mixed> $selected
     */
    private static function lastInOptionOrder(array $selected, mixed $options, string $field): string
    {
        if (!\is_array($options)) {
            throw new AgentException('invalid_input', \sprintf('"%s" is a multiple select without a fixed option list; a field depending on it cannot be evaluated like the backend.', $field));
        }

        $order = [];

        foreach ($options as $key => $label) {
            foreach (\is_array($label) ? array_keys($label) : [array_is_list($options) ? $label : $key] as $value) {
                $order[] = (string) $value;
            }
        }

        $chosen = array_map('strval', $selected);
        $last = '';

        foreach ($order as $value) {
            if (\in_array($value, $chosen, true)) {
                $last = $value;
            }
        }

        return $last;
    }

    /**
     * Wert, wie ihn das Formular hätte (Checkbox '1'/'', Datei als UUID).
     */
    private static function formValue(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) && \array_key_exists('uuid', $value) => (string) $value['uuid'],
            \is_array($value) => array_map(self::formValue(...), array_values($value)),
            \is_bool($value) => $value ? '1' : '',
            null === $value => '',
            default => (string) $value,
        };
    }

    /**
     * ponytail: wörtlich aus RSCE 2.5.1 CustomElements::getDependingFieldName() (:937-967, protected); bei einem
     * RSCE-Update vergleichen.
     *
     * @param array<string, mixed> $config
     */
    public static function dependingFieldName(array $config, string $prefix): string
    {
        if (empty($config['field'])) {
            return '';
        }

        $field = (string) $config['field'];
        $prefixParts = explode('__', substr($prefix, 11));

        if ('/' === $field[0]) {
            return substr($field, 1);
        }

        while (str_starts_with($field, '../')) {
            $field = substr($field, 3);

            if (!\count($prefixParts)) {
                throw new AgentException('invalid_input', \sprintf('Invalid dependsOn path "%s" for prefix "%s".', $config['field'], $prefix));
            }

            array_splice($prefixParts, -2);
        }

        if (!\count($prefixParts)) {
            return $field;
        }

        $prefixParts[\count($prefixParts) - 1] = '';

        return 'rsce_field_'.implode('__', $prefixParts).$field;
    }

    /**
     * ponytail: wörtlich aus RSCE 2.5.1 CustomElements::dependingValueMatches() (:976-1007), gleichbedeutend mit
     * valueMatches() in be_main.js für Formularwerte (Zeichenketten, '0' gilt als gesetzt).
     */
    public static function dependingValueMatches(mixed $dependingValue, mixed $actualValue): bool
    {
        if (\is_array($dependingValue)) {
            foreach ($dependingValue as $value) {
                if (self::dependingValueMatches($value, $actualValue)) {
                    return true;
                }
            }

            return false;
        }

        if (\is_array($actualValue)) {
            foreach ($actualValue as $value) {
                if (self::dependingValueMatches($dependingValue, $value)) {
                    return true;
                }
            }

            return false;
        }

        if (true === $dependingValue) {
            return $actualValue || '0' === $actualValue;
        }

        if (false === $dependingValue) {
            return !$actualValue && '0' !== $actualValue;
        }

        return $dependingValue === $actualValue;
    }

    /**
     * Pfade mit Wert (für dropped): Listen je Eintrag, sonst Blätter; null, '' und [] zählen nicht.
     *
     * @param array<mixed> $fields
     * @param array<mixed> $data
     *
     * @return list<string>
     */
    private function paths(array $fields, array $data, string $path): array
    {
        $paths = [];

        foreach ($data as $key => $value) {
            $here = '' === $path ? (string) $key : $path.'.'.$key;
            $config = $fields[$key] ?? null;

            if (\is_array($config) && 'list' === ($config['inputType'] ?? null) && \is_array($value)) {
                // Der Eintrag selbst zählt: RSCE verwirft Einträge ohne gepostetes Feld (und alle danach) auch ohne Wert.
                foreach (array_values($value) as $i => $entry) {
                    $paths = [...$paths, $here.'['.$i.']', ...(\is_array($entry) ? $this->paths($config['fields'] ?? [], $entry, $here.'['.$i.']') : [])];
                }
            } elseif (!\in_array($value, [null, '', []], true) && false !== $value) {
                $paths[] = $here;
            }
        }

        return $paths;
    }

    /**
     * Wertfeld (nicht Gruppe, nicht standardField; die stehen nicht in rsce_data).
     */
    public static function isData(mixed $config): bool
    {
        return \is_array($config) && isset($config['inputType']) && !\in_array($config['inputType'], ['group', 'standardField'], true);
    }
}
