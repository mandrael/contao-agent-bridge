<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\CoreBundle\Twig\Loader\ContaoFilesystemLoader;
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
            return $this->replace($path, $content, (string) $expect, $operator, null);
        }

        $before = $this->read($path);

        if (null !== $expect && hash('sha256', $before) !== $expect) {
            throw $this->changed($path, $expect, hash('sha256', $before));
        }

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
            throw new AgentException('invalid_input', 'The backup ID has the form 20261004T120000-0123abcd (from template:put).');
        }

        $folder = $this->projectDir.'/'.self::BACKUPS.'/'.$id;
        $manifest = is_file($folder.'/manifest.json') ? json_decode((string) file_get_contents($folder.'/manifest.json'), true) : null;

        if (!\is_array($manifest) || !\is_string($manifest['path'] ?? null) || !\is_string($manifest['sha256Before'] ?? null) || !\is_string($manifest['sha256After'] ?? null)) {
            throw new AgentException('not_found', \sprintf('Backup "%s" does not exist.', $id));
        }

        $path = $this->check($manifest['path']);
        $content = (string) @file_get_contents($folder.'/before');

        if (hash('sha256', $content) !== $manifest['sha256Before']) {
            throw new \RuntimeException(\sprintf('Backup "%s" is damaged (SHA-256 differs from the manifest); nothing was changed.', $id));
        }

        return ['restoredFrom' => $id] + $this->replace($path, $content, $manifest['sha256After'], $operator, $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function replace(string $path, string $content, string $expect, string $operator, string|null $restoredFrom): array
    {
        $absolute = $this->projectDir.'/'.$path;
        $lock = $this->lock();

        try {
            $before = $this->read($path);
            $sha = hash('sha256', $before);

            if ($sha !== $expect) {
                throw $this->changed($path, $expect, $sha);
            }

            $after = hash('sha256', $content);

            if ($after === $sha) {
                return ['path' => $path, 'changed' => false, 'sha256Before' => $sha, 'sha256After' => $after, 'backup' => null];
            }

            // Punktname ohne Template-Endung: weder Twig (Endung .twig/.html5) noch {{file::}} finden die Teildatei.
            $partial = \dirname($absolute).'/.agent-'.bin2hex(random_bytes(6)).'.tmp';

            try {
                if (\strlen($content) !== @file_put_contents($partial, $content)) {
                    throw new \RuntimeException(\sprintf('Could not write next to "%s"; nothing was changed.', $path));
                }

                $mode = $this->keepAttributes($partial, $absolute, $path);
                $lint = $this->lint($partial, $content, $path);

                if (null !== $lint && null === $restoredFrom) {
                    throw new AgentException('validation', 'Lint failed, nothing was changed: '.$lint, ['content' => $lint]);
                }

                $id = $this->backup($path, $before, $sha, $after, $operator, $restoredFrom);

                // Unmittelbar vor dem Austausch, nach der Sicherung: Pfad (Symlinks in Zwischenordnern), fremde Änderung
                // seit dem Lesen und der Schalter, frisch aus der Einstellungsdatei (Widerruf im Backend zählt).
                // Scheitert etwas, verschwindet die Sicherung wieder.
                try {
                    $this->check($path);

                    if (hash_file('sha256', $absolute) !== $sha) {
                        throw $this->changed($path, $sha, (string) hash_file('sha256', $absolute));
                    }

                    if (!$this->switch->isOpenNow()) {
                        throw new AgentException('denied', 'The switch "Templates writable until" was closed or has expired; nothing was changed.');
                    }

                    if (!@rename($partial, $absolute)) {
                        throw new \RuntimeException(\sprintf('Could not replace "%s"; nothing was changed.', $path));
                    }
                } catch (\Throwable $e) {
                    (new Filesystem())->remove($this->projectDir.'/'.self::BACKUPS.'/'.$id);

                    throw $e;
                }
            } finally {
                if (file_exists($partial)) {
                    @unlink($partial);
                }
            }

            $caches = $this->invalidate($absolute, $path);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $failed = array_filter($caches, static fn (string $state): bool => str_starts_with($state, 'failed'));
        $this->logger->info(\sprintf('contao-agent-bridge: operator "%s" %s template "%s" (sha256 %s -> %s, backup %s)%s', $operator, null === $restoredFrom ? 'changed' : 'restored '.$restoredFrom.' to', $path, $sha, $after, $id, [] === $failed ? '' : '; clearing caches failed: '.implode(', ', array_keys($failed))));

        // Die Datei ist ersetzt, aber ein Cache zeigt womöglich weiter die alte Fassung: kein ok.
        if ([] !== $failed) {
            throw new AgentException('inconsistent', \sprintf('"%s" was replaced (backup %s, sha256 %s), but clearing caches failed: %s. Clear them by hand (contao:automator purgePageCache, cache:clear).', $path, $id, $after, implode('; ', array_map(static fn (string $k, string $v): string => $k.' '.$v, array_keys($failed), $failed))), ['path' => $path, 'backup' => $id, 'sha256After' => $after] + $failed);
        }

        return [
            'path' => $path,
            'changed' => true,
            'sha256Before' => $sha,
            'sha256After' => $after,
            'backup' => $id,
            'mode' => \sprintf('%04o', $mode),
            'lint' => $lint ?? 'ok',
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
     * Pfad exakt wie in Contao benannt, jedes Segment genau so im Ordner vorhanden (keine zweite Schreibweise daneben),
     * keine Symlinks (auch templates/ selbst nicht), Datei vorhanden.
     */
    private function check(string $input): string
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

        foreach (\array_slice(explode('/', $path), 1) as $segment) {
            $entries = is_dir($current) ? scandir($current) : false;

            if (false === $entries || !\in_array($segment, $entries, true)) {
                throw new AgentException('not_found', \sprintf('Template "%s" does not exist (creating templates is not supported).', $path));
            }

            foreach ($entries as $entry) {
                if ($entry !== $segment && AgentUpload::sameName($entry, $segment)) {
                    throw new AgentException('invalid_input', \sprintf('"%s" exists next to "%s" in another spelling; resolve that first.', $entry, $segment));
                }
            }

            $current .= '/'.$segment;
        }

        if (is_link($current) || !is_file($current)) {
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

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException(\sprintf('Could not create "%s".', self::DIR));
        }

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
        $name = '@Contao_Global/'.substr($path, \strlen('templates/'));

        foreach ($this->loader->getInheritanceChains() as $chain) {
            if (isset($chain[$absolute])) {
                $name = $chain[$absolute];

                break;
            }
        }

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

    private function backup(string $path, string $before, string $sha, string $after, string $operator, string|null $restoredFrom): string
    {
        $base = $this->projectDir.'/'.self::BACKUPS;

        if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
            throw new \RuntimeException(\sprintf('Could not create "%s"; nothing was changed.', self::BACKUPS));
        }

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

        if (\strlen($before) !== @file_put_contents($base.'/'.$id.'/before', $before) || hash_file('sha256', $base.'/'.$id.'/before') !== $sha || \strlen($manifest) !== @file_put_contents($base.'/'.$id.'/manifest.json', $manifest)) {
            (new Filesystem())->remove($base.'/'.$id);

            throw new \RuntimeException('Could not write the backup (disk full?); nothing was changed.');
        }

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function invalidate(string $absolute, string $path): array
    {
        $caches = ['opcache' => 'cli only (PHP-FPM revalidates by file time)'];

        if (\function_exists('opcache_invalidate')) {
            @opcache_invalidate($absolute, true);
        }

        // Wie Contao 5.3 beim Speichern eines Twig-Templates (DC_Folder::purgeCache()): ganzer Twig-Cache, denn auch
        // ableitende Templates und Proxys für .html5 sind dort kompiliert. Die Hierarchie ändert sich nicht (nur
        // vorhandene Dateien).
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
