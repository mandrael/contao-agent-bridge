<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Composer\InstalledVersions;
use Contao\CoreBundle\Twig\Loader\ContaoFilesystemLoader;
use Doctrine\DBAL\Connection;
use FOS\HttpCache\CacheInvalidator;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Backend\AgentUpload;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Source;

/**
 * Ändert vorhandene Templates unter templates/ (T2): nur Admin-Operatoren, nur bei offenem Schalter, nur .html5 und
 * .html.twig (exakt, Kleinbuchstaben), nicht templates/bundles/, be_*, backend/. Ablauf unter flock: Prüfsumme vorher
 * (--expect-sha256), Teildatei im Zielordner mit Modus, Gruppe und Eigentümer der alten Datei, Lint (php -l bzw.
 * Twig-Parser in Contaos Umgebung), Schalter erneut, Sicherung mit Manifest unter var/agent-bridge/template-backups/,
 * atomarer Austausch per rename(), dann Twig-Cache, OPcache (nur CLI) und gemeinsamer HTTP-Cache. Lint prüft nur die
 * Syntax, keine Gefährlichkeit: Templates sind Code.
 *
 * T2b: create legt eine neue Datei exklusiv an (link()), restore einer Neuanlage entfernt sie. Erscheint oder verschwindet
 * eine Datei, baut die Bridge Contaos Template-Hierarchie neu auf (warmUp(true), wie das Template Studio in 5.7). Neue
 * oder entfernte Twig-Dateien vor Contao 5.7 nur ohne aktives APCu: dort liegt die Hierarchie in cache.system, das der
 * Webserver sonst in APCu hält, unerreichbar für die CLI (grenzen.md).
 */
class TemplateWriter
{
    private const BACKUP_ID = '/^[0-9]{8}T[0-9]{6}-[0-9a-f]{8}$/';

    private const DIR = 'var/agent-bridge';

    private const BACKUPS = self::DIR.'/template-backups';

    public const MAX_BYTES = 2097152;

    // ponytail: feste Wartezeit = opcache.revalidate_freq von PHP-FPM (Standard 2 s) + 1 s, bevor der HTTP-Cache geleert
    // wird; sonst könnte FPM in dieser Zeit die alte .html5 bzw. das alte kompilierte Twig-Template noch aus dem OPcache
    // rendern und die Seite neu zwischenspeichern.
    // Bei anderem FPM-Wert anpassen; bei validate_timestamps=0 wirkt keine Dateiänderung ohne FPM-Reload.
    private const OPCACHE_WAIT = 3;

    public function __construct(
        private readonly TemplateReader $reader,
        private readonly TemplateSwitch $switch,
        private readonly FilePath $paths,
        private readonly ContaoFilesystemLoader $loader,
        private readonly Environment $twig,
        private readonly LoggerInterface $logger,
        private readonly CacheInvalidator|null $httpCache,
        private readonly Connection $connection,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function put(string $input, string $content, string|null $expect, bool $dryRun, string $operator): array
    {
        $this->assertAllowed($operator);
        $path = $this->check($input);

        if ('' === $content || \strlen($content) > self::MAX_BYTES) {
            throw new AgentException('invalid_input', \sprintf('The template content on stdin must be 1 to %d bytes.', self::MAX_BYTES));
        }

        if (null !== $expect && !preg_match('/^[0-9a-f]{64}$/', $expect)) {
            throw new AgentException('invalid_input', 'Option --expect-sha256 must be a lower case SHA-256 (from template:get).');
        }

        if (!$dryRun && null === $expect) {
            throw new AgentException('invalid_input', 'Option --expect-sha256 is required (SHA-256 from template:get), so that no change made in the meantime is overwritten.');
        }

        if (!$dryRun) {
            return $this->apply($path, (string) $expect, $content, $operator, null);
        }

        $before = $this->read($path);

        if (null !== $expect && hash('sha256', $before) !== $expect) {
            throw $this->changed($path, $expect, hash('sha256', $before));
        }

        $this->assertLint($content, $path);

        return [
            'dryRun' => true,
            'path' => $path,
            'changed' => $before !== $content,
            'sha256Before' => hash('sha256', $before),
            'sha256After' => hash('sha256', $content),
            'lint' => 'ok',
            'diff' => $this->diff($path, $before, $content),
        ];
    }

    /**
     * Spielt den Stand vor einer Änderung byte-gleich zurück. Die Kennung stammt aus dem Manifest, nie ein Pfad; die
     * Datei muss noch genau den Stand haben, den die Bridge damals geschrieben hat (sonst Exit 4). Der überschriebene
     * Stand bekommt selbst eine Sicherung. Kein Lint-Abbruch: Zurück geht auch zu einem Stand, der nie lint-sauber war.
     *
     * @return array<string, mixed>
     */
    public function restore(string $id, string $operator): array
    {
        $this->assertAllowed($operator);

        if (!preg_match(self::BACKUP_ID, $id)) {
            throw new AgentException('invalid_input', 'The backup ID has the form 20261004T120000-0123abcd (from template:put or template:create).');
        }

        $folder = $this->projectDir.'/'.self::BACKUPS.'/'.$id;
        $this->assertOwnFolders([self::DIR, self::BACKUPS, self::BACKUPS.'/'.$id]);
        $manifest = is_file($folder.'/manifest.json') ? json_decode((string) file_get_contents($folder.'/manifest.json'), true) : null;
        $sha = static fn (mixed $value): bool => null === $value || (\is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value));

        if (!\is_array($manifest) || !\is_string($manifest['path'] ?? null) || !$sha($manifest['sha256Before'] ?? null) || !$sha($manifest['sha256After'] ?? null) || null === ($manifest['sha256Before'] ?? null) && null === ($manifest['sha256After'] ?? null)) {
            throw new AgentException('not_found', \sprintf('Backup "%s" does not exist.', $id));
        }

        // Stand davor: Inhalt der Sicherung, oder null = die Datei gab es nicht (Neuanlage, wird entfernt).
        $content = null;

        if (null !== $manifest['sha256Before']) {
            $content = (string) @file_get_contents($folder.'/before');

            if (hash('sha256', $content) !== $manifest['sha256Before']) {
                throw new \RuntimeException(\sprintf('Backup "%s" is damaged (SHA-256 differs from the manifest); nothing was changed.', $id));
            }
        }

        $path = $this->check($manifest['path'], null !== $manifest['sha256After']);

        return ['restoredFrom' => $id] + $this->apply($path, $manifest['sha256After'], $content, $operator, $id);
    }

    /**
     * Neue Datei aus einem Kern-Template (--from: Name wie in Contaos Hierarchie, z. B. event_upcoming oder
     * content_element/text); Inhalt von stdin, sonst eine Kopie der Kern-Vorlage. Nur in vorhandenen Ordnern (kein
     * mkdir). .html5 nur in templates/ oder einem Theme-Ordner (tl_theme.templates), denn nur dort sucht Contao, und
     * nur als <from>.html5 oder <from>_<name>.html5. .html.twig nur als templates/<from>.html.twig bzw.
     * templates/<from>/<variante>.html.twig (Kennung = Pfad); vor Contao 5.7 nur ohne aktives APCu.
     *
     * @return array<string, mixed>
     */
    public function create(string $input, string $from, string $content, bool $dryRun, string $operator): array
    {
        $this->assertAllowed($operator);
        $path = $this->check($input, false);
        $twig = str_ends_with($path, '.html.twig');

        if (!preg_match($twig ? '~^[a-z0-9_]+(/[a-z0-9_]+)*$~' : '/^[a-z0-9_]+$/', $from)) {
            throw new AgentException('invalid_input', 'Option --from takes a template name ('.($twig ? 'e.g. content_element/text' : 'e.g. event_upcoming').'), never a path.');
        }

        if ($twig) {
            $identifier = substr($path, \strlen('templates/'), -\strlen('.html.twig'));

            if ($identifier !== $from && !str_starts_with($identifier, $from.'/')) {
                throw new AgentException('invalid_input', \sprintf('A Twig template derived from "%s" is templates/%s.html.twig or a variant templates/%s/<name>.html.twig.', $from, $from, $from));
            }
        } else {
            $name = basename($path, '.html5');
            $folder = \dirname($path);
            $themes = $this->connection->fetchFirstColumn("SELECT templates FROM tl_theme WHERE templates != ''");

            if ($name !== $from && !str_starts_with($name, $from.'_')) {
                throw new AgentException('invalid_input', \sprintf('A template derived from "%s" is named %s.html5 or %s_<name>.html5.', $from, $from, $from));
            }

            if ('templates' !== $folder && !\in_array($folder, $themes, true)) {
                throw new AgentException('invalid_input', \sprintf('"%s" is neither templates/ nor a theme template folder; Contao would not use the template there.', $folder));
            }
        }

        self::assertHierarchyWritable($path);
        $source = $this->source($from, $twig ? '.html.twig' : '.html5');

        if ('' === $content) {
            $content = @file_get_contents($this->projectDir.'/'.$source);

            if (false === $content) {
                throw new \RuntimeException(\sprintf('The core template "%s" cannot be read; nothing was created.', $source));
            }
        }

        if (\strlen($content) > self::MAX_BYTES) {
            throw new AgentException('invalid_input', \sprintf('The template content must be at most %d bytes.', self::MAX_BYTES));
        }

        if (!$dryRun) {
            return ['from' => $source] + $this->apply($path, null, $content, $operator, null);
        }

        $this->assertLint($content, $path);

        return ['dryRun' => true, 'path' => $path, 'from' => $source, 'sha256After' => hash('sha256', $content), 'lint' => 'ok'];
    }

    /**
     * Ein Schritt unter flock: $expect = sha256 der vorhandenen Datei oder null (Datei darf nicht existieren);
     * $content = neuer Inhalt oder null (Datei entfernen). Sicherung mit Manifest vor der Schlussprüfung; Lint bricht nur
     * außerhalb von restore ab.
     *
     * @return array<string, mixed>
     */
    private function apply(string $path, string|null $expect, string|null $content, string $operator, string|null $restoredFrom): array
    {
        $absolute = $this->projectDir.'/'.$path;
        $appears = null === $expect;
        $hierarchy = $appears || null === $content;

        if ($hierarchy) {
            self::assertHierarchyWritable($path);
        }

        $lock = $this->lock();
        $partial = null;
        $mode = null;
        $lint = null;

        try {
            $before = $appears ? null : $this->read($path);
            $sha = null === $before ? null : hash('sha256', $before);

            if ($appears) {
                $this->check($path, false);
            } elseif ($sha !== $expect) {
                throw $this->changed($path, $expect, (string) $sha);
            }

            $after = null === $content ? null : hash('sha256', $content);

            if ($after === $sha) {
                return ['path' => $path, 'changed' => false, 'sha256Before' => $sha, 'sha256After' => $after, 'backup' => null];
            }

            try {
                if (null !== $content) {
                    // Punktname ohne Template-Endung: weder Twig (Endung .twig/.html5) noch {{file::}} finden die Teildatei.
                    $partial = \dirname($absolute).'/.agent-'.bin2hex(random_bytes(6)).'.tmp';

                    if (\strlen($content) !== @file_put_contents($partial, $content)) {
                        throw new \RuntimeException(\sprintf('Could not write next to "%s"; nothing was changed.', $path));
                    }

                    if ($appears) {
                        @chmod($partial, $mode = 0666 & ~umask());
                    } else {
                        $mode = $this->keepAttributes($partial, $absolute, $path);
                    }

                    $lint = $this->lint($partial, $content, $path);

                    if (null !== $lint && null === $restoredFrom) {
                        throw new AgentException('validation', 'Lint failed, nothing was changed: '.$lint, ['content' => $lint]);
                    }
                }

                $id = $this->backup($path, $before, $sha, $after, $operator, $restoredFrom);

                // Unmittelbar vor dem Austausch, nach der Sicherung: Pfad (Symlinks in Zwischenordnern), fremde Änderung
                // seit dem Lesen und der Schalter, frisch aus der Einstellungsdatei (Widerruf im Backend zählt).
                // Scheitert etwas, verschwindet die Sicherung wieder.
                try {
                    clearstatcache();

                    if ($appears && (file_exists($absolute) || is_link($absolute))) {
                        throw new AgentException('conflict', \sprintf('"%s" was created by someone else in the meantime; nothing was overwritten.', $path));
                    }

                    $this->check($path, !$appears);

                    if (!$appears && hash_file('sha256', $absolute) !== $sha) {
                        throw $this->changed($path, (string) $sha, (string) hash_file('sha256', $absolute));
                    }

                    if (!$this->switch->isOpenNow()) {
                        throw new AgentException('denied', 'The switch "Templates writable until" was closed or has expired; nothing was changed.');
                    }

                    if (null === $content) {
                        self::removeIfUnchanged($absolute, (string) $sha, $this->projectDir.'/'.self::BACKUPS.'/'.$id.'/removed', $path, $id);
                    } elseif ($appears) {
                        // Exklusiv: link() scheitert, wenn die Datei inzwischen existiert (auch in anderer Schreibweise).
                        if (!@link((string) $partial, $absolute)) {
                            clearstatcache();

                            if (file_exists($absolute) || is_link($absolute)) {
                                throw new AgentException('conflict', \sprintf('"%s" was created by someone else in the meantime; nothing was overwritten.', $path));
                            }

                            throw new \RuntimeException(\sprintf('Could not create "%s".', $path));
                        }
                    } elseif (!@rename((string) $partial, $absolute)) {
                        throw new \RuntimeException(\sprintf('Could not replace "%s"; nothing was changed.', $path));
                    }
                } catch (\Throwable $e) {
                    // inconsistent: die fremde Fassung liegt in der Sicherung, die bleibt.
                    if (!$e instanceof AgentException || 'inconsistent' !== $e->errorCode) {
                        (new Filesystem())->remove($this->projectDir.'/'.self::BACKUPS.'/'.$id);
                    }

                    throw $e;
                }
            } finally {
                if (null !== $partial && file_exists($partial)) {
                    @unlink($partial);
                }
            }

            $caches = $this->invalidate($absolute, $path, $hierarchy);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $action = match (true) {
            null !== $restoredFrom => 'restored '.$restoredFrom.' to',
            $appears => 'created',
            default => 'changed',
        };
        $failed = array_filter($caches, static fn (string $state): bool => str_starts_with($state, 'failed'));
        $this->logger->info(\sprintf('contao-agent-bridge: operator "%s" %s template "%s" (sha256 %s -> %s, backup %s)%s', $operator, $action, $path, $sha ?? 'none', $after ?? 'removed', $id, [] === $failed ? '' : '; clearing caches failed: '.implode(', ', array_keys($failed))));

        // Die Datei ist geschrieben, aber ein Cache zeigt womöglich weiter die alte Fassung: kein ok.
        if ([] !== $failed) {
            throw new AgentException('inconsistent', \sprintf('"%s" was written (backup %s, sha256 %s), but clearing caches failed: %s. Clear them by hand (contao:automator purgePageCache, cache:clear).', $path, $id, $after ?? 'removed', implode('; ', array_map(static fn (string $k, string $v): string => $k.' '.$v, array_keys($failed), $failed))), ['path' => $path, 'backup' => $id, 'sha256After' => $after ?? 'removed'] + $failed);
        }

        return [
            'path' => $path,
            'changed' => true,
            'created' => $appears,
            'removed' => null === $content,
            'sha256Before' => $sha,
            'sha256After' => $after,
            'backup' => $id,
            'mode' => null === $mode ? null : \sprintf('%04o', $mode),
            'lint' => $lint ?? (null === $content ? null : 'ok'),
            'caches' => $caches,
            'switchUntil' => $this->switch->state()['until'],
        ];
    }

    private function assertAllowed(string $operator): void
    {
        $this->reader->assertAdmin($operator);

        if (!$this->switch->isOpen()) {
            $state = $this->switch->state();

            throw new AgentException('denied', 'Writing templates is switched off: an admin sets "Templates writable until" in the system settings (section Agent Bridge)'.(isset($state['note']) ? ' ('.$state['note'].')' : '').'.');
        }

        if (null === $this->httpCache || !$this->httpCache->supports(CacheInvalidator::CLEAR)) {
            throw new \RuntimeException('The shared HTTP cache cannot be cleared (no reverse proxy client with clear support); templates are not written.');
        }
    }

    /**
     * Pfad exakt wie in Contao benannt, jeder Ordner genau so vorhanden (keine zweite Schreibweise daneben), keine
     * Symlinks (auch templates/ selbst nicht); $exists: Datei vorhanden (put, restore) bzw. weder sie noch ein Eintrag
     * gleichen Namens in anderer Schreibweise (create).
     */
    private function check(string $input, bool $exists = true): string
    {
        if (!preg_match(TemplateReader::WRITABLE_PATTERN, $input)) {
            throw new AgentException('invalid_input', 'Only existing templates below templates/ with the extension .html5 or .html.twig can be written (lower case letters, digits, "_" and "-").');
        }

        $path = $this->paths->forBase('templates')->check($input);

        if (null !== ($reason = TemplateReader::unwritableReason($path))) {
            throw new AgentException('invalid_input', \sprintf('"%s" cannot be written: %s.', $path, $reason));
        }

        $current = $this->projectDir.'/templates';

        if (is_link($current)) {
            throw new AgentException('invalid_input', 'templates/ is a symbolic link; templates are not written.');
        }

        $segments = \array_slice(explode('/', $path), 1);

        foreach ($segments as $i => $segment) {
            $last = $i === \count($segments) - 1;
            $entries = is_dir($current) && !is_link($current) ? scandir($current) : false;

            if (false === $entries || (!\in_array($segment, $entries, true) && (!$last || $exists))) {
                throw new AgentException('not_found', $last ? \sprintf('Template "%s" does not exist (template:create makes new ones).', $path) : \sprintf('Folder "%s" does not exist (no folders are created).', \dirname($path)));
            }

            if ($last && !$exists && \in_array($segment, $entries, true)) {
                throw new AgentException('invalid_input', \sprintf('Template "%s" exists already; change it with template:put.', $path));
            }

            foreach ($entries as $entry) {
                if ($entry !== $segment && AgentUpload::sameName($entry, $segment)) {
                    throw new AgentException('invalid_input', \sprintf('"%s" exists next to "%s" in another spelling; resolve that first.', $entry, $segment));
                }
            }

            $current .= '/'.$segment;
        }

        if ($exists && (is_link($current) || !is_file($current))) {
            throw new AgentException('invalid_input', \sprintf('"%s" is not a regular file.', $path));
        }

        return $path;
    }

    private function read(string $path): string
    {
        $absolute = $this->projectDir.'/'.$path;

        if (is_link($absolute) || !is_file($absolute)) {
            throw new AgentException('not_found', \sprintf('Template "%s" does not exist.', $path));
        }

        if (filesize($absolute) > self::MAX_BYTES) {
            throw new AgentException('invalid_input', \sprintf('"%s" is larger than %d bytes.', $path, self::MAX_BYTES));
        }

        $content = file_get_contents($absolute);

        if (false === $content) {
            throw new \RuntimeException(\sprintf('Could not read "%s".', $path));
        }

        return $content;
    }

    /**
     * @return resource
     */
    private function lock()
    {
        $dir = $this->projectDir.'/'.self::DIR;
        // Vor dem ersten Dateizugriff: ein Symlink an dieser Stelle lenkte Sperre und Sicherungen um.
        $this->assertOwnFolders([self::DIR, self::BACKUPS]);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException(\sprintf('Could not create "%s".', self::DIR));
        }

        $this->assertOwnFolders([self::DIR]);
        $lock = fopen($dir.'/templates.lock', 'c');

        if (false === $lock) {
            throw new \RuntimeException('Could not open the template lock.');
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            throw new AgentException('conflict', 'Another template write is running; retry the command.');
        }

        return $lock;
    }

    /**
     * Modus, Gruppe und Eigentümer der alten Datei auf die Teildatei; rename() übernähme sonst die der Teildatei.
     * Eigentümer lässt sich ohne root nicht setzen: läuft die Bridge als anderer Benutzer, wird nichts geschrieben.
     */
    private function keepAttributes(string $partial, string $absolute, string $path): int
    {
        $mode = fileperms($absolute) & 07777;
        $group = filegroup($absolute);
        @chmod($partial, $mode);

        if (filegroup($partial) !== $group) {
            @chgrp($partial, (int) $group);
        }

        clearstatcache();

        if (fileowner($partial) !== fileowner($absolute) || filegroup($partial) !== $group || (fileperms($partial) & 07777) !== $mode) {
            throw new AgentException('invalid_input', \sprintf('The bridge runs as another user or group than the owner of "%s"; replacing it would change owner, group or mode. Nothing was changed.', $path));
        }

        return $mode;
    }

    /**
     * Nur Syntax: php -l mit derselben PHP-Version (PHP_BINARY) bzw. Contaos Twig-Umgebung (Parser samt Contaos
     * dynamischem extends über den Pfad der Zieldatei), wie lint:twig, ohne zweiten Kernel.
     */
    private function lint(string $file, string $content, string $path): string|null
    {
        if (str_ends_with($path, '.html5')) {
            $process = new Process([PHP_BINARY, '-l', $file], null, null, null, 60);
            $process->run();

            return $process->isSuccessful() ? null : trim(str_replace($file, $path, $process->getOutput().$process->getErrorOutput()));
        }

        $absolute = $this->projectDir.'/'.$path;
        $name = null;

        foreach ($this->loader->getInheritanceChains() as $chain) {
            if (isset($chain[$absolute])) {
                $name = $chain[$absolute];

                break;
            }
        }

        // Neue Datei (noch nicht in der Hierarchie): compile() braucht einen Namen, den ein Loader kennt. Der nächste
        // vorhandene Name auf dem Weg der Kennung (Variante content_element/text/x → content_element/text); das
        // dynamische extends richtet sich nach dem Pfad, nicht nach dem Namen.
        for ($identifier = substr($path, \strlen('templates/'), -\strlen('.html.twig')); null === $name && '.' !== $identifier; $identifier = \dirname($identifier)) {
            if ($this->loader->exists('@Contao/'.$identifier.'.html.twig')) {
                $name = '@Contao/'.$identifier.'.html.twig';
            }
        }

        $name ??= '@Contao_Global/'.substr($path, \strlen('templates/'));

        try {
            // Wie lint:twig: auch kompilieren (prüft z. B. Pflichtargumente von Filtern).
            $this->twig->compile($this->twig->parse($this->twig->tokenize(new Source($content, $name, $absolute))));
        } catch (TwigError $e) {
            return \sprintf('%s (line %d)', $e->getRawMessage(), $e->getTemplateLine());
        } catch (\LogicException $e) {
            // Contaos dynamisches extends/use/include: Template nicht in der Hierarchie.
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Sicherungen stehen nur in echten Ordnern dieses Prozessbenutzers: ein Symlink oder fremder Ordner könnte sie umleiten
     * oder einem anderen Unix-Benutzer unterschieben. Fehlende Ordner zählen nicht.
     *
     * @param list<string> $folders relativ zum Projektordner
     */
    private function assertOwnFolders(array $folders): void
    {
        foreach ($folders as $folder) {
            $absolute = $this->projectDir.'/'.$folder;

            if (is_link($absolute) || (file_exists($absolute) && (!is_dir($absolute) || (\function_exists('posix_geteuid') && fileowner($absolute) !== posix_geteuid())))) {
                throw new AgentException('denied', \sprintf('"%s" is a symlink or not owned by the PHP user; nothing was changed.', $folder));
            }
        }
    }

    private function backup(string $path, string|null $before, string|null $sha, string|null $after, string $operator, string|null $restoredFrom): string
    {
        $base = $this->projectDir.'/'.self::BACKUPS;
        $this->assertOwnFolders([self::DIR, self::BACKUPS]);

        if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
            throw new \RuntimeException(\sprintf('Could not create "%s"; nothing was changed.', self::BACKUPS));
        }

        $this->assertOwnFolders([self::DIR, self::BACKUPS]);

        $id = date('Ymd\THis').'-'.bin2hex(random_bytes(4));

        // mkdir überschreibt nie: gleiche Kennung = Fehler statt fremder Sicherung.
        if (!@mkdir($base.'/'.$id, 0700)) {
            throw new \RuntimeException('Could not create the backup folder; nothing was changed.');
        }

        $manifest = json_encode([
            'id' => $id,
            'path' => $path,
            'sha256Before' => $sha,
            'sha256After' => $after,
            'time' => date('c'),
            'operator' => $operator,
            'restoredFrom' => $restoredFrom,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        // Ohne Datei davor (Neuanlage) gibt es nur das Manifest.
        if ((null !== $before && (\strlen($before) !== @file_put_contents($base.'/'.$id.'/before', $before) || hash_file('sha256', $base.'/'.$id.'/before') !== $sha)) || \strlen($manifest) !== @file_put_contents($base.'/'.$id.'/manifest.json', $manifest)) {
            (new Filesystem())->remove($base.'/'.$id);

            throw new \RuntimeException('Could not write the backup (disk full?); nothing was changed.');
        }

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function invalidate(string $absolute, string $path, bool $hierarchy = false): array
    {
        $caches = ['opcache' => 'cli only (PHP-FPM revalidates by file time)'];

        // Neue oder entfernte Datei: Hierarchie neu aufbauen wie das Template Studio (5.7 AbstractOperation::
        // refreshTemplateHierarchy() bzw. ThemeTemplatesListener). Liegt sie im Dateisystem (5.7 cache.app, 5.3 ohne
        // APCu), sieht der Webserver sie danach; sonst nicht (grenzen.md).
        if ($hierarchy) {
            try {
                $this->loader->warmUp(true);
                $caches['hierarchy'] = $this->storedInHierarchy($path) === file_exists($absolute) ? 'rebuilt' : 'failed: the stored template hierarchy does not reflect the change';
            } catch (\Throwable $e) {
                $caches['hierarchy'] = 'failed: '.$e->getMessage();
            }
        }

        if (\function_exists('opcache_invalidate')) {
            @opcache_invalidate($absolute, true);
        }

        // Wie Contao 5.3 beim Speichern eines Twig-Templates (DC_Folder::purgeCache()): ganzer Twig-Cache, denn auch
        // ableitende Templates und Proxys für .html5 sind dort kompiliert.
        $twigCache = $this->twig->getCache();

        if (\is_string($twigCache) && is_dir($twigCache)) {
            try {
                (new Filesystem())->remove($twigCache);
                $caches['twig'] = 'cleared';
            } catch (\Throwable $e) {
                $caches['twig'] = 'failed: '.$e->getMessage();
            }
        }

        // Auch für Twig: Contao kompiliert ein Template wieder unter denselben Dateinamen (Schlüssel = Pfad), und Twig
        // invalidiert den OPcache in prod (auto_reload aus) nicht selbst.
        sleep(self::OPCACHE_WAIT);

        try {
            $this->httpCache?->clearCache();
            $this->httpCache?->flush();
            $caches['http'] = 'cleared';
        } catch (\Throwable $e) {
            $caches['http'] = 'failed: '.$e->getMessage();
        }

        return $caches;
    }

    /**
     * Neue oder entfernte Twig-Dateien nur, wo die CLI die Hierarchie des Webservers erreicht: ab 5.7 cache.app
     * (Dateien); vorher cache.system, das bei aktivem APCu im Webserver in APCu liegt. Die CLI sieht die FPM-Einstellung
     * nicht; aktives APCu in der CLI gilt als Zeichen dafür (APCu nur in FPM bleibt unerkannt, siehe grenzen.md). Ohne APCu belegt mit apc.enabled=0.
     */
    private static function assertHierarchyWritable(string $path): void
    {
        if (str_ends_with($path, '.html.twig') && version_compare((string) InstalledVersions::getVersion('contao/core-bundle'), '5.7', '<') && \extension_loaded('apcu') && filter_var(\ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)) {
            throw new AgentException('invalid_input', 'Creating or removing Twig templates is refused here: before Contao 5.7 the template hierarchy lives in cache.system, which the web server keeps in APCu when APCu is enabled, out of reach of the command line. Ask an admin to add the file and run cache:clear.');
        }
    }

    /**
     * Lint ohne Schreiben im Zielordner (Probelauf): Teildatei im Temp-Ordner.
     */
    private function assertLint(string $content, string $path): void
    {
        $temp = (string) tempnam(sys_get_temp_dir(), 'agent-template-');

        try {
            if (\strlen($content) !== @file_put_contents($temp, $content)) {
                throw new \RuntimeException('Could not write the content to a temporary file for the lint.');
            }

            $error = $this->lint($temp, $content, $path);
        } finally {
            @unlink($temp);
        }

        if (null !== $error) {
            throw new AgentException('validation', 'Lint failed: '.$error, ['content' => $error]);
        }
    }

    /**
     * Kern-Vorlage eines Namens aus Contaos Hierarchie: die aktive Fassung unter vendor/ mit der passenden Endung (die
     * Kette ist nach Priorität geordnet, die erste gewinnt, wie ContaoFilesystemLoader::findTemplate()), aufgelöst
     * innerhalb von vendor/ (kein Symlink nach außen), nie ein Pfad aus der Eingabe.
     */
    private function source(string $from, string $extension): string
    {
        $vendor = realpath($this->projectDir.'/vendor');

        foreach ($this->loader->getInheritanceChains()[$from] ?? [] as $file => $name) {
            if (!str_starts_with($file, $this->projectDir.'/vendor/') || !str_ends_with($file, $extension)) {
                continue;
            }

            $real = realpath($file);

            if (false === $vendor || false === $real || !str_starts_with($real, $vendor.'/') || !is_file($real)) {
                throw new AgentException('invalid_input', \sprintf('The core template "%s" does not resolve to a file inside vendor/.', $from));
            }

            return substr($file, \strlen($this->projectDir) + 1);
        }

        throw new AgentException('not_found', \sprintf('There is no core template "%s" with the extension %s.', $from, $extension));
    }

    /**
     * Gespeicherte Hierarchie frisch aus dem Cache-Pool (nicht aus dem Speicher des Loaders): enthält sie den Pfad?
     * Contao prüft den Rückgabewert von save() nicht; so fällt ein nicht gespeicherter Neuaufbau auf.
     */
    private function storedInHierarchy(string $path): bool
    {
        $pool = (new \ReflectionProperty(ContaoFilesystemLoader::class, 'cachePool'))->getValue($this->loader);
        $key = (new \ReflectionClassConstant(ContaoFilesystemLoader::class, 'CACHE_KEY_HIERARCHY'))->getValue();
        $item = $pool->getItem($key);

        if (!$item->isHit() || !\is_array($chains = $item->get()[0] ?? null)) {
            throw new \RuntimeException('The template hierarchy was not stored.');
        }

        // Gespeichert sind Pfade relativ zum Projekt (getInheritanceChains() macht sie erst absolut).
        foreach ($chains as $chain) {
            if (isset($chain[$path]) || isset($chain[$this->projectDir.'/'.$path])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Entfernt eine Datei nur, wenn sie (noch) $sha hat, ohne Verlustfenster: erst atomar in die Sicherung verschieben,
     * dann prüfen. Kam eine fremde Fassung dazwischen, geht sie exklusiv zurück (Exit 4); ist inzwischen schon wieder
     * eine Datei da, bleibt die fremde Fassung in der Sicherung (inconsistent).
     */
    private static function removeIfUnchanged(string $absolute, string $sha, string $trash, string $path, string $id, \Closure|null $afterMove = null): void
    {
        if (!@rename($absolute, $trash)) {
            throw new \RuntimeException(\sprintf('Could not remove "%s"; nothing was changed.', $path));
        }

        // Nur für den Unit-Test: ein fremder Schreiber zwischen Verschieben und Zurücklegen.
        if (null !== $afterMove) {
            $afterMove();
        }

        // Lässt sich die verschobene Datei nicht prüfen, bleibt sie in der Sicherung (nie eine fremde Fassung verlieren).
        try {
            $actual = @hash_file('sha256', $trash);
        } catch (\Throwable) {
            $actual = false;
        }

        if (false === $actual) {
            throw new AgentException('inconsistent', \sprintf('"%s" was moved to backup %s but could not be checked; it is kept there as "removed", put it back by hand if it was not the created version.', $path, $id), ['path' => $path, 'backup' => $id]);
        }

        if ($actual === $sha) {
            @unlink($trash);

            return;
        }

        if (@link($trash, $absolute)) {
            @unlink($trash);

            throw new AgentException('conflict', \sprintf('"%s" was changed by someone else just before removing it; it was put back unchanged, nothing was removed.', $path));
        }

        throw new AgentException('inconsistent', \sprintf('"%s" was changed by someone else just before removing it, and a new file appeared since; the other version is kept as "removed" in backup %s.', $path, $id), ['path' => $path, 'backup' => $id]);
    }

    private function diff(string $path, string $before, string $after): string|null
    {
        $a = (string) tempnam(sys_get_temp_dir(), 'agent-diff-');
        $b = (string) tempnam(sys_get_temp_dir(), 'agent-diff-');

        try {
            file_put_contents($a, $before);
            file_put_contents($b, $after);
            $process = new Process(['diff', '-u', '--label', 'a/'.$path, '--label', 'b/'.$path, $a, $b], null, null, null, 60);
            $process->run();

            // 0 = gleich, 1 = verschieden, sonst kein diff verfügbar.
            return \in_array($process->getExitCode(), [0, 1], true) ? $process->getOutput() : null;
        } finally {
            @unlink($a);
            @unlink($b);
        }
    }

    private function changed(string $path, string $expected, string $actual): AgentException
    {
        return new AgentException('conflict', \sprintf('"%s" no longer has SHA-256 %s (now %s): it was changed in the meantime; nothing was written.', $path, $expected, $actual));
    }
}
