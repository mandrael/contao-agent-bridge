<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Validator;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Zentrale Pfadprüfung für alle file:*-Befehle und Datei-Verweise: Eingaben sind relativ zum Projekt und liegen
 * genau im Upload-Pfad (files). Contao setzt diese Grenze selbst nicht durch (DC_Folder::move prüft nur den Regex
 * ^files, USER_CAN_ACCESS_PATH vergleicht nur Text-Präfixe), darum läuft jede Operation zuerst hierüber.
 */
class FilePath
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%contao.upload_path%')]
        private readonly string $uploadPath,
    ) {
    }

    public function uploadPath(): string
    {
        return $this->uploadPath;
    }

    /**
     * Dieselbe Prüfung für einen anderen Basisordner im Projekt (z. B. templates); files bleibt der Standard.
     */
    public function forBase(string $base): self
    {
        return new self($this->projectDir, $base);
    }

    /**
     * @return string geprüfter Pfad (ohne abschließenden Schrägstrich), z. B. files/ordner/bild.jpg
     */
    public function check(string $input): string
    {
        if ('' === $input || !mb_check_encoding($input, 'UTF-8') || preg_match('/[\x00-\x1f\x7f\\\\]/', $input)) {
            throw $this->invalid('must not be empty and must not contain backslashes or control characters');
        }

        if (str_starts_with($input, '/')) {
            throw $this->invalid('must be relative to the project, not absolute');
        }

        $path = str_ends_with($input, '/') ? substr($input, 0, -1) : $input;
        $segments = explode('/', $path);

        // Auch leere Segmente (a//b): Contao normalisiert sie, der Vergleich mit Präfixen würde sonst abweichen.
        if (Validator::isInsecurePath($path) || array_intersect($segments, ['', '.', '..'])) {
            throw $this->invalid('must not contain empty, "." or ".." segments');
        }

        // Präfix genau files oder files/…, nie filesX/… oder files-x/….
        if ($path !== $this->uploadPath && !str_starts_with($path, $this->uploadPath.'/')) {
            throw $this->invalid(\sprintf('must be "%s" or below "%s/"', $this->uploadPath, $this->uploadPath));
        }

        $this->assertInside($path);

        return $path;
    }

    /**
     * realpath des vorhandenen Teils bleibt unter realpath(<projekt>/files), und unterhalb von files/ ist kein Segment
     * ein Symlink (rrdir würde sonst beim Löschen den Inhalt des Link-Ziels leeren). files/ selbst darf ein Symlink sein.
     */
    private function assertInside(string $path): void
    {
        $base = realpath($this->projectDir.'/'.$this->uploadPath);

        if (false === $base) {
            throw new AgentException('not_found', \sprintf('The upload folder "%s" does not exist.', $this->uploadPath));
        }

        $current = $this->projectDir.'/'.$this->uploadPath;

        foreach (explode('/', substr($path, \strlen($this->uploadPath) + 1)) as $segment) {
            if ('' === $segment) {
                break;
            }

            $current .= '/'.$segment;

            if (is_link($current)) {
                throw $this->invalid('must not contain a symbolic link');
            }

            if (!file_exists($current)) {
                break;
            }

            $real = realpath($current);

            if (false === $real || ($real !== $base && !str_starts_with($real, $base.'/'))) {
                throw $this->invalid('leaves the upload folder');
            }
        }
    }

    private function invalid(string $reason): AgentException
    {
        return new AgentException('invalid_input', 'Invalid file path: it '.$reason.'.');
    }
}
