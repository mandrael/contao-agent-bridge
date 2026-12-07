<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Controller;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\DataContainer;
use Contao\Automator;
use Contao\BackendUser;
use Contao\Config;
use Contao\Dbafs;
use Contao\DC_Folder;
use Contao\Message;
use Contao\StringUtil;
use Contao\System;
use Contao\Validator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Backend\AgentUpload;
use Mandrael\ContaoAgentBridgeBundle\Backend\BackendContext;
use Mandrael\ContaoAgentBridgeBundle\Backend\DcAgent;
use Mandrael\ContaoAgentBridgeBundle\Backend\DcFolderAgent;
use Mandrael\ContaoAgentBridgeBundle\Backend\DryRunStop;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Schreibt im Dateisystem über den Weg des Backends (DC_Folder): fop, Filemounts, Feldrechte, Callbacks, Versionen,
 * Protokoll, Symlinks. Keine Transaktion um Dateioperationen (die Platte rollt nicht mit zurück, das Backend tut es
 * auch nicht): Vorprüfung, Ausführung, Nachprüfung von Platte und tl_files; Abweichung = Exit 1 mit dem Zustand.
 * Nur Metadaten (reine Datenbank) laufen in einer Transaktion. Danach invalidiert die Bridge die Cache-Tags aller
 * Verwender, was DC_Folder selbst nie tut.
 */
class FileWriter
{
    private const IMPORTANT_PART = ['importantPartX', 'importantPartY', 'importantPartWidth', 'importantPartHeight'];

    public function __construct(
        private readonly BackendContext $backend,
        private readonly FileAccess $access,
        private readonly FileReader $files,
        private readonly FilePath $paths,
        private readonly FileUsages $usages,
        private readonly RowFingerprint $fingerprints,
        private readonly Connection $connection,
        private readonly RequestStack $requestStack,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'contao.filesystem.dbafs.files')]
        private readonly object $dbafs,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * Legt einen Ordner an, auch verschachtelt (Contao: create im tiefsten vorhandenen Ordner, dann Umbenennen von
     * __new__ in den Rest des Pfads). --public macht den neuen (tiefsten) Ordner öffentlich; unter einem öffentlichen
     * Ordner ist er es ohnehin.
     *
     * @return array<string, mixed>
     */
    public function mkdir(string $input, bool $public, bool $dryRun, string $operator): array
    {
        $this->backend->assertOperator($operator);
        $path = $this->paths->check($input);

        if ($path === $this->paths->uploadPath()) {
            throw new AgentException('conflict', \sprintf('"%s" already exists.', $path));
        }

        // Erst Modul und Mount, dann Existenzprüfungen: sonst verriete der Exit-Code Pfade außerhalb der Rechte.
        return $this->run($operator, [], function (Request $request) use ($path, $public, $dryRun, $operator): array {
            $this->access->assertPath($path);

            return $this->createFolder($request, $path, $public, $dryRun, $operator);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function createFolder(Request $request, string $path, bool $public, bool $dryRun, string $operator): array
    {
        if (file_exists($this->absolute($path)) || is_link($this->absolute($path))) {
            throw new AgentException('conflict', \sprintf('"%s" already exists.', $path));
        }

        $parent = \dirname($path);

        while (!is_dir($this->absolute($parent))) {
            if (file_exists($this->absolute($parent))) {
                throw new AgentException('invalid_input', \sprintf('"%s" is a file, not a folder.', $parent));
            }

            $parent = \dirname($parent);
        }

        $name = substr($path, \strlen($parent) + 1);
        array_map(self::assertName(...), explode('/', $name));
        $new = $parent.'/__new__';

        if (file_exists($this->absolute($new))) {
            throw new AgentException('conflict', \sprintf('A leftover folder "%s" blocks creating folders; remove it first.', $new));
        }

        $this->backend->switchQuery($request, ['act' => 'create', 'pid' => $parent]);
        $dc = $this->agent($dryRun);

        if ($dryRun) {
            self::probe(static fn () => $dc->create());

            return ['path' => $path, 'created' => false, 'public' => $public || $this->isPublic($parent), 'dry_run' => true];
        }

        try {
            $dc->create();
        } catch (RedirectResponseException) {
            // create() legt pid/__new__ an und leitet zur Bearbeitung weiter.
        }

        // Nach der Weiterleitung ist der Message-Bag noch ungeleert.
        if (!is_dir($this->absolute($new)) || Message::hasError()) {
            $this->removeLeftover($new);

            throw new AgentException('denied', 'The folder was not created: '.$this->messages());
        }

        $this->backend->switchQuery($request, ['act' => 'edit', 'id' => $new, 'pid' => null]);
        // protected und syncExclude laufen bei jedem Absenden; immer mit dem gewünschten Wert senden.
        $request->request->replace(['FORM_SUBMIT' => 'tl_files', 'name' => $name, 'protected' => $public ? '1' : '', 'syncExclude' => '']);
        $dc = $this->agent(false);

        try {
            $dc->edit();
        } catch (RedirectResponseException) {
            // Erfolg nur mit $dc->submitted.
        }

        if (!$dc->submitted || !\in_array('name', $dc->processedFields, true)) {
            $this->removeLeftover($new);

            throw new AgentException($dc->fieldErrors ? 'validation' : 'denied', 'The folder was not created.', $dc->fieldErrors ?: ['name' => $this->messages()]);
        }

        $synchronized = Dbafs::shouldBeSynchronized($path);
        $state = [
            'on_disk' => is_dir($this->absolute($path)),
            'leftover' => file_exists($this->absolute($new)),
            'in_tl_files' => $this->rowExists($path),
            // Eigene Prüfung: new Folder() würde einen fehlenden Ordner selbst anlegen.
            'public' => $this->isPublic($path),
        ];

        if (!$state['on_disk'] || $state['leftover'] || ($synchronized && !$state['in_tl_files']) || ($public && !$state['public'])) {
            throw $this->inconsistent('Folder "'.$path.'" was not created as expected.', $state);
        }

        $this->log($operator, \sprintf('created folder "%s"', $path));

        return ($synchronized ? $this->files->detail($path) : ['path' => $path, 'uuid' => null, 'type' => 'folder', 'public' => $state['public']]) + ['created' => true, 'dry_run' => false];
    }

    /**
     * Metadaten je Sprache und Bildausschnitt. metaWizard ersetzt den ganzen Wert; darum wird mit dem gespeicherten
     * meta zusammengeführt und jede Sprache gesendet. Reine Datenbank: in einer Transaktion, Probelauf per Rollback.
     *
     * @param array<string, mixed> $values {"meta": {"de": {"alt": "…"}, "en": null}, "importantPartX": 0.1, …}
     *
     * @return array<string, mixed>
     */
    public function meta(string $ref, array $values, bool $dryRun, string|null $ifMatch, string $operator): array
    {
        $this->backend->assertOperator($operator);

        if ([] === $values) {
            throw new AgentException('invalid_input', 'No values given.');
        }

        foreach (array_keys($values) as $field) {
            if ('meta' !== $field && !\in_array($field, self::IMPORTANT_PART, true)) {
                throw new AgentException('unknown_field', \sprintf('Field "%s" cannot be set with file:meta (meta, %s).', $field, implode(', ', self::IMPORTANT_PART)), [(string) $field => 'unknown']);
            }
        }

        return $this->run($operator, [], function (Request $request) use ($ref, $values, $dryRun, $ifMatch, $operator): array {
            $row = $this->files->find($ref);
            $path = (string) $row['path'];

            // Ordner haben keine Metadaten; ein Absenden ohne protected würde einen öffentlichen Ordner still schützen.
            if ($this->isDirOnDisk($row)) {
                throw new AgentException('invalid_input', \sprintf('"%s" is a folder; only files have metadata.', $path));
            }

            $this->backend->switchQuery($request, ['act' => 'edit', 'id' => $path]);

            $post = ['FORM_SUBMIT' => 'tl_files'];

            foreach (self::IMPORTANT_PART as $field) {
                if (\array_key_exists($field, $values)) {
                    $value = $values[$field];

                    if (null !== $value && !\is_int($value) && !\is_float($value) && !\is_string($value)) {
                        throw new AgentException('invalid_input', \sprintf('Field "%s" takes a number.', $field), [$field => 'number expected']);
                    }

                    $post[$field] = null === $value ? '' : (string) $value;
                }
            }

            TransactionalTables::assert($this->connection, ['tl_files', 'tl_version']);
            $this->connection->beginTransaction();

            try {
                $before = $this->connection->fetchAssociative('SELECT * FROM tl_files WHERE id = ? FOR UPDATE', [$row['id']]);

                if (false === $before || (null !== $ifMatch && $this->fingerprints->of($before) !== $ifMatch)) {
                    throw new AgentException('conflict', \sprintf('File "%s" has changed since it was read (fingerprint mismatch).', $path));
                }

                // Erst unter der Zeilensperre zusammenführen: eine gleichzeitige Änderung anderer Felder bleibt erhalten.
                if (\array_key_exists('meta', $values)) {
                    $post['meta'] = $this->mergeMeta($before['meta'] ?? null, $values['meta']);
                }

                $request->request->replace($post);

                $dc = $this->agent(false);

                try {
                    $dc->edit();
                } catch (RedirectResponseException) {
                    // Erfolg nur mit $dc->submitted.
                }

                if (!$dc->submitted) {
                    throw new AgentException('validation', 'The metadata was not saved.', $dc->fieldErrors ?: ['_file' => $this->messages()]);
                }

                $this->assertProcessed(array_keys($values), $dc);
                $after = $this->connection->fetchAssociative('SELECT * FROM tl_files WHERE id = ?', [$row['id']]) ?: [];

                // Nachprüfung: Sprachen, die der Aufrufer nicht entfernt hat, sind noch da.
                $kept = array_keys(array_filter(StringUtil::deserialize($before['meta'] ?? null, true), static fn ($lang) => \is_array($lang) && [] !== array_filter($lang)));
                $removed = array_keys(array_filter((array) ($values['meta'] ?? []), static fn ($lang) => null === $lang));
                $lost = array_diff($kept, $removed, array_keys(StringUtil::deserialize($after['meta'] ?? null, true)));

                if ([] !== $lost) {
                    throw $this->inconsistent('Metadata of other languages was lost; nothing was saved.', ['lost_languages' => implode(', ', $lost)]);
                }

                $changed = array_values(array_filter(['meta', ...self::IMPORTANT_PART], static fn (string $field): bool => ($before[$field] ?? null) !== ($after[$field] ?? null)));

                if ($dryRun) {
                    $this->connection->rollBack();

                    return ['path' => $path, 'uuid' => StringUtil::binToUuid($row['uuid']), 'changed' => $changed, 'meta' => (object) StringUtil::deserialize($after['meta'] ?? null, true), 'version' => null, 'fingerprint' => $this->fingerprints->of($before), 'dry_run' => true];
                }

                $this->connection->commit();
            } catch (\Throwable $e) {
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }

                throw $e;
            }

            $this->invalidate($this->usages->references($row));
            $this->log($operator, \sprintf('updated metadata of "%s"%s', $path, [] === $changed ? '' : ' ('.implode(', ', $changed).')'));
            $version = $this->connection->fetchOne("SELECT MAX(version) FROM tl_version WHERE fromTable = 'tl_files' AND pid = ?", [$row['id']]);

            return $this->files->detail($path) + ['changed' => $changed, 'version' => $version ? (int) $version : null, 'dry_run' => false];
        });
    }

    /**
     * Verschieben und Umbenennen wie im Backend in zwei Schritten: erst cut (anderer Ordner), dann name. Die UUID bleibt.
     *
     * @return array<string, mixed>
     */
    public function move(string $from, string $to, bool $dryRun, string $operator): array
    {
        $this->backend->assertOperator($operator);
        $target = $this->paths->check($to);

        return $this->run($operator, [], function (Request $request) use ($from, $target, $dryRun, $operator): array {
            $row = $this->files->find($from);
            $source = (string) $row['path'];
            $this->assertSource($source);
            $this->access->assertPath($target);

            $folder = \dirname($target);
            $name = basename($target);
            // Typ von der Platte; ein veralteter Typ in tl_files ließe protected weg (Ordner würde still geschützt).
            $isDir = $this->isDirOnDisk($row);
            $cut = $folder !== \dirname($source);
            $rename = $name !== basename($source);
            $middle = $folder.'/'.basename($source);

            if ($target === $source || $target === $this->paths->uploadPath()) {
                throw new AgentException('invalid_input', \sprintf('Cannot move "%s" to "%s".', $source, $target));
            }

            // Bleibt der Name ohne Beachtung der Groß-/Kleinschreibung gleich, benennt Contao über "<name>__" um und
            // überschreibt dort und am Ziel ungeprüft (Files::rename) – auch nach dem Verschieben in einen anderen Ordner.
            if ($rename && 0 === strcasecmp($name, basename($source))) {
                throw new AgentException('invalid_input', 'Changing only upper/lower case of a name is not supported; rename in two steps via another name.');
            }

            // Dasselbe beim Verschieben zwischen Ordnern, die sich nur in der Schreibweise unterscheiden (files/a → files/A).
            if ($cut && 0 === strcasecmp($folder, \dirname($source))) {
                throw new AgentException('invalid_input', 'Moving between folders that differ only in upper/lower case is not supported.');
            }

            // DC_Folder hält jeden Pfad mit __new__ (ohne Beachtung der Schreibweise) für eine Neuanlage: neue UUID am Ziel.
            if (false !== stripos($source, '__new__') || false !== stripos($target, '__new__')) {
                throw new AgentException('invalid_input', 'Paths containing "__new__" cannot be moved or renamed.');
            }

            // Quelle unter .nosync: Contao legt am Ziel eine neue Zeile mit neuer UUID an, die alte bleibt verwaist.
            if (!Dbafs::shouldBeSynchronized($source)) {
                throw new AgentException('invalid_input', \sprintf('"%s" is excluded from synchronization (.nosync); moving it would give it a new UUID.', $source));
            }

            if (str_starts_with($target, $source.'/')) {
                throw new AgentException('invalid_input', \sprintf('Cannot move "%s" into itself.', $source));
            }

            if (!is_dir($this->absolute($folder))) {
                throw new AgentException('not_found', \sprintf('The target folder "%s" does not exist.', $folder));
            }

            // Auch Namen, die sich nur in der Schreibweise unterscheiden: je nach Dateisystem dasselbe Ziel.
            foreach (array_unique([$target, ...($cut ? [$middle] : [])]) as $check) {
                if (null !== ($taken = $this->similarEntry($check))) {
                    throw new AgentException('conflict', \sprintf('"%s" already exists.', $taken));
                }
            }

            // Zeilen unter einem Ziel oder Zwischenziel (nach cut), das es auf der Platte nicht gibt, sind veraltet;
            // Contao würde sie übernehmen und die Quellzeile samt UUID löschen.
            foreach (array_unique([$target, ...($cut ? [$middle] : [])]) as $check) {
                if (false !== $this->connection->fetchOne('SELECT id FROM tl_files WHERE path = ? OR path LIKE ? LIMIT 1', [$check, addcslashes($check, '%_\\').'/%'])) {
                    throw new AgentException('invalid_input', \sprintf('tl_files still lists "%s" although it does not exist; synchronize the file manager first.', $check));
                }
            }

            // Contao löscht sonst die DBAFS-Zeile samt UUID und Metadaten (Ziel in einem .nosync-Ordner).
            if (!Dbafs::shouldBeSynchronized($target)) {
                throw new AgentException('invalid_input', \sprintf('The target "%s" is excluded from synchronization (.nosync); the file would lose its UUID and metadata.', $target));
            }

            // Contao bildet das Ziel mit str_replace(dirname(Quelle), Zielordner, Quelle).
            if ($cut && str_replace(\dirname($source), $folder, $source) !== $middle) {
                throw new AgentException('invalid_input', \sprintf('"%s" cannot be moved by Contao (its folder name repeats in the path).', $source));
            }

            if ($rename) {
                self::assertName($name);
                self::assertNoActiveSegment($name);

                if (!$isDir && Path::getExtension($name) !== Path::getExtension($source)) {
                    throw new AgentException('invalid_input', 'The file extension cannot be changed.');
                }
            }

            $this->backend->switchQuery($request, $cut ? ['act' => 'cut', 'id' => $source, 'pid' => $folder] : ['act' => 'edit', 'id' => $source]);
            $dc = $this->agent($dryRun);
            $this->assertUuidsSurvive($source, $target);
            $before = $this->subtree($source);

            if ($dryRun) {
                self::probe($cut ? static fn () => $dc->cut($source) : static fn () => $dc->edit());

                return ['from' => $source, 'path' => $target, 'uuid' => StringUtil::binToUuid($row['uuid']), 'moved' => false, 'dry_run' => true];
            }

            $references = $this->usages->references($row);

            if ($cut) {
                // Mit Quelle als Argument leitet cut() nicht weiter; ein vorhandenes Ziel meldet es nur als Nachricht.
                $dc->cut($source);

                if (Message::hasError()) {
                    throw new AgentException('conflict', $this->messages());
                }

                if (file_exists($this->absolute($source)) || !file_exists($this->absolute($middle))) {
                    throw $this->inconsistent('Moving "'.$source.'" did not complete.', $this->moveState($row, $source, $middle));
                }
            }

            if ($rename) {
                $this->rename($request, $middle, $name, $isDir, $cut);
            }

            $state = $this->moveState($row, $source, $target);
            $after = $this->subtree($target);
            // Jeder Nachfahre behält seine UUID (5.7 erkennt Verschiebungen nur über Hash und Name).
            $state['uuids_lost'] = \count(array_diff_assoc($before, $after));

            if ($state['source_on_disk'] || !$state['target_on_disk'] || !$state['uuid_kept'] || $state['rows_left_at_source'] > 0 || $state['uuids_lost'] > 0) {
                throw $this->inconsistent('"'.$source.'" was not moved as expected.', $state);
            }

            $this->invalidate($references);
            $this->log($operator, \sprintf('moved "%s" to "%s"', $source, $target));

            return $this->files->detail($target) + ['from' => $source, 'moved' => true, 'dry_run' => false];
        });
    }

    /**
     * Löschen endgültig wie im Backend (kein Undo). Verweigert, solange die Datei oder ein Nachfahre verwendet wird
     * (ohne --force), auch indirekt über einen Ordner (Galerie, Downloads); Ordner mit Inhalt nur mit --recursive (f4).
     *
     * @return array<string, mixed>
     */
    public function delete(string $ref, bool $force, bool $recursive, bool $dryRun, string $operator): array
    {
        $this->backend->assertOperator($operator);

        return $this->run($operator, [], function (Request $request) use ($ref, $force, $recursive, $dryRun, $operator): array {
            $row = $this->files->find($ref);
            $path = (string) $row['path'];
            $this->assertSource($path);
            $absolute = $this->absolute($path);
            // Mit veraltetem Typ fände die Verwendungsprüfung den Inhalt eines Ordners nicht.
            $this->isDirOnDisk($row);

            if (!file_exists($absolute)) {
                throw new AgentException('not_found', \sprintf('"%s" is in tl_files but not on disk.', $path));
            }

            // Unter .nosync entfernt Contao nur die Datei, nicht die Zeile (dauerhaft inkonsistent).
            if (!Dbafs::shouldBeSynchronized($path)) {
                throw new AgentException('invalid_input', \sprintf('"%s" is excluded from synchronization (.nosync); delete it in the file manager after re-enabling synchronization.', $path));
            }

            // Strenger als Contao (zählt Punktdateien wie .htaccess mit): nur .public und .nosync gelten als leer.
            $content = is_dir($absolute) && [] !== array_diff((array) scandir($absolute), ['.', '..', '.public', '.nosync']);

            if ($content && !$recursive) {
                throw new AgentException('invalid_input', \sprintf('Folder "%s" is not empty; pass --recursive to delete it with its content.', $path));
            }

            // Contaos f4-Prüfung (Finder) übersieht Punktdateien, rrdir() löscht sie trotzdem.
            if ($content && !$this->security->isGranted(ContaoCorePermissions::USER_CAN_DELETE_RECURSIVELY)) {
                throw new AgentException('denied', \sprintf('No permission to delete folder "%s" recursively.', $path));
            }

            $this->backend->switchQuery($request, ['act' => 'delete', 'id' => $path]);
            // Der Konstruktor prüft fop (f3, bei Inhalt f4), bevor die Bridge Verwendungen zählt.
            $dc = $this->agent($dryRun);

            // Verwendet = Verweis auf die Datei oder ihren Inhalt, oder auf einen Ordner, dessen Inhalt das Feld ausliefert
            // (fileTree mit eval.files: Galerie, Downloads, Anhänge). Ordner als Behälter (Filemounts, homeDir,
            // uploadFolder, Theme-Ordner) machen den Inhalt nicht „verwendet“, sonst wäre jede Datei im Mount gesperrt.
            $references = $this->usages->references($row);
            $blocking = array_values(array_filter($references, static function (array $usage): bool {
                $config = $GLOBALS['TL_DCA'][$usage['table']]['fields'][$usage['field']] ?? [];

                return 'direct' === $usage['via'] || 'fileTree' !== ($config['inputType'] ?? null) || true === ($config['eval']['files'] ?? false);
            }));

            if ([] !== $blocking && !$force) {
                $counts = array_count_values(array_column($blocking, 'table'));

                throw new AgentException('conflict', \sprintf('"%s" is used by %d reference(s), directly or through a folder; see agent:file:usages, or pass --force to delete it anyway.', $path, \count($blocking)), array_map(strval(...), $counts));
            }

            $result = ['path' => $path, 'uuid' => StringUtil::binToUuid($row['uuid']), 'type' => $row['type'], 'usages' => \count($blocking)];

            if ($dryRun) {
                self::probe(static fn () => $dc->delete($path));

                return $result + ['deleted' => false, 'dry_run' => true];
            }

            // Mit Pfad als Argument leitet delete() nicht weiter.
            $dc->delete($path);

            if (Message::hasError()) {
                throw new AgentException('validation', $this->messages());
            }

            $state = [
                // Eigene Methode: die Platte ändert sich zwischen Vor- und Nachprüfung (PHPStan hielte file_exists für stabil).
                'on_disk' => $this->onDisk($path),
                'public_link' => is_link($this->absolute($this->webDir().'/'.$path)),
                'rows_left' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_files WHERE path = ? OR path LIKE ?', [$path, addcslashes($path, '%_\\').'/%']),
            ];

            if ($state['on_disk'] || $state['public_link'] || $state['rows_left'] > 0) {
                throw $this->inconsistent('"'.$path.'" was not deleted completely.', $state);
            }

            $this->invalidate($references);
            $this->log($operator, \sprintf('deleted "%s"%s', $path, [] === $blocking ? '' : ' despite '.\count($blocking).' usage(s) (--force)'));

            return $result + ['deleted' => true, 'dry_run' => false];
        });
    }

    /**
     * Upload aus stdin (rohe Bytes) über DC_Folder::move() mit AgentUpload: fop f1, Mount, DBAFS, postUpload-Hooks
     * (Bildkompression, Umbenennen), Ordner-Hash und Protokoll wie im Backend. Strenger als Contao: aktive Inhalte immer
     * gesperrt, Überschreiben nur mit --overwrite (UUID bleibt), Ziel auf der Platte geprüft. Meldungen der Hooks sind
     * Warnungen, kein Fehlschlag.
     *
     * @param resource $stream
     *
     * @return array<string, mixed>
     */
    public function upload(string $folderInput, string $nameInput, $stream, bool $overwrite, bool $dryRun, string $operator): array
    {
        $this->backend->assertOperator($operator);
        $folder = $this->paths->check($folderInput);

        // Nur ein Name, nie ein Pfad: Contao würde / zu - machen, die Bridge lehnt ab.
        if (preg_match('~[/\\\\\x00-\x1f\x7f]~', $nameInput) || str_contains($nameInput, '..')) {
            throw new AgentException('invalid_input', 'The file name must not contain "/", "\\", ".." or control characters.');
        }

        self::assertName($nameInput);

        return $this->run($operator, [], function (Request $request) use ($folder, $nameInput, $stream, $overwrite, $dryRun, $operator): array {
            $this->access->assertPath($folder);

            if (!is_dir($this->absolute($folder))) {
                throw new AgentException('not_found', \sprintf('The folder "%s" does not exist.', $folder));
            }

            // Ohne DBAFS gäbe es keine Zeile, keine UUID und keine Hooks mit Datei-Eintrag.
            if (!Dbafs::shouldBeSynchronized($folder)) {
                throw new AgentException('invalid_input', \sprintf('The folder "%s" is excluded from synchronization (.nosync).', $folder));
            }

            $name = $this->uploadName($nameInput);
            $target = $this->paths->check($folder.'/'.$name);
            $this->assertProperName($target);
            $user = BackendUser::getInstance();
            $uploader = $user->uploader;
            $this->backend->switchQuery($request, ['act' => 'move', 'pid' => $folder, 'id' => null]);
            $request->request->replace(['FORM_SUBMIT' => 'tl_upload']);
            // Erst die Rechte, dann stdin: der Konstruktor prüft fop (f1), move() den Mount.
            $dc = $this->agent(false);
            $source = $this->receive($stream);

            try {
                $sizeBefore = (int) filesize($source);
                $inputHash = hash_file('sha256', $source);
                $before = $this->connection->fetchAssociative('SELECT * FROM tl_files WHERE path = ?', [$target]);

                // Veralteter Typ (tl_files: Ordner, Platte: Datei): Contao 5.7 legte beim Abgleich eine neue UUID an.
                if (false !== $before) {
                    $this->isDirOnDisk($before);
                }

                // Contao 5.7 übernimmt beim Abgleich den alten Hash, wenn die Änderungszeit in derselben Sekunde bleibt;
                // ohne gespeicherte Zeit rechnet es neu (Dbafs: kein Rückfall ohne lastModified). 5.3 rechnet ohnehin neu.
                $stampCleared = !$dryRun && $overwrite && false !== $before;

                if ($stampCleared) {
                    $this->connection->executeStatement('UPDATE tl_files SET lastModified = NULL WHERE id = ?', [$before['id']]);
                }

                AgentUpload::reset();
                AgentUpload::$job = ['folder' => $folder, 'name' => $name, 'source' => $source, 'overwrite' => $overwrite, 'dryRun' => $dryRun];
                $user->uploader = AgentUpload::class;
                $redirected = false;
                $keepBackup = false;

                try {
                    try {
                        // AgentUpload wirft bei jeder Ablehnung.
                        $dc->move();
                    } catch (RedirectResponseException) {
                        $redirected = true;
                    }

                    if ($dryRun) {
                        if (!AgentUpload::$validated) {
                            throw new \LogicException('The dry run did not reach the upload checks.');
                        }

                        Message::reset();

                        return ['path' => $target, 'name' => $name, 'size_before' => $sizeBefore, 'replaces' => AgentUpload::$replaced, 'uploaded' => false, 'dry_run' => true];
                    }

                    $written = AgentUpload::$written;
                    $replaces = AgentUpload::$replaced;

                    if (!$redirected || null === $written) {
                        throw $this->inconsistent('The upload did not complete: '.$this->messages(), ['written' => (string) $written]);
                    }

                    // Ein Hook hat trotz Vorprüfung umbenannt (und dabei womöglich eine vorhandene Datei überschrieben).
                    $path = AgentUpload::$final[0] ?? $written;

                    if ($path !== $written) {
                        throw $this->inconsistent(\sprintf('A postUpload hook moved "%s" to "%s"; a file there may have been overwritten.', $written, $path), ['path' => $path]);
                    }

                    $after = $this->connection->fetchAssociative('SELECT * FROM tl_files WHERE path = ?', [$path]);
                    $state = [
                        'path' => $path,
                        'on_disk' => $this->onDisk($path),
                        'in_tl_files' => false !== $after,
                        'uuid_kept' => false === $before || (false !== $after && $after['uuid'] === $before['uuid']),
                        // Nicht von einem Hook geleert (tiny-compress schreibt bei gescheitertem Download eine leere Datei).
                        'not_empty' => is_file($this->absolute($path)) && filesize($this->absolute($path)) > 0,
                        // tl_files.hash passt zur Platte (sonst lieferte Contao veraltete Bildvarianten und Abgleiche).
                        'hash_current' => false !== $after && is_file($this->absolute($path)) && md5_file($this->absolute($path)) === $after['hash'],
                    ];

                    if (\in_array(false, $state, true)) {
                        throw $this->inconsistent('"'.$target.'" was not uploaded as expected.', $state);
                    }
                } catch (\Throwable $e) {
                    // Die ersetzte Datei ist noch als Sicherung da: zurückspielen samt DBAFS-Zeile.
                    if (null !== ($backup = AgentUpload::$backup)) {
                        $keepBackup = !$this->restore($backup, $target, $before);
                        $note = $keepBackup ? \sprintf(' Restoring the previous file failed; it is kept as "%s".', $backup) : ' The previous file was restored.';

                        throw $e instanceof AgentException ? new AgentException($e->errorCode, $e->getMessage().$note, $e->fields) : new AgentException('inconsistent', $e::class.': '.$e->getMessage().$note);
                    }

                    // Abgelehnt, bevor die Datei ersetzt wurde: die Datei ist unberührt, also auch ihre gespeicherte Änderungszeit.
                    if ($stampCleared) {
                        $this->connection->update('tl_files', ['lastModified' => $before['lastModified']], ['id' => $before['id']]);
                    }

                    throw $e;
                }

                $warnings = $this->warnings($request);
                $hash = hash_file('sha256', $this->absolute($path));

                // Verwender der Datei und ihrer Ordner (Galerie, Downloads über einen Vorfahren): auch eine neue Datei
                // ändert deren Ausgabe.
                $this->invalidate($this->usages->references($after));
                $this->log($operator, \sprintf('%s "%s"', $replaces ? 'uploaded and replaced' : 'uploaded', $path));

                return $this->files->detail($path) + [
                    'size_before' => $sizeBefore,
                    'size_after' => (int) filesize($this->absolute($path)),
                    'sha256' => $hash,
                    'content_changed' => $hash !== $inputHash,
                    'resized' => AgentUpload::$resized,
                    // Spalte der Bildkompression (christianbarkowsky/contao-tiny-compress-images), sonst null.
                    'compressed' => \array_key_exists('compressed', $after) ? (bool) $after['compressed'] : null,
                    'replaces' => $replaces,
                    'warnings' => $warnings,
                    'uploaded' => true,
                    'dry_run' => false,
                ];
            } finally {
                if (null !== AgentUpload::$backup && !($keepBackup ?? false)) {
                    @unlink($this->absolute(AgentUpload::$backup));
                }

                AgentUpload::reset();
                $user->uploader = $uploader;
                @unlink($source);
            }
        });
    }

    /**
     * Spielt die vor dem Ersetzen gesicherte Datei zurück (atomar) und stellt die DBAFS-Zeile wieder her (Hash,
     * Änderungszeit, Kompression); eine Zeile, die es vorher nicht gab, wird entfernt.
     *
     * @param array<string, mixed>|false $before
     *
     * @return bool false = Rückspielen gescheitert, die Sicherung bleibt liegen
     */
    private function restore(string $backup, string $target, array|false $before): bool
    {
        if (!@rename($this->absolute($backup), $this->absolute($target))) {
            $this->logger->error(\sprintf('contao-agent-bridge: upload of "%s" failed and the previous content could not be restored; it is kept as "%s"', $target, $backup));

            return false;
        }

        if (false === $before) {
            $this->connection->executeStatement('DELETE FROM tl_files WHERE path = ?', [$target]);
        } else {
            $this->connection->update('tl_files', array_intersect_key($before, array_flip(['tstamp', 'hash', 'lastModified', 'compressed'])), ['id' => $before['id']]);
        }

        Dbafs::updateFolderHashes(\dirname($target));

        return true;
    }

    /**
     * Name wie FileUpload (sanitizeFileName, isValidFileName), dazu Endung gegen uploadTypes und gesperrte aktive Inhalte.
     */
    private function uploadName(string $input): string
    {
        try {
            $name = StringUtil::sanitizeFileName($input);
        } catch (\InvalidArgumentException) {
            throw new AgentException('invalid_input', \sprintf('Invalid file name "%s".', $input));
        }

        self::assertName($name);

        if (!Validator::isValidFileName($name)) {
            throw new AgentException('invalid_input', \sprintf('Invalid file name "%s".', $name));
        }

        $extension = Path::getExtension($name, true);

        self::assertNoActiveSegment($name);

        if ('' === $extension || !\in_array($extension, StringUtil::trimsplit(',', strtolower((string) Config::get('uploadTypes'))), true)) {
            throw new AgentException('invalid_input', \sprintf('File type ".%s" is not allowed (uploadTypes).', $extension), ['name' => 'file type not allowed']);
        }

        return $name;
    }

    /**
     * Jede Endung im Namen (auch x.php.jpg: manche Server führen sie aus), unabhängig von uploadTypes.
     * Segmente ohne Rand-Leerzeichen (auch Unicode wie NBSP): "x.php .gif" zählt wie "x.php.gif"; php* ganz.
     */
    private static function assertNoActiveSegment(string $name): void
    {
        foreach (\array_slice(explode('.', mb_strtolower($name)), 1) as $part) {
            $part = (string) preg_replace('/^[\s\p{Z}\p{C}]+|[\s\p{Z}\p{C}]+$/u', '', $part);

            if (preg_match('/^(html?|html5|xhtml|shtml|twig|tpl|js|mjs|exe|dmg|swf|phar|pht|phtml?|php.*)$/', $part)) {
                throw new AgentException('invalid_input', \sprintf('Active content (".%s") is not allowed in names written through the bridge (upload or rename).', $part), ['name' => 'blocked extension']);
            }
        }
    }

    /**
     * numero2/contao-proper-filenames benennt im postUpload-Hook um und überschreibt dabei ungeprüft eine vorhandene
     * Datei mit dem neuen Namen. Ist die Erweiterung aktiv und würde ihre Bereinigung (ihre eigene Klasse, mit denselben
     * Argumenten wie im Hook) den Namen ändern, lehnt die Bridge mit dem bereinigten Namen als Vorschlag ab.
     */
    private function assertProperName(string $target): void
    {
        $util = 'numero2\ProperFilenamesBundle\Util\FilenamesUtil';

        if (!Config::get('checkFilenames') || !class_exists($util)) {
            return;
        }

        $info = pathinfo($target);
        $extension = strtolower($info['extension'] ?? '');
        $current = $info['filename'].'.'.$extension;
        $proper = $util::sanitizeFileOrFolderName($info['filename'], $info).'.'.$extension;

        if ($proper !== $current) {
            throw new AgentException('invalid_input', \sprintf('The file name "%s" would be renamed to "%s" by the proper-filenames extension; upload it as "%s".', basename($target), $proper, $proper), ['name' => $proper]);
        }
    }

    /**
     * stdin in eine temporäre Datei, höchstens maxFileSize Byte (wie das Backend; upload_max_filesize gilt nur für
     * HTTP-Uploads).
     *
     * @param resource $stream
     */
    private function receive($stream): string
    {
        if (stream_isatty($stream)) {
            throw new AgentException('invalid_input', 'Expected the file content on stdin.');
        }

        $max = (int) Config::get('maxFileSize');
        $source = (string) tempnam(sys_get_temp_dir(), 'agent-upload-');
        $out = fopen($source, 'w');
        $copied = false === $out ? false : stream_copy_to_stream($stream, $out, $max + 1);

        if (false !== $out) {
            fclose($out);
        }

        if (false === $copied || 0 === $copied || $copied > $max) {
            @unlink($source);

            throw new AgentException('invalid_input', false === $copied ? 'Could not read stdin.' : (0 === $copied ? 'The upload is empty (no bytes on stdin).' : \sprintf('The file is larger than the allowed %d bytes (maxFileSize).', $max)), ['file' => 0 === $copied ? 'empty' : 'too large']);
        }

        return $source;
    }

    /**
     * Meldungen aus dem noch ungeleerten Bag nach der Weiterleitung (Verkleinerung, Kompression, Umbenennen durch
     * Hooks); Bestätigungen ausgenommen.
     *
     * @return list<string>
     */
    private function warnings(Request $request): array
    {
        $warnings = [];

        $session = $request->getSession();

        foreach ($session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag()->all() : [] as $type => $messages) {
            if (!str_starts_with($type, 'contao.') || str_ends_with($type, '.confirm')) {
                continue;
            }

            foreach ((array) $messages as $message) {
                $text = trim(html_entity_decode(strip_tags((string) $message), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                if ('' !== $text) {
                    $warnings[] = $text;
                }
            }
        }

        return $warnings;
    }

    /**
     * Zweiter Schritt von move: Umbenennen über edit/name, bei Ordnern mit dem aktuellen protected und syncExclude
     * (sonst schützt Contao einen öffentlichen Ordner still).
     */
    private function rename(Request $request, string $path, string $name, bool $isDir, bool $afterCut): void
    {
        $this->backend->switchQuery($request, ['act' => 'edit', 'id' => $path, 'pid' => null]);
        $extension = Path::getExtension($path);
        $post = ['FORM_SUBMIT' => 'tl_files', 'name' => $isDir || '' === $extension ? $name : substr($name, 0, -\strlen($extension) - 1)];

        if ($isDir) {
            $post['protected'] = $this->isPublic($path) ? '1' : '';
            $post['syncExclude'] = $this->isUnsynchronized($path) ? '1' : '';
        }

        $request->request->replace($post);
        $dc = $this->agent(false);

        try {
            try {
                $dc->edit();
            } catch (RedirectResponseException) {
                // Erfolg nur mit $dc->submitted.
            }

            if ($dc->renameFailed && $isDir) {
                // Contao hat den öffentlichen Symlink des alten Pfads schon entfernt; aus den .public-Markern neu erzeugen.
                (new Automator())->generateSymlinks();
            }

            if (!$dc->submitted) {
                throw new AgentException('validation', 'The file or folder was not renamed.', $dc->fieldErrors ?: ['name' => $this->messages()]);
            }

            $this->assertProcessed(['name'], $dc);
        } catch (AgentException|AccessDeniedException $e) {
            if (!$afterCut) {
                throw $e;
            }

            // Der erste Schritt ist schon geschehen: Exit 1 mit dem tatsächlichen Pfad.
            throw $this->inconsistent(\sprintf('Moved to "%s", but renaming failed: %s', $path, $e->getMessage()), ['path' => $path]);
        }
    }

    /**
     * Gemeinsamer Rahmen: Backend-Kontext mit Modul- und Rechteprüfung, DCA, Fehler auf Codes abbilden.
     *
     * @param array<string, string> $query
     * @param \Closure(Request): array<string, mixed> $work
     *
     * @return array<string, mixed>
     */
    private function run(string $operator, array $query, \Closure $work): array
    {
        $this->access->enter($operator);
        $request = $this->requestStack->getCurrentRequest() ?? throw new \LogicException('No backend request.');
        $this->backend->switchQuery($request, $query);

        Controller::loadDataContainer('tl_files');
        System::loadLanguageFile('default');
        System::loadLanguageFile('tl_files');

        try {
            return $work($request);
        } catch (AccessDeniedException $e) {
            throw new AgentException('denied', $e->getMessage());
        } catch (UnprocessableEntityHttpException $e) {
            throw new AgentException('invalid_input', $e->getMessage());
        } catch (RetryableException $e) {
            throw new AgentException('conflict', 'Concurrent write, retry the command: '.$e->getMessage());
        }
    }

    private function agent(bool $dryRun): DcFolderAgent
    {
        // Der Konstruktor ruft die onload_callbacks auf, darunter die fop-Prüfung für act.
        $dc = new DcFolderAgent('tl_files');
        $dc->stopBeforeWrite = $dryRun;

        return $dc;
    }

    /**
     * Probelauf: die Methode läuft bis zur letzten Rechteprüfung (nach fop, isValid, isMounted) und hält dort an.
     */
    private static function probe(\Closure $operation): void
    {
        try {
            $operation();
        } catch (DryRunStop) {
            return;
        }

        throw new \LogicException('The dry run did not stop before writing.');
    }

    /**
     * Upload-Ordner und Mount-Wurzeln des Operators sind nie Quelle von Verschieben, Umbenennen oder Löschen.
     */
    private function assertSource(string $path): void
    {
        if ($path === $this->paths->uploadPath() || $this->access->isMountRoot($path)) {
            throw new AgentException('denied', \sprintf('"%s" is a root folder (upload folder or filemount) and cannot be moved, renamed or deleted.', $path));
        }
    }

    /**
     * Wie tl_files::checkFilename und DC_Folder::save: kein führender oder abschließender Punkt, keine Anführungszeichen
     * (Contao entfernt sie still), höchstens 255 Zeichen.
     */
    private static function assertName(string $name): void
    {
        if ('' === $name || false !== stripos($name, '__new__') || str_starts_with($name, '.') || str_ends_with($name, '.') || str_contains($name, '"') || mb_strlen($name) > 255) {
            throw new AgentException('invalid_input', \sprintf('Invalid name "%s": no leading or trailing dot, no quotes, at most 255 characters.', $name));
        }
    }

    /**
     * @param list<string> $fields
     */
    private function assertProcessed(array $fields, DcFolderAgent $dc): void
    {
        $missing = array_values(array_diff($fields, $dc->processedFields));

        if ([] === $missing) {
            return;
        }

        $denied = array_values(array_filter($missing, fn (string $field): bool => DataContainer::isFieldExcluded('tl_files', $field) && !$this->security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_files::'.$field)));

        if ([] !== $denied) {
            throw new AgentException('denied', 'The backend user may not edit these fields: '.implode(', ', $denied), array_fill_keys($denied, 'excluded'));
        }

        throw new AgentException('not_in_palette', 'Fields were not processed (not available for this file type): '.implode(', ', $missing), array_fill_keys($missing, 'not processed'));
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function mergeMeta(mixed $stored, mixed $input): array
    {
        if (!\is_array($input) || ([] !== $input && array_is_list($input))) {
            throw new AgentException('invalid_input', 'Field "meta" takes an object of languages, e.g. {"de": {"alt": "…"}}.', ['meta' => 'object expected']);
        }

        $meta = StringUtil::deserialize($stored, true);
        $fields = array_keys($GLOBALS['TL_DCA']['tl_files']['fields']['meta']['eval']['metaFields'] ?? []);

        foreach ($input as $language => $values) {
            if (!\is_string($language) || !preg_match('/^[a-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $language)) {
                throw new AgentException('invalid_input', \sprintf('"%s" is not a language code.', $language), ['meta' => 'language code expected']);
            }

            // null entfernt die Sprache.
            if (null === $values) {
                unset($meta[$language]);

                continue;
            }

            if (!\is_array($values) || ([] !== $values && array_is_list($values))) {
                throw new AgentException('invalid_input', \sprintf('Metadata of "%s" must be an object of fields.', $language), ['meta' => 'object expected']);
            }

            foreach ($values as $field => $value) {
                if (!\in_array($field, $fields, true)) {
                    throw new AgentException('unknown_field', \sprintf('Metadata field "%s" does not exist (%s).', $field, implode(', ', $fields)), ['meta' => 'unknown field '.$field]);
                }

                if (null !== $value && !\is_string($value)) {
                    throw new AgentException('invalid_input', \sprintf('Metadata field "%s.%s" takes text.', $language, $field), ['meta' => 'text expected']);
                }

                $meta[$language][$field] = (string) $value;
            }
        }

        return array_map(static fn ($fields): array => array_map(strval(...), (array) $fields), $meta);
    }

    /**
     * Cache-Tags aller Verwender wie bei DC_Table: DC_Folder invalidiert nichts, Contao vergibt für tl_files keine Tags.
     *
     * @param list<array{table: string, id: int, field: string, via: string, file: string}> $references
     */
    private function invalidate(array $references): void
    {
        $done = [];

        foreach ($references as $reference) {
            $key = $reference['table'].'.'.$reference['id'];

            if (isset($done[$key])) {
                continue;
            }

            $done[$key] = true;
            Controller::loadDataContainer($reference['table']);
            $row = $this->connection->fetchAssociative('SELECT * FROM '.$this->connection->quoteIdentifier($reference['table']).' WHERE id = ?', [$reference['id']]);

            if (false !== $row) {
                DcAgent::invalidateRecordTags($reference['table'], $row);
            }
        }
    }

    /**
     * @param array<string, mixed> $row Zeile vor dem Verschieben
     *
     * @return array<string, mixed>
     */
    private function moveState(array $row, string $source, string $target): array
    {
        $uuid = $this->connection->fetchOne('SELECT uuid FROM tl_files WHERE path = ?', [$target]);

        return [
            'source_on_disk' => file_exists($this->absolute($source)),
            'target_on_disk' => file_exists($this->absolute($target)),
            'uuid_kept' => $uuid === $row['uuid'],
            'rows_left_at_source' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_files WHERE path = ? OR path LIKE ?', [$source, addcslashes($source, '%_\\').'/%']),
        ];
    }

    /**
     * Contao 5.4+ gleicht beim Verschieben und Umbenennen Quelle und Ziel über dbafs_manager->sync() ab und erkennt
     * eine Verschiebung nur über Hash (bei Gleichstand zusätzlich den Namen); sonst löscht es die Zeile und legt eine
     * neue mit neuer UUID an, Metadaten und Verweise gehen verloren. 5.3 verschiebt die Zeilen nach Pfad
     * (Dbafs::moveResource). Die Bridge verändert vorher nichts, sondern lehnt ab, wenn der Erhalt nicht sicher ist:
     * - tl_files weicht für Quelle oder Ziel von der Platte ab (Contaos eigener computeChangeSet: veraltete Hashes,
     *   verwaiste Zeilen, .nosync-Nachfahren mit Zeile, neue Dateien);
     * - ein Dateiinhalt passt nicht zum gespeicherten Hash (der Abgleich vertraut bei gleicher Änderungszeit dem alten);
     * - gleiche Hash/Name-Paare im Teilbaum.
     */
    private function assertUuidsSurvive(string $source, string $target): void
    {
        if (!(new \ReflectionClass(DC_Folder::class))->hasMethod('syncDbafsAndUpdateModelCache')) {
            return;
        }

        $relative = fn (string $path): string => substr($path, \strlen($this->paths->uploadPath()) + 1);

        $changes = $this->dbafs->computeChangeSet($relative($source), $relative($target));
        $paths = [
            ...array_map(static fn ($item): string => $item->getPath(), $changes->getItemsToCreate()),
            ...array_map(static fn ($item): string => $item->getExistingPath(), $changes->getItemsToUpdate()),
            ...array_map(static fn ($item): string => $item->getPath(), $changes->getItemsToDelete()),
        ];
        // Hash-Aktualisierungen der Elternordner sind harmlos (Contao rechnet sie ohnehin neu); nur Quelle und Ziel zählen.
        $inside = array_filter($paths, static fn (string $path): bool => \in_array($path, [$relative($source), $relative($target)], true) || str_starts_with($path, $relative($source).'/') || str_starts_with($path, $relative($target).'/'));

        if ([] !== $inside) {
            throw new AgentException('invalid_input', \sprintf('tl_files is not in sync with the disk for "%s" or "%s" (changed, missing or excluded entries); Contao would assign new UUIDs. Synchronize the file manager first.', $source, $target));
        }

        $rows = $this->connection->fetchAllAssociative('SELECT path, hash, type FROM tl_files WHERE path = ? OR path LIKE ?', [$source, addcslashes($source, '%_\\').'/%']);
        $groups = [];

        foreach ($rows as $row) {
            if ('file' === $row['type'] && (32 !== \strlen((string) $row['hash']) || md5_file($this->absolute((string) $row['path'])) !== $row['hash'])) {
                throw new AgentException('invalid_input', \sprintf('The content of "%s" differs from tl_files; Contao would assign a new UUID. Synchronize the file manager first.', $row['path']));
            }

            $groups[$row['hash'].'/'.basename((string) $row['path'])][] = $row['path'];
        }

        $ambiguous = array_values(array_filter($groups, static fn (array $paths): bool => \count($paths) > 1));

        if ([] !== $ambiguous) {
            throw new AgentException('invalid_input', \sprintf('"%s" contains identical entries with the same name (%s); Contao would give them new UUIDs. Rename or remove one first.', $source, implode(', ', $ambiguous[0])));
        }
    }

    /**
     * Typ von der Platte; weicht tl_files ab, ist die Zeile veraltet und die Bridge lehnt ab (wie bei .nosync).
     *
     * @param array<string, mixed> $row
     */
    private function isDirOnDisk(array $row): bool
    {
        $absolute = $this->absolute((string) $row['path']);
        $type = is_dir($absolute) ? 'folder' : (is_file($absolute) ? 'file' : null);

        if (null !== $type && $type !== $row['type']) {
            throw new AgentException('invalid_input', \sprintf('tl_files lists "%s" as %s, but it is a %s on disk; synchronize the file manager first.', $row['path'], $row['type'], $type));
        }

        return 'folder' === $type;
    }

    /**
     * Vorhandener Eintrag im Ordner von $path, dessen Name ohne Beachtung der Groß-/Kleinschreibung gleich ist.
     */
    private function similarEntry(string $path): string|null
    {
        $folder = \dirname($path);

        foreach (is_dir($this->absolute($folder)) ? (array) scandir($this->absolute($folder)) : [] as $entry) {
            if (\is_string($entry) && 0 === strcasecmp($entry, basename($path))) {
                return $folder.'/'.$entry;
            }
        }

        return null;
    }

    /**
     * @return array<string, string> Pfad relativ zur Wurzel ('' = Wurzel) => UUID (binär)
     */
    private function subtree(string $root): array
    {
        $map = [];

        foreach ($this->connection->fetchAllAssociative('SELECT path, uuid FROM tl_files WHERE path = ? OR path LIKE ?', [$root, addcslashes($root, '%_\\').'/%']) as $row) {
            $map[substr((string) $row['path'], \strlen($root))] = (string) $row['uuid'];
        }

        return $map;
    }

    /**
     * Wie Folder::isUnprotected(), ohne den Ordner anzulegen: er oder ein Elternordner bis files/ enthält .public.
     */
    private function isPublic(string $path): bool
    {
        for (; str_starts_with($path, $this->paths->uploadPath()); $path = \dirname($path)) {
            if (is_file($this->absolute($path).'/.public')) {
                return true;
            }
        }

        return false;
    }

    private function isUnsynchronized(string $path): bool
    {
        for (; str_starts_with($path, $this->paths->uploadPath()); $path = \dirname($path)) {
            if (file_exists($this->absolute($path).'/.nosync')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Contao lässt bei einem Fehlschlag den leeren Ordner __new__ liegen; er stammt von diesem Aufruf.
     */
    private function removeLeftover(string $new): void
    {
        if (is_dir($this->absolute($new)) && [] === array_diff((array) scandir($this->absolute($new)), ['.', '..'])) {
            rmdir($this->absolute($new));
        }
    }

    private function onDisk(string $path): bool
    {
        return file_exists($this->absolute($path)) || is_link($this->absolute($path));
    }

    private function rowExists(string $path): bool
    {
        return false !== $this->connection->fetchOne('SELECT id FROM tl_files WHERE path = ?', [$path]);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function inconsistent(string $message, array $state): AgentException
    {
        return new AgentException('inconsistent', $message, array_map(static fn ($value): string => \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, $state));
    }

    private function absolute(string $path): string
    {
        return $this->projectDir.'/'.$path;
    }

    private function webDir(): string
    {
        return Path::makeRelative((string) System::getContainer()->getParameter('contao.web_dir'), $this->projectDir);
    }

    private function log(string $operator, string $action): void
    {
        $this->logger->info(\sprintf('contao-agent-bridge: operator "%s" %s', $operator, $action));
    }

    private function messages(): string
    {
        $messages = Message::generateUnwrapped(null, true);

        return trim(html_entity_decode(strip_tags($messages), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: 'unknown reason';
    }
}
