<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use InspiredMinds\ContaoEventRegistration\EventRegistration;
use Mandrael\ContaoAgentBridgeBundle\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Terminal42\NotificationCenterBundle\NotificationCenter;

/**
 * Positivliste der MCP-Werkzeuge (fail-closed): je Werkzeug ein Befehl, feste Argumente und Optionen mit Typ und Muster,
 * Pflichtfelder, additionalProperties: false. Nicht dabei: agent:mcp:*, file:upload, template:put, template:create (rohe
 * Bytes über stdin) und alles, was nicht hier steht. argv baut nur der Server (build()): Optionsnamen aus dieser Liste,
 * Werte als --name=wert, Positionsargumente getrennt, --operator, --env und --no-interaction setzt ConsoleRunner; ein
 * Wert mit führendem "-" wird abgelehnt. Nutzdaten gehen nur als JSON über stdin.
 *
 * Eigenschaften im Schema in snake_case (dry_run), Optionen im Befehl mit Bindestrich (--dry-run).
 */
final class ToolCatalog
{
    private const TABLE = ['type' => 'string', 'pattern' => '^tl_[a-z0-9_]{1,60}$', 'description' => 'Table, e.g. tl_content'];

    private const ID = ['type' => 'integer', 'minimum' => 1, 'maximum' => 4294967295, 'description' => 'Record ID'];

    // Pfad oder UUID: kein führendes "-" oder Leerzeichen, keine Steuerzeichen
    private const PATH = ['type' => 'string', 'pattern' => '^[^\x00-\x20-][^\x00-\x1f]{0,1023}$'];

    private const FINGERPRINT = ['type' => 'string', 'pattern' => '^[0-9a-f]{40}$', 'description' => 'Fingerprint from a previous result; only write if the record still matches'];

    private const TEXT = ['type' => 'string', 'pattern' => '^[^\x00-\x20-][^\x00-\x1f]{0,254}$'];

    private const DAY = ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'YYYY-MM-DD'];

    private const DRY_RUN = ['type' => 'boolean', 'description' => 'Validate through the save path without saving anything'];

    private const PUBLISH = ['type' => 'boolean', 'description' => 'Allow writes that publish a person or grant access (member directory); only if a human explicitly asked for it'];

    private const FORCE = ['type' => 'boolean', 'description' => 'Override the safety refusal described in the tool description; only if a human explicitly asked for it'];

    // Das SDK decodiert assoziativ, ein {} kommt als [] an; deshalb auch das leere Array zulassen (build() prüft mit dem
    // Original-JSON und lehnt ein leeres values ab, wie die CLI).
    private const VALUES = ['anyOf' => [['type' => 'object'], ['type' => 'array', 'maxItems' => 0]], 'description' => 'Field values as JSON object (see describe and record_get --palette for the format)'];

    private const POSITION = [
        'into' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4294967295, 'description' => 'Parent record ID; the record is appended as last child'],
        'after' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4294967295, 'description' => 'Sibling record ID; the record is placed after it'],
        'before' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4294967295, 'description' => 'Sibling record ID; the record is placed before it'],
        'ptable' => ['type' => 'string', 'pattern' => '^tl_[a-z0-9_]{1,60}$', 'description' => 'Parent table for into (tl_content: default tl_article)'],
    ];

    /**
     * @param array<string, array<string, mixed>> $args       Positionsargumente in Reihenfolge; Pflicht, wenn nicht 'optional'
     * @param array<string, array<string, mixed>> $options    Name (snake_case) => Schema
     * @param list<string>                        $fixed      feste Optionen (z. B. --format=json)
     * @param class-string|null                   $requires   Klasse der Erweiterung, ohne die der Befehl fehlt
     */
    private static function def(string $class, array $args = [], array $options = [], bool $write = false, bool $operator = true, bool $stdin = false, array $fixed = [], ?string $requires = null): array
    {
        return compact('class', 'args', 'options', 'write', 'operator', 'stdin', 'fixed', 'requires');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        $table = self::TABLE;
        $id = self::ID;
        $path = self::PATH + ['description' => 'Path below files/ or UUID'];
        $limit = static fn (int $max, int $default): array => ['type' => 'integer', 'minimum' => 1, 'maximum' => $max, 'description' => \sprintf('Maximum number of entries (1-%d, default %d)', $max, $default)];
        $write = ['dry_run' => self::DRY_RUN, 'if_match' => self::FINGERPRINT];
        $risky = ['publish' => self::PUBLISH, 'force' => self::FORCE];

        return [
            'skill' => self::def(Command\SkillCommand::class, options: ['lang' => ['type' => 'string', 'enum' => ['de', 'en']]], operator: false, fixed: ['--format=json']),
            'describe' => self::def(Command\DescribeCommand::class, ['table' => $table + ['optional' => true]], [
                'types' => ['type' => 'boolean', 'description' => 'List the content element, module and form field types the user may use'],
                'type' => ['type' => 'string', 'pattern' => '^\w{1,64}$', 'description' => 'Palette to describe (tl_content: the element type)'],
                'ptable' => self::POSITION['ptable'],
            ]),
            'inventory' => self::def(Command\InventoryCommand::class, operator: false),
            'record_get' => self::def(Command\RecordGetCommand::class, ['table' => $table, 'id' => $id], ['palette' => ['type' => 'boolean', 'description' => 'Only the fields of the active palette the user may edit (payload for record_create/record_update)']]),
            'record_list' => self::def(Command\RecordListCommand::class, ['table' => $table], [
                'where' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z_][A-Za-z0-9_]{0,63}=[^\x00-\x1f]{0,1000}$'], 'maxItems' => 20, 'description' => 'Filters column=value, all must match'],
                'fields' => ['type' => 'string', 'pattern' => '^[A-Za-z_][A-Za-z0-9_]{0,63}(,[A-Za-z_][A-Za-z0-9_]{0,63}){0,49}$', 'description' => 'Comma-separated columns'],
                'limit' => $limit(1000, 100),
            ], operator: false),
            'record_create' => self::def(Command\RecordCreateCommand::class, ['table' => $table], self::POSITION + ['dry_run' => self::DRY_RUN] + $risky, write: true, stdin: true),
            'record_update' => self::def(Command\RecordUpdateCommand::class, ['table' => $table, 'id' => $id], $write + $risky, write: true, stdin: true),
            'record_visibility' => self::def(Command\RecordVisibilityCommand::class, ['table' => $table, 'id' => $id], [
                'show' => ['type' => 'boolean', 'description' => 'Make the record visible'],
                'hide' => ['type' => 'boolean', 'description' => 'Hide the record'],
            ] + $write + $risky, write: true),
            'record_move' => self::def(Command\RecordMoveCommand::class, ['table' => $table, 'id' => $id], self::POSITION + ['if_match' => self::FINGERPRINT, 'publish' => self::PUBLISH], write: true),
            'record_delete' => self::def(Command\RecordDeleteCommand::class, ['table' => $table, 'id' => $id], $write + ['force' => self::FORCE], write: true),
            'undo' => self::def(Command\UndoCommand::class, ['undo_id' => ['description' => 'Undo ID from record_delete'] + $id], $risky, write: true),
            'version_list' => self::def(Command\VersionListCommand::class, ['table' => $table, 'id' => $id], operator: false),
            'version_restore' => self::def(Command\VersionRestoreCommand::class, ['table' => $table, 'id' => $id, 'version' => ['description' => 'Version number from version_list'] + $id], ['dry_run' => self::DRY_RUN] + $risky, write: true),
            'file_list' => self::def(Command\FileListCommand::class, ['folder' => self::PATH + ['optional' => true, 'description' => 'Folder, e.g. files/images']], [
                'deep' => ['type' => 'boolean', 'description' => 'Include all subfolders'],
                'name' => self::TEXT + ['description' => 'Only names containing this text'],
                'ext' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,16}$', 'description' => 'Only this extension, e.g. jpg'],
                'type' => ['type' => 'string', 'enum' => ['file', 'folder']],
                'limit' => $limit(1000, 100),
            ]),
            'file_get' => self::def(Command\FileGetCommand::class, ['file' => $path]),
            'file_meta' => self::def(Command\FileMetaCommand::class, ['file' => $path], $write, write: true, stdin: true),
            'file_usages' => self::def(Command\FileUsagesCommand::class, ['file' => $path]),
            'file_mkdir' => self::def(Command\FileMkdirCommand::class, ['path' => self::PATH + ['description' => 'New folder below files/, e.g. files/media/2026']], [
                'public' => ['type' => 'boolean', 'description' => 'Make the new (deepest) folder public'],
                'dry_run' => self::DRY_RUN,
            ], write: true),
            'file_move' => self::def(Command\FileMoveCommand::class, ['from' => $path, 'to' => self::PATH + ['description' => 'New path below files/ (folder and name)']], ['dry_run' => self::DRY_RUN], write: true),
            'file_delete' => self::def(Command\FileDeleteCommand::class, ['file' => $path], [
                'recursive' => ['type' => 'boolean', 'description' => 'Delete a folder with its content'],
                'dry_run' => self::DRY_RUN,
                'force' => self::FORCE,
            ], write: true),
            'nc_show' => self::def(Command\NcShowCommand::class, ['id' => ['description' => 'Notification ID (tl_nc_notification)'] + $id], ['with_text' => ['type' => 'boolean', 'description' => 'Include all language fields']], requires: NotificationCenter::class),
            'nc_check' => self::def(Command\NcCheckCommand::class, ['id' => ['description' => 'Notification ID; without it all notifications', 'optional' => true] + $id], requires: NotificationCenter::class),
            'booking_list' => self::def(Command\BookingListCommand::class, ['event' => ['description' => 'Event ID (tl_calendar_events)'] + $id], [
                'with_data' => ['type' => 'boolean', 'description' => 'Include the submitted form data (personal data)'],
                'limit' => $limit(1000, 100),
            ], operator: false, requires: EventRegistration::class),
            'event_search' => self::def(Command\EventSearchCommand::class, options: [
                'calendar' => ['type' => 'string', 'pattern' => '^[0-9]{1,10}(,[0-9]{1,10}){0,49}$', 'description' => 'Calendar IDs, comma-separated (default: all)'],
                'place' => self::TEXT + ['description' => 'Text in location or address'],
                'from' => self::DAY,
                'to' => self::DAY,
                'published' => ['type' => 'boolean', 'description' => 'Only events the website shows'],
                'with_content' => ['type' => 'boolean', 'description' => 'Include the content elements of each event'],
                'limit' => $limit(500, 100),
            ], operator: false),
            'page_anchors' => self::def(Command\PageAnchorsCommand::class, ['page' => ['type' => 'string', 'pattern' => '^[\w.\/][\w.\/-]{0,254}$', 'description' => 'Page ID or alias']], operator: false),
            'log_list' => self::def(Command\LogListCommand::class, options: [
                'action' => ['type' => 'string', 'pattern' => '^[A-Z_]{1,32}$', 'description' => 'Log action, e.g. GENERAL, ERROR, ACCESS, CRON'],
                'source' => ['type' => 'string', 'enum' => ['BE', 'FE']],
                'since' => self::DAY,
                'search' => self::TEXT + ['description' => 'Text contained in the log message'],
                'limit' => $limit(1000, 50),
            ], operator: false),
            'template_list' => self::def(Command\TemplateListCommand::class),
            'template_get' => self::def(Command\TemplateGetCommand::class, ['path' => ['type' => 'string', 'pattern' => '^templates/[A-Za-z0-9_][A-Za-z0-9_./-]{0,200}$', 'description' => 'Path below templates/, e.g. templates/ce_text.html5']], ['with_core' => ['type' => 'boolean', 'description' => 'Include the content of the core template']]),
            'template_restore' => self::def(Command\TemplateRestoreCommand::class, ['backup' => ['type' => 'string', 'pattern' => '^[0-9]{8}T[0-9]{6}-[0-9a-f]{8}$', 'description' => 'Backup ID from a template write']], write: true),
        ];
    }

    /** @var array<string, array<string, mixed>>|null */
    private ?array $tools = null;

    /**
     * @return array<string, array<string, mixed>> nur Werkzeuge, deren Befehl in dieser Installation existiert
     */
    public function tools(): array
    {
        return $this->tools ??= array_filter(self::definitions(), static fn (array $tool): bool => null === $tool['requires'] || class_exists($tool['requires']));
    }

    /**
     * @return array<string, mixed>
     */
    public function tool(string $name): array
    {
        return $this->tools()[$name] ?? throw new \InvalidArgumentException(\sprintf('Unknown tool "%s".', $name));
    }

    public function description(string $name): string
    {
        $attributes = (new \ReflectionClass($this->tool($name)['class']))->getAttributes(AsCommand::class);

        return [] === $attributes ? $name : (string) $attributes[0]->newInstance()->description;
    }

    /**
     * JSON-Schema der Eingabe; force und publish nur, wenn die Konfiguration sie erlaubt.
     *
     * @return array<string, mixed>
     */
    public function schema(string $name, bool $allowForce, bool $allowPublish): array
    {
        $tool = $this->tool($name);
        $properties = [];
        $required = [];

        foreach ($tool['args'] as $arg => $spec) {
            $properties[$arg] = self::strip($spec);

            if (!($spec['optional'] ?? false)) {
                $required[] = $arg;
            }
        }

        foreach ($tool['options'] as $option => $spec) {
            if (('force' === $option && !$allowForce) || ('publish' === $option && !$allowPublish)) {
                continue;
            }

            $properties[$option] = $spec;
        }

        if ($tool['stdin']) {
            $properties['values'] = self::VALUES;
            $required[] = 'values';
        }

        return ['type' => 'object', 'properties' => [] === $properties ? new \stdClass() : $properties] + ([] === $required ? [] : ['required' => $required]) + ['additionalProperties' => false];
    }

    /**
     * Prüft die Eingabe des Clients und baut die Befehlsteile; alles Fremde wird vor dem Prozessstart abgelehnt.
     *
     * @param array<string, mixed> $arguments
     * @param \stdClass|null       $raw       params.arguments im Objekt-Modus decodiert, damit {} in values ein Objekt bleibt (wie auf stdin der CLI)
     *
     * @return array{command: string, options: list<string>, positionals: list<string>, stdin: string|null, operator: bool}
     *
     * @throws \InvalidArgumentException
     */
    public function build(string $name, array $arguments, bool $allowForce, bool $allowPublish, ?\stdClass $raw = null): array
    {
        $tool = $this->tool($name);
        $schema = $this->schema($name, $allowForce, $allowPublish);
        $known = array_keys((array) $schema['properties']);

        foreach (array_keys($arguments) as $key) {
            if (!\in_array($key, $known, true)) {
                throw new \InvalidArgumentException(\sprintf('Unknown or not allowed property "%s".', $key));
            }
        }

        foreach ($schema['required'] ?? [] as $key) {
            if (!\array_key_exists($key, $arguments)) {
                throw new \InvalidArgumentException(\sprintf('Property "%s" is required.', $key));
            }
        }

        // Das SDK decodiert assoziativ: {} und [] sind dort gleich. Mit dem Original-JSON lassen sich Typfehler erkennen.
        if (null !== $raw) {
            foreach ($tool['options'] + ($tool['stdin'] ? ['values' => ['type' => 'object']] : []) as $property => $spec) {
                $value = $raw->{$property} ?? null;

                if (('array' === ($spec['type'] ?? null) && $value instanceof \stdClass) || ('object' === ($spec['type'] ?? null) && null !== $value && !$value instanceof \stdClass)) {
                    throw new \InvalidArgumentException(\sprintf('Property "%s" has the wrong type.', $property));
                }
            }
        }

        $options = $tool['fixed'];
        $positionals = [];

        foreach ($tool['args'] as $arg => $spec) {
            if (\array_key_exists($arg, $arguments)) {
                $positionals[] = self::scalar($arg, $arguments[$arg], $spec);
            } elseif ($spec['optional'] ?? false) {
                // spätere Positionsargumente gäbe es nur nach einem fehlenden; Befehle haben höchstens ein optionales am Ende
                continue;
            }
        }

        foreach ($tool['options'] as $option => $spec) {
            if (!\array_key_exists($option, $arguments) || !\in_array($option, $known, true)) {
                continue;
            }

            $flag = '--'.str_replace('_', '-', $option);
            $value = $arguments[$option];

            if ('boolean' === $spec['type']) {
                if (!\is_bool($value)) {
                    throw new \InvalidArgumentException(\sprintf('Property "%s" must be true or false.', $option));
                }

                if ($value) {
                    $options[] = $flag;
                }

                continue;
            }

            if ('array' === $spec['type']) {
                if (!\is_array($value) || !array_is_list($value) || \count($value) > ($spec['maxItems'] ?? 20)) {
                    throw new \InvalidArgumentException(\sprintf('Property "%s" must be a list of at most %d texts.', $option, $spec['maxItems'] ?? 20));
                }

                foreach ($value as $item) {
                    $options[] = $flag.'='.self::scalar($option, $item, $spec['items']);
                }

                continue;
            }

            $options[] = $flag.'='.self::scalar($option, $value, $spec);
        }

        $stdin = null;

        if ($tool['stdin']) {
            $values = $raw->values ?? $arguments['values'];

            // Die CLI lehnt ein leeres Objekt ab (Exit 2); hier schon vor dem Prozessstart.
            $filled = $values instanceof \stdClass ? [] !== get_object_vars($values) : (\is_array($values) && [] !== $values && !array_is_list($values));

            if (!$filled) {
                throw new \InvalidArgumentException('Property "values" must be a non-empty JSON object.');
            }

            $stdin = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return ['command' => 'agent:'.str_replace('_', ':', $name), 'options' => $options, 'positionals' => $positionals, 'stdin' => $stdin, 'operator' => $tool['operator']];
    }

    /**
     * Wert als Text für argv, geprüft gegen Typ, Grenzen, Aufzählung und Muster des Schemas.
     *
     * @param array<string, mixed> $spec
     */
    private static function scalar(string $name, mixed $value, array $spec): string
    {
        // Ganze Zahlen als Gleitkommazahl (1.0, 1e2) gelten wie ganze Zahlen, in beiden Protokollepochen gleich
        if ('integer' === $spec['type'] && \is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 9.0e15) {
            $value = (int) $value;
        }

        $text = match ($spec['type']) {
            'integer' => \is_int($value) && $value >= ($spec['minimum'] ?? \PHP_INT_MIN) && $value <= ($spec['maximum'] ?? \PHP_INT_MAX) ? (string) $value : null,
            'string' => \is_string($value) ? $value : null,
            default => null,
        };

        if (null === $text
            || (isset($spec['enum']) && !\in_array($text, $spec['enum'], true))
            || (isset($spec['pattern']) && 1 !== preg_match('~'.$spec['pattern'].'~uD', $text))
            || '' === $text
            || str_starts_with($text, '-')
        ) {
            throw new \InvalidArgumentException(\sprintf('Property "%s" is invalid.', $name));
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function strip(array $spec): array
    {
        unset($spec['optional']);

        return $spec;
    }
}
