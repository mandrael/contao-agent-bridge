<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\StringUtil;
use Contao\Validator;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Liest Dateien direkt aus tl_files (DBAFS) und dem Dateisystem, ohne Seiteneffekte. Jeder Pfad läuft zuerst durch
 * FilePath, danach durch die Rechte aus FileAccess. Löst außerdem Pfade und UUIDs für Datei-Verweise auf.
 */
class FileReader
{
    private const UUID_SHAPE = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly Connection $connection,
        private readonly FilePath $paths,
        private readonly FileAccess $access,
        private readonly RowFingerprint $fingerprints,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $ref, string|null $operator): array
    {
        $this->access->enter($operator);

        return $this->entry($this->find($ref), true);
    }

    /**
     * Antwort der Schreibbefehle: derselbe Eintrag wie file:get, frisch aus tl_files gelesen.
     *
     * @return array<string, mixed>
     */
    public function detail(string $path): array
    {
        return $this->entry($this->fetch('path', $path), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function list(string $folder, bool $deep, string|null $name, string|null $ext, string|null $type, int $limit, string|null $operator): array
    {
        $this->access->enter($operator);
        $path = $this->paths->check($folder);
        $this->access->assertPath($path);

        // files/ selbst hat keinen Eintrag in tl_files.
        if ($path !== $this->paths->uploadPath() && 'folder' !== $this->fetch('path', $path)['type']) {
            throw new AgentException('invalid_input', \sprintf('"%s" is not a folder.', $path));
        }

        $like = static fn (string $text): string => addcslashes($text, '%_\\');
        $sql = 'SELECT * FROM tl_files WHERE path LIKE ?';
        $params = [$like($path).'/%'];

        if (!$deep) {
            $sql .= " AND LOCATE('/', path, ?) = 0";
            $params[] = mb_strlen($path) + 2;
        }

        if (null !== $name) {
            // tl_files.name ist binär sortiert (utf8mb4_bin); die Suche soll Groß-/Kleinschreibung ignorieren.
            $sql .= ' AND LOWER(name) LIKE ?';
            $params[] = '%'.$like(mb_strtolower($name)).'%';
        }

        foreach (['extension' => $ext, 'type' => $type] as $column => $value) {
            if (null !== $value) {
                $sql .= ' AND '.$column.' = ?';
                $params[] = $value;
            }
        }

        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY path LIMIT '.($limit + 1), $params);

        return [
            'folder' => $path,
            'count' => min(\count($rows), $limit),
            'more' => \count($rows) > $limit,
            'entries' => array_map(fn (array $row): array => $this->entry($row, false), \array_slice($rows, 0, $limit)),
        ];
    }

    /**
     * Zeile von tl_files zu Pfad oder UUID (Text mit Bindestrichen), samt Rechteprüfung des Operators.
     *
     * @return array<string, mixed>
     */
    public function find(string $ref): array
    {
        if (!preg_match(self::UUID_SHAPE, $ref)) {
            $path = $this->paths->check($ref);
            $this->access->assertPath($path);

            return $this->fetch('path', $path);
        }

        if (!Validator::isStringUuid(strtolower($ref))) {
            throw new AgentException('invalid_input', \sprintf('"%s" is not a valid UUID.', $ref));
        }

        // Der gespeicherte Pfad läuft wie jede Eingabe durch die Pfadprüfung (z. B. Ordner, der inzwischen ein Symlink ist).
        $row = $this->fetch('uuid', $ref);
        $this->paths->check($row['path']);
        $this->access->assertPath($row['path']);

        return $row;
    }

    /**
     * UUID-Text einer Datei für ein fileTree-Feld von record:create/update: UUID oder Pfad, beides muss in tl_files
     * stehen (Contaos Widget speichert unbekannte UUIDs still und macht aus ungültigem Text Müll). Mit $checkMounts muss
     * jede Datei im Filemount des Benutzers liegen, ausgenommen die schon gespeicherten ($unchecked, UUID-Text).
     *
     * @param list<string> $unchecked
     */
    public function fileTreeValue(string $field, mixed $value, bool $multiple, bool $checkMounts = false, array $unchecked = []): mixed
    {
        if (null === $value || '' === $value || [] === $value) {
            return $value;
        }

        if (!\is_string($value) && !(\is_array($value) && array_is_list($value))) {
            throw new AgentException('invalid_input', \sprintf('Field "%s" takes a UUID or path, or a list of them.', $field), [$field => 'UUID, path or list expected']);
        }

        $items = match (true) {
            \is_array($value) => $value,
            $multiple && str_contains($value, ',') && preg_match('/^[0-9a-f-]{36}(,[0-9a-f-]{36})+$/i', $value) => explode(',', $value),
            default => [$value],
        };

        if (!$multiple && (\is_array($value) || \count($items) > 1)) {
            throw new AgentException('invalid_input', \sprintf('Field "%s" takes a single file.', $field), [$field => 'single file expected']);
        }

        $uuids = [];

        foreach ($items as $item) {
            try {
                if (!\is_string($item) || '' === $item) {
                    throw new AgentException('invalid_input', 'Expected a UUID or a path.');
                }

                $row = $this->fetch(preg_match(self::UUID_SHAPE, $item) ? 'uuid' : 'path', $this->reference($item));
                // Auch der gespeicherte Pfad einer UUID muss im Upload-Ordner liegen (kein Symlink nach außen).
                $this->paths->check($row['path']);
                $uuids[] = StringUtil::binToUuid($row['uuid']);
            } catch (AgentException $e) {
                throw new AgentException('invalid_input', \sprintf('Field "%s": %s', $field, $e->getMessage()), [$field => 'unknown file or invalid UUID or path']);
            }

            if ($checkMounts && !\in_array(end($uuids), $unchecked, true)) {
                $this->access->assertMounted($row['path']);
            }
        }

        return \is_array($value) || \count($items) > 1 ? $uuids : $uuids[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(string $column, string $value): array
    {
        $row = 'uuid' === $column
            ? $this->connection->fetchAssociative('SELECT * FROM tl_files WHERE uuid = UNHEX(?)', [str_replace('-', '', strtolower($value))])
            : $this->connection->fetchAssociative('SELECT * FROM tl_files WHERE path = ?', [$value]);

        if (false === $row) {
            throw new AgentException('not_found', \sprintf('No file or folder "%s" in the file manager (tl_files).', $value));
        }

        return $row;
    }

    private function reference(string $item): string
    {
        if (preg_match(self::UUID_SHAPE, $item)) {
            return Validator::isStringUuid(strtolower($item)) ? $item : throw new AgentException('invalid_input', \sprintf('"%s" is not a valid UUID.', $item));
        }

        return $this->paths->check($item);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function entry(array $row, bool $detail): array
    {
        $absolute = $this->projectDir.'/'.$row['path'];
        $isFile = 'file' === $row['type'];
        // Kein Dateisystemzugriff auf Pfade, die die Pfadprüfung ablehnt (Listeneinträge, Symlinks).
        $onDisk = $this->isSafe($row['path']) && ($isFile ? is_file($absolute) : is_dir($absolute));

        $entry = [
            'path' => $row['path'],
            'uuid' => StringUtil::binToUuid($row['uuid']),
            'type' => $row['type'],
            'ext' => '' === (string) $row['extension'] ? null : $row['extension'],
            'size' => $isFile && $onDisk ? filesize($absolute) : null,
            'mtime' => $onDisk ? filemtime($absolute) : (int) $row['lastModified'],
        ];

        if (!$detail) {
            return $entry;
        }

        $image = $isFile && $onDisk ? @getimagesize($absolute) : false;
        $public = $onDisk && $this->isPublic($row['path'], $isFile);
        $part = array_map(static fn ($value) => null === $value || '' === $value ? null : (float) $value, [
            'x' => $row['importantPartX'] ?? null, 'y' => $row['importantPartY'] ?? null,
            'width' => $row['importantPartWidth'] ?? null, 'height' => $row['importantPartHeight'] ?? null,
        ]);

        return $entry + [
            'name' => $row['name'],
            'on_disk' => $onDisk,
            'mime' => $isFile && $onDisk && \function_exists('mime_content_type') ? (mime_content_type($absolute) ?: null) : null,
            'width' => false === $image ? null : $image[0],
            'height' => false === $image ? null : $image[1],
            'hash' => '' === (string) $row['hash'] ? null : $row['hash'],
            'public' => $public,
            'url' => $public ? '/'.implode('/', array_map(rawurlencode(...), explode('/', $row['path']))) : null,
            'meta' => (object) StringUtil::deserialize($row['meta'] ?? null, true),
            'important_part' => ($part['width'] ?? 0) > 0 && ($part['height'] ?? 0) > 0 ? $part : null,
            'fingerprint' => $this->fingerprints->of($row),
        ];
    }

    private function isSafe(string $path): bool
    {
        try {
            $this->paths->check($path);

            return true;
        } catch (AgentException) {
            return false;
        }
    }

    /**
     * Wie Folder::isUnprotected(): der Ordner oder ein Elternordner (bis files/) enthält die Markerdatei .public.
     */
    private function isPublic(string $path, bool $isFile): bool
    {
        $folder = $isFile ? \dirname($path) : $path;

        while (str_starts_with($folder, $this->paths->uploadPath())) {
            if (is_file($this->projectDir.'/'.$folder.'/.public')) {
                return true;
            }

            $folder = \dirname($folder);
        }

        return false;
    }
}
