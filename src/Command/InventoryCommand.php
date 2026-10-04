<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Command;

use Composer\InstalledVersions;
use Contao\Controller;
use Contao\CoreBundle\Fragment\FragmentRegistry;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\Page\PageRegistry;
use Mandrael\ContaoAgentBridgeBundle\Service\RecordReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Liest aus, was die Installation an Contao-Bausteinen kennt: Inhaltselemente, Module, Formularfelder,
 * Backend-Module, Seitentypen, Fragmente, Hooks, DCA aller Tabellen samt Callbacks. Nur lesend, ohne Request
 * (statische DCA), ohne Zeitstempel, damit sich Stände von 5.3 und 5.7 vergleichen lassen.
 */
#[AsCommand('agent:inventory', 'Dumps the Contao building blocks of this installation as JSON (read only).')]
class InventoryCommand extends AbstractAgentCommand
{
    private const GLOBALS = ['TL_CTE', 'FE_MOD', 'TL_FFL', 'BE_FFL', 'BE_MOD', 'TL_PTY', 'TL_WRAPPERS', 'TL_MODELS', 'TL_PERMISSIONS', 'TL_CROP'];

    public function __construct(
        private readonly ContaoFramework $framework,
        #[Autowire(service: 'contao.resource_finder')]
        private readonly object $resourceFinder,
        #[Autowire(service: 'contao.routing.page_registry')]
        private readonly PageRegistry $pageRegistry,
        #[Autowire(service: 'contao.fragment.registry')]
        private readonly FragmentRegistry $fragmentRegistry,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly RecordReader $reader,
    ) {
        parent::__construct();
    }

    protected function handle(InputInterface $input): array
    {
        $this->framework->initialize();

        $globals = [];

        foreach (self::GLOBALS as $key) {
            $globals[$key] = $this->normalize($GLOBALS[$key] ?? null);
        }

        $dca = [];
        $callbacks = [];

        foreach ($this->tables() as $table) {
            try {
                Controller::loadDataContainer($table);
                $dca[$table] = $this->normalize($this->withoutLabels($table, $GLOBALS['TL_DCA'][$table] ?? []));
                $callbacks[$table] = $this->callbacks($GLOBALS['TL_DCA'][$table] ?? []);
            } catch (\Throwable $e) {
                $dca[$table] = ['loadError' => $e::class.': '.$e->getMessage()];
            }
        }

        $fragments = [];

        foreach ($this->fragmentRegistry->all() as $id => $config) {
            $fragments[$id] = $config->getController();
        }

        ksort($fragments);

        return [
            'meta' => [
                'contao' => InstalledVersions::getPrettyVersion('contao/core-bundle'),
                'symfony' => InstalledVersions::getPrettyVersion('symfony/http-kernel'),
                'php' => \PHP_MAJOR_VERSION.'.'.\PHP_MINOR_VERSION,
                'bundles' => array_values(array_filter(InstalledVersions::getInstalledPackagesByType('contao-bundle'))),
            ],
            'globals' => $globals,
            'pages' => ['types' => $this->pageRegistry->keys(), 'unroutable' => $this->pageRegistry->getUnroutableTypes()],
            'fragments' => $fragments,
            'hooks' => $this->normalize($GLOBALS['TL_HOOKS'] ?? []),
            'dca' => $dca,
            'callbacks' => $callbacks,
        ];
    }

    /**
     * Tabellen wie im Contao-Installer: alle DCA-Dateien erster Ebene aller Bundles.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        $tables = [];

        foreach ($this->resourceFinder->findIn('dca')->depth(0)->files()->name('*.php') as $file) {
            $tables[] = $file->getBasename('.php');
        }

        $tables = array_values(array_unique($tables));
        sort($tables);

        return $tables;
    }

    /**
     * Nur der Spaltentyp ohne Standardwert: Zeichenkette bis zur Typangabe (z. B. varchar(64) unsigned), Array nur mit
     * Typschlüsseln (default, columnDefinition und Optionen entfallen).
     */
    private static function sqlType(mixed $sql): mixed
    {
        if (\is_array($sql)) {
            return array_intersect_key($sql, array_flip(['type', 'length', 'precision', 'scale', 'unsigned', 'fixed', 'notnull']));
        }

        return \is_string($sql) && preg_match('/^\s*[a-z]+(?:\s*\([0-9, ]*\))?(?:\s+unsigned)?/i', $sql, $match) ? $match[0] : null;
    }

    /**
     * @param array<mixed> $dca
     *
     * @return array<mixed>
     */
    private function withoutLabels(string $table, array $dca): array
    {
        foreach ($dca['fields'] ?? [] as $name => $field) {
            unset($dca['fields'][$name]['label'], $dca['fields'][$name]['reference']);

            // Verborgene Felder (Token, Passwort, 2FA …): Standardwert, Optionen und SQL-Standard könnten das Geheimnis zeigen.
            if ($this->reader->isHidden($table, (string) $name)) {
                unset($dca['fields'][$name]['default'], $dca['fields'][$name]['options']);

                if (isset($field['sql'])) {
                    $dca['fields'][$name]['sql'] = self::sqlType($field['sql']);
                }
            }
        }

        foreach (['operations', 'global_operations'] as $group) {
            foreach ($dca['list'][$group] ?? [] as $name => $operation) {
                if (\is_array($operation)) {
                    unset($dca['list'][$group][$name]['label']);
                }
            }
        }

        return $dca;
    }

    /**
     * Alle *_callback-Einträge mit Fundstelle im Quelltext.
     *
     * @param array<mixed> $dca
     *
     * @return array<string, list<array{callable: mixed, src: string|null}>>
     */
    private function callbacks(array $dca, string $path = ''): array
    {
        $found = [];

        foreach ($dca as $key => $value) {
            $current = '' === $path ? (string) $key : $path.'.'.$key;

            if (str_ends_with((string) $key, '_callback') && null !== $value) {
                $list = \is_array($value) && !\is_callable($value) && !(isset($value[0], $value[1]) && \is_string($value[0]) && \is_string($value[1])) ? $value : [$value];

                foreach ($list as $callback) {
                    $found[$current][] = ['callable' => $this->normalize($callback), 'src' => $this->source($callback)];
                }
            } elseif (\is_array($value)) {
                $found += $this->callbacks($value, $current);
            }
        }

        return $found;
    }

    private function source(mixed $callback): string|null
    {
        try {
            $reflection = match (true) {
                $callback instanceof \Closure => new \ReflectionFunction($callback),
                \is_array($callback) && isset($callback[0], $callback[1]) && \is_string($callback[1]) => new \ReflectionMethod(\is_object($callback[0]) ? $callback[0] : (class_exists((string) $callback[0]) ? $callback[0] : $this->framework->getAdapter(\Contao\System::class)->importStatic($callback[0])), $callback[1]),
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }

        if (null === $reflection || false === $reflection->getFileName()) {
            return null;
        }

        return $this->relative($reflection->getFileName()).':'.$reflection->getStartLine().'-'.$reflection->getEndLine();
    }

    private function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \Closure => 'closure@'.$this->source($value),
            \is_object($value) => $value::class,
            \is_array($value) => array_map($this->normalize(...), $value),
            \is_string($value) => $this->relative($value),
            default => $value,
        };
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, $this->projectDir.'/') ? substr($path, \strlen($this->projectDir) + 1) : $path;
    }
}
