<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Config;
use Contao\Controller;
use Contao\Date;
use Contao\StringUtil;
use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * Feld og_properties von numero2/contao-opengraph3 (Widget openGraphProperties): gespeichert als serialisierte Zeilen
 * [property, value], im Backend gepostet als og_properties[i][0] und [i][1]. Agenten lesen und schreiben eine Liste von
 * {property, value}. Nur die beiden gemessenen Widget-Klassen gelten als unterstützt; jede andere sperrt das Feld (fail-closed).
 */
final class OpenGraphProperties
{
    public const INPUT = 'openGraphProperties';

    // 4.3 (Contao 4.13–5.x): validator() serialisiert die geposteten Zeilen unverändert.
    private const V4 = 'numero2\\OpenGraph3\\OpenGraphProperties';

    // 5.0 (Contao 5.7): validate() liest die Zeilenzahl aus og_properties[_rows], verwirft Zeilen außerhalb des og_type und
    // speichert den Wert des Unter-Widgets (Datum als Zeitstempel).
    private const V5 = 'numero2\\Opengraph3Bundle\\Widget\\OpenGraphPropertiesWidget';

    /**
     * @param array<string, mixed> $config
     */
    public static function applies(array $config): bool
    {
        return self::INPUT === ($config['inputType'] ?? null);
    }

    public static function supported(mixed $class): bool
    {
        return null !== self::version($class) && class_exists((string) $class);
    }

    /**
     * Gemessene Widget-Version zur registrierten Klasse (führender Backslash egal), sonst null. Gebunden ist die Klasse, nicht
     * die Paketversion (docs/grenzen.md).
     */
    public static function version(mixed $class): int|null
    {
        return match (\is_string($class) ? ltrim($class, '\\') : null) {
            self::V4 => 4,
            self::V5 => 5,
            default => null,
        };
    }

    /**
     * Gespeicherte Zeilen als Liste von {property, value}; eine unbekannte Form bleibt Text (Zurückschreiben lehnt post() ab).
     */
    public static function decode(mixed $value): mixed
    {
        if (!\is_string($value) || !str_starts_with($value, 'a:')) {
            return $value;
        }

        $rows = @unserialize($value, ['allowed_classes' => false]);

        if (!\is_array($rows) || !array_is_list($rows)) {
            return $value;
        }

        $list = [];

        foreach ($rows as $row) {
            if (!\is_array($row) || [0, 1] !== array_keys($row) || !\is_string($row[0]) || !(\is_string($row[1]) || \is_int($row[1]))) {
                return $value;
            }

            $list[] = ['property' => $row[0], 'value' => $row[1]];
        }

        return $list;
    }

    /**
     * Zulässige Properties je og:type wie das Widget (og_subpalettes: Typliste plus __all__), eingeschränkt auf die Typen der
     * Tabelle (allowedOpenGraphTypes). Schlüssel '' = ohne og:type.
     *
     * @return array<string, list<string>>
     */
    public static function catalog(string $table): array
    {
        Controller::loadDataContainer('opengraph_fields');
        $subpalettes = $GLOBALS['TL_DCA']['opengraph_fields']['og_subpalettes'] ?? [];
        $allowed = $GLOBALS['TL_DCA'][$table]['config']['allowedOpenGraphTypes'] ?? [];
        $catalog = ['' => self::properties('')];

        foreach (array_keys($subpalettes) as $type) {
            if (!\in_array($type, ['__basic__', '__all__'], true) && ([] === $allowed || \in_array($type, $allowed, true))) {
                $catalog[(string) $type] = self::properties((string) $type);
            }
        }

        return $catalog;
    }

    /**
     * @return list<string>
     */
    public static function properties(string $type): array
    {
        Controller::loadDataContainer('opengraph_fields');
        $subpalettes = $GLOBALS['TL_DCA']['opengraph_fields']['og_subpalettes'] ?? [];
        $names = StringUtil::trimsplit(',', ('' !== $type && !empty($subpalettes[$type]) ? $subpalettes[$type].',' : '').($subpalettes['__all__'] ?? ''));

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => isset($GLOBALS['TL_DCA']['opengraph_fields']['fields'][$name]))));
    }

    /**
     * Strenge Vorprüfung und Umbau in die POST-Form des Widgets. Liste (oder leer: null, []), je Zeile genau property und
     * value, Property im Katalog des og:type, mit dem gespeichert wird; Wert Text, bei Datums-Properties auch Zeitstempel.
     * Die leere Zeile {property: '', value: ''} speichert das Backend-Formular in 4.x, wenn nichts gewählt ist. Ein JSON-Objekt
     * (auch {}) kommt als stdClass an und wird abgelehnt (RecordWriter::withoutEmptyObjects()).
     *
     * Kodierung wie der Browser ($browser, RecordWriter::browserValue()), außer 5.x-Unterfeldern mit decodeEntities (z. B.
     * og_description): deren Input::post(…, true) kodiert nur „<“, der gespeicherte Text geht also unverändert zurück; über
     * browserValue() würden gespeicherte &#34; und &#39; zu Zeichen.
     *
     * @param \Closure(mixed): mixed $browser
     *
     * @return array<int|string, mixed> og_properties-POST: [[property, value], …], in 5.x mit _rows
     */
    public static function post(string $table, string $field, mixed $value, string $type, \Closure $browser): array
    {
        if (null === $value || [] === $value) {
            return [];
        }

        $v5 = 5 === self::version($GLOBALS['BE_FFL'][self::INPUT] ?? null);

        if (!\is_array($value) || !array_is_list($value)) {
            throw self::invalid($table, $field, 'expects a list of {property, value}, as record:get returns it');
        }

        $allowed = self::properties($type);
        $post = [];

        foreach ($value as $i => $row) {
            if (!\is_array($row) || ['property', 'value'] !== array_keys($row) && ['value', 'property'] !== array_keys($row)) {
                throw self::invalid($table, $field, \sprintf('row %d needs exactly the keys property and value', $i));
            }

            [$property, $content] = [$row['property'], $row['value']];
            $rgxp = \is_string($property) ? ($GLOBALS['TL_DCA']['opengraph_fields']['fields'][$property]['eval']['rgxp'] ?? null) : null;
            $date = \in_array($rgxp, ['date', 'time', 'datim'], true);

            if ('' === $property && '' === $content) {
                $post[] = ['', ''];

                continue;
            }

            if (!\is_string($property) || !\in_array($property, $allowed, true)) {
                throw self::invalid($table, $field, \sprintf('row %d: property "%s" is not available for og_type "%s" (allowed: %s)', $i, \is_scalar($property) ? (string) $property : get_debug_type($property), $type, implode(', ', $allowed)));
            }

            if (!\is_string($content) && !($date && \is_int($content))) {
                throw self::invalid($table, $field, \sprintf('row %d: value of "%s" must be a string%s', $i, $property, $date ? ' or a timestamp' : ''));
            }

            $raw = $v5 && ($GLOBALS['TL_DCA']['opengraph_fields']['fields'][$property]['eval']['decodeEntities'] ?? false);
            $post[] = [$browser($property), \is_int($content) ? Date::parse(Config::get($rgxp.'Format'), $content) : ($raw ? $content : $browser($content))];
        }

        if ($v5) {
            $post['_rows'] = array_fill(0, \count($post), '1');
        }

        return $post;
    }

    /**
     * Gespeicherte Properties, die der neue og:type nicht kennt. Das Widget zeigt sie danach nicht mehr an und das nächste
     * Speichern im Backend verwirft sie (4.x und 5.x).
     *
     * @return list<string>
     */
    public static function outside(mixed $stored, string $type): array
    {
        $rows = self::decode($stored);

        if (!\is_array($rows)) {
            return [];
        }

        $allowed = self::properties($type);

        return array_values(array_unique(array_filter(array_column($rows, 'property'), static fn (string $property): bool => '' !== $property && !\in_array($property, $allowed, true))));
    }

    private static function invalid(string $table, string $field, string $reason): AgentException
    {
        return new AgentException('invalid_input', \sprintf('Field "%s.%s" (OpenGraph properties) %s.', $table, $field, $reason), [$field => 'invalid']);
    }
}
