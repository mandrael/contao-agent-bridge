<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Twig\Loader\ContaoFilesystemLoader;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Backend\BackendContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Templates unter templates/ lesen (nur Admin-Operatoren, nur lesend). Templates sind ausführbarer Code (.html5 wird als
 * PHP eingebunden, Twig läuft ohne Sandbox); darum gilt schon das Lesen nur für Admins. Nur die Endungen .html5 und
 * .html.twig (exakt, Kleinbuchstaben), Pfade über FilePath mit Basis templates (kein .., kein Symlink).
 */
class TemplateReader
{
    private const BASE = 'templates';

    private const TYPES = ['.html5' => 'html5', '.html.twig' => 'twig'];

    /** Was template:put schreiben darf: Segmente nur Kleinbuchstaben, Ziffern, „_“, „-“, Endung .html5 oder .html.twig. */
    public const WRITABLE_PATTERN = '~^templates(/[a-z0-9_-]+)+\.(html5|html\.twig)$~';

    private const MAX_BYTES = 2097152;

    /** @var array<string, string>|null Pfad (absolut) => Template-Kennung der Contao-Hierarchie */
    private array|null $index = null;

    /** @var array<string, array<string, string>>|null */
    private array|null $chains = null;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly BackendContext $backend,
        private readonly Security $security,
        private readonly FilePath $paths,
        private readonly ContaoFilesystemLoader $loader,
        private readonly TemplateSwitch $switch,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * Grund, warum Schreiben hier nie erlaubt wird (null = grundsätzlich beschreibbar, sobald der Schalter es erlaubt).
     */
    public static function unwritableReason(string $path): string|null
    {
        if (!preg_match(self::WRITABLE_PATTERN, $path)) {
            return 'only lower case letters, digits, "_" and "-" in names';
        }

        $segments = explode('/', $path);
        $name = array_pop($segments);

        if ('bundles' === ($segments[1] ?? null)) {
            return 'templates/bundles/ needs a container rebuild';
        }

        if (\in_array('backend', $segments, true) || str_starts_with($name, 'be_')) {
            return 'a faulty backend template locks the backend out';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function list(string $operator): array
    {
        $this->assertAdmin($operator);

        $entries = [];
        $skipped = 0;
        $folder = $this->projectDir.'/'.self::BASE;

        if (is_dir($folder)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));

            /** @var \SplFileInfo $file */
            foreach ($files as $file) {
                $path = self::BASE.substr($file->getPathname(), \strlen($folder));
                $type = $file->isLink() || !$file->isFile() ? null : $this->type($path);

                if (null === $type) {
                    ++$skipped;

                    continue;
                }

                $reason = self::unwritableReason($path);
                $entries[] = [
                    'path' => $path,
                    'type' => $type,
                    'sha256' => hash_file('sha256', $file->getPathname()),
                    'size' => $file->getSize(),
                    'overridesCore' => null !== $this->core($path),
                    'writable' => null === $reason,
                ] + (null === $reason ? [] : ['unwritableReason' => $reason]);
            }
        }

        usort($entries, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return [
            'writeSwitch' => $this->switch->state(),
            'count' => \count($entries),
            'skippedOtherFiles' => $skipped,
            'templates' => $entries,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $input, string $operator, bool $withCore): array
    {
        $this->assertAdmin($operator);

        $path = $this->paths->forBase(self::BASE)->check($input);

        if (null === ($type = $this->type($path))) {
            throw new AgentException('invalid_input', 'Only .html5 and .html.twig templates (lower case) can be read.');
        }

        $absolute = $this->projectDir.'/'.$path;

        if (!is_file($absolute)) {
            throw new AgentException('not_found', \sprintf('Template "%s" does not exist.', $path));
        }

        $content = $this->read($absolute, $path);
        $reason = self::unwritableReason($path);
        $core = $this->core($path);

        if (null !== $core && $withCore) {
            $core['sha256'] = hash('sha256', $coreContent = $this->read($this->projectDir.'/'.$core['path'], $core['path']));
            $core['content'] = $coreContent;
        }

        return [
            'path' => $path,
            'type' => $type,
            'sha256' => hash('sha256', $content),
            'size' => \strlen($content),
            'writable' => null === $reason,
            'unwritableReason' => $reason,
            'overridesCore' => null !== $core,
            'core' => $core,
            'content' => $content,
        ];
    }

    public function assertAdmin(string $operator): void
    {
        $this->framework->initialize();
        $this->backend->enter($operator, ['do' => 'tpl_editor', 'table' => 'tl_templates']);
        $user = $this->security->getUser();

        if (!$user instanceof BackendUser || !$user->isAdmin) {
            throw new AgentException('denied', 'Templates are executable code: only admin operators may read them.');
        }
    }

    private function type(string $path): string|null
    {
        foreach (self::TYPES as $extension => $type) {
            if (str_ends_with($path, $extension) && \strlen($path) > \strlen($extension) + \strlen(self::BASE) + 1) {
                return $type;
            }
        }

        return null;
    }

    private function read(string $absolute, string $path): string
    {
        $size = filesize($absolute);

        if (false === $size || $size > self::MAX_BYTES) {
            throw new AgentException('invalid_input', \sprintf('"%s" is larger than %d bytes.', $path, self::MAX_BYTES));
        }

        return (string) file_get_contents($absolute);
    }

    /**
     * Das Kern-Template gleicher Kennung aus Contaos Template-Hierarchie (aktiver Eintrag unter vendor/contao/);
     * nur Pfad und Herkunft. Eine Twig-Datei überschreibt auch das gleichnamige Legacy-Template (mod_article).
     *
     * @return array{path: string, origin: string}|null
     */
    private function core(string $path): array|null
    {
        $this->chains ??= $this->loader->getInheritanceChains();

        if (null === $this->index) {
            $this->index = [];

            foreach ($this->chains as $identifier => $chain) {
                foreach ($chain as $file => $name) {
                    $this->index[$file] = $identifier;
                }
            }
        }

        $absolute = $this->projectDir.'/'.$path;
        // Legacy: der Dateiname ist die Kennung, auch in Theme-Unterordnern. Twig: Kennung der Hierarchie, sonst
        // (nicht darin, z. B. frisch angelegt) aus dem Pfad.
        $identifier = str_ends_with($path, '.html5')
            ? basename($path, '.html5')
            : $this->index[$absolute] ?? substr($path, \strlen(self::BASE) + 1, -\strlen('.html.twig'));
        $vendor = $this->projectDir.'/vendor/contao/';

        // Aktive Kern-Fassung: die Kette ist nach Priorität geordnet (erste gewinnt, ContaoFilesystemLoader::findTemplate());
        // gleiche Endung bevorzugt, sonst die gleichnamige andere (Twig-Datei über mod_article.html5).
        $candidates = array_filter($this->chains[$identifier] ?? [], static fn (string $file): bool => str_starts_with($file, $vendor) && $file !== $absolute, ARRAY_FILTER_USE_KEY);
        $extension = str_ends_with($path, '.html5') ? '.html5' : '.html.twig';
        $same = array_filter($candidates, static fn (string $file): bool => str_ends_with($file, $extension), ARRAY_FILTER_USE_KEY);

        $pick = [] !== $same ? $same : $candidates;

        if (null === $file = array_key_first($pick)) {
            return null;
        }

        return ['path' => substr($file, \strlen($this->projectDir) + 1), 'origin' => $pick[$file]];
    }
}
