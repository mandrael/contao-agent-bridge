<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\StringUtil;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Schutzregeln für Mitglieder (tl_member) und die Standorte von mandrael/contao-member-directory (tl_member_location).
 * Leitlinie: unsichere Fälle vor jedem Callback ablehnen statt Bundle- oder Contao-Logik nachzubauen
 * (docs/plan-member-directory.md, Abschnitt „Nach der Planprüfung“).
 *
 * - Veröffentlichung nur mit --publish: Felder, die einen Menschen öffentlich machen oder einen Zugang freigeben.
 * - Anträge (tl_member.dirApplication) und ihre Standorte schreibt kein Agent.
 * - Newsletter (Kern-Contao): Newsletter::updateAccount() und der save_callback an disable ändern oder löschen Abos per SQL,
 *   ohne Version und ohne Undo; jede Änderung braucht --force.
 * - Löschen: der ondelete_callback des Bundles löscht files/member-directory/<id>/ ohne Undo; nur mit --force.
 *
 * Aktiv nur, wenn die DCA die Felder des Bundles kennt; der Newsletter-Teil, wenn tl_newsletter_recipients existiert.
 */
class MemberGuard
{
    public const MEMBER = 'tl_member';

    public const LOCATION = 'tl_member_location';

    // Ordner des Bundles (UploadFieldsListener::onDelete(), contao-member-directory src/EventListener/UploadFieldsListener.php:246).
    public const FOLDER = 'files/member-directory/';

    private const DELETE_CALLBACK = 'Mandrael\MemberDirectoryBundle\EventListener\UploadFieldsListener';

    // Felder, die einen Menschen sichtbar machen (MembersHelper::publishedCondition(), Gruppen der Listen) oder einen Zugang freigeben.
    private const PUBLISH_FIELDS = ['dirPublish', 'disable', 'start', 'stop', 'groups', 'dirAccessSetup', 'login'];

    // Werte, die nie veröffentlichen: zurücknehmen geht ohne --publish. Zugleich die Schalter, deren Wert nur in einer
    // eindeutigen Form angenommen wird (flag()): Contao normalisiert Postwerte (Trimmen, Entitäten, Zahlen als Text), eine
    // andere Schreibweise von 1 würde sonst als „zurücknehmen“ geprüft und als '1' gespeichert.
    private const RETRACT = ['dirPublish' => false, 'disable' => true, 'dirAccessSetup' => false, 'login' => false];

    private const MAX_FOLDER_ENTRIES = 1000;

    private bool|null $newsletter = null;

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * Bundle installiert (DCA von tl_member geladen bzw. Standort-Tabelle vorhanden).
     */
    public function directory(string $table): bool
    {
        return match ($table) {
            self::MEMBER => isset($GLOBALS['TL_DCA'][self::MEMBER]['fields']['dirPublish']),
            self::LOCATION => isset($GLOBALS['TL_DCA'][self::LOCATION]),
            default => false,
        };
    }

    /**
     * create, update, visibility: Veröffentlichungsfelder nur mit --publish; Standorte von Anträgen gesperrt.
     *
     * @param array<string, mixed>|null $before null beim Anlegen
     * @param array<string, mixed>      $values
     */
    public function assertWrite(string $table, array|null $before, array $values, bool $publish, int $parentId = 0): void
    {
        if (!$this->directory($table)) {
            return;
        }

        if (self::LOCATION === $table) {
            $this->assertNotApplication([(int) ($before['pid'] ?? $parentId)]);
        }

        if ($publish) {
            return;
        }

        $fields = [];

        if (self::MEMBER === $table) {
            foreach (array_intersect(self::PUBLISH_FIELDS, array_keys($values)) as $field) {
                $values[$field] = $this->normalized($field, $values[$field]);

                if (!$this->retracts($field, $values[$field]) && $this->differs($field, $before[$field] ?? null, $values[$field])) {
                    $fields[] = $field;
                }
            }
        } else {
            if (\array_key_exists('published', $values)) {
                $values['published'] = self::flag('published', $values['published']);
            }
        }

        if (self::LOCATION === $table && (null === $before ? !\array_key_exists('published', $values) || $values['published'] : \array_key_exists('published', $values) && $values['published'] && !self::truthy($before['published'] ?? null))) {
            // Die Spalte published hat den Standard '1': ein neuer Standort ohne Angabe ist sofort öffentlich.
            $fields[] = 'published';
        }

        if ([] !== $fields) {
            throw new AgentException('invalid_input', \sprintf('Writing %s of %s may publish a person or grant access; pass --publish only if a human explicitly asked for it (use --dry-run --publish first). Retracting needs no option.', implode(', ', $fields), $table), array_fill_keys($fields, 'needs --publish'));
        }
    }

    /**
     * Standort in ein anderes Mitglied verschieben: veröffentlicht ihn dort; Anträge gesperrt.
     *
     * @param array<string, mixed> $before
     */
    public function assertMove(string $table, array $before, int $parentId, bool $publish): void
    {
        if (self::LOCATION !== $table || !$this->directory($table)) {
            return;
        }

        $this->assertNotApplication([(int) $before['pid'], $parentId]);

        if (!$publish && $parentId !== (int) $before['pid']) {
            throw new AgentException('invalid_input', 'Moving a location to another member publishes it there; pass --publish only if a human explicitly asked for it.', ['pid' => 'needs --publish']);
        }
    }

    /**
     * agent:undo: stellt veröffentlichte Mitglieder oder Standorte wieder her; Standorte von Anträgen gesperrt.
     *
     * @param array<string, list<array<string, mixed>>> $data
     */
    public function assertUndo(array $data, bool $publish): void
    {
        if (!isset($data[self::MEMBER]) && !isset($data[self::LOCATION])) {
            return;
        }

        $members = array_column($data[self::MEMBER] ?? [], null, 'id');
        $published = [];

        // Ohne --publish nur ganz zurückgenommene Mitglieder (nicht veröffentlicht, kein Zugang, Konto gesperrt); dann
        // wirken start, stop und groups nicht. Fehlende Spalten zählen nicht als zurückgenommen.
        foreach ($data[self::MEMBER] ?? [] as $row) {
            foreach (self::RETRACT as $field => $retracted) {
                if (!\array_key_exists($field, $row) || self::truthy($row[$field]) !== $retracted) {
                    $published[] = self::MEMBER.'.'.$row['id'];

                    break;
                }
            }
        }

        foreach ($data[self::LOCATION] ?? [] as $row) {
            // Eltern im selben Undo-Eintrag sind keine Anträge mehr, wenn sie dort ohne Antragsstatus stehen.
            if (!isset($members[$row['pid']])) {
                $this->assertNotApplication([(int) $row['pid']]);
            } elseif ('' !== (string) ($members[$row['pid']]['dirApplication'] ?? '')) {
                throw new AgentException('denied', 'Locations of a directory application cannot be written by agents; decide the application in the backend.');
            }

            // Fehlt der Schlüssel (Undo-Eintrag aus der Zeit vor der Spalte), gilt der Spaltenstandard '1': veröffentlicht.
            if (!\array_key_exists('published', $row) || self::truthy($row['published'])) {
                $published[] = self::LOCATION.'.'.$row['id'];
            }
        }

        if (!$publish && [] !== $published) {
            throw new AgentException('invalid_input', \sprintf('Restoring %s brings back directory entries or members that are published or can log in (only fully retracted members need no option: dirPublish, dirAccessSetup and login off, disable on); pass --publish only if a human explicitly asked for it.', implode(', ', $published)), array_fill_keys($published, 'needs --publish'));
        }
    }

    /**
     * agent:version:restore: wie assertWrite() mit den Werten der Version.
     *
     * @param array<string, mixed> $before
     */
    public function assertVersion(string $table, array $before, int $version, bool $publish): void
    {
        if (!$this->directory($table)) {
            return;
        }

        $data = StringUtil::deserialize($this->connection->fetchOne('SELECT data FROM tl_version WHERE fromTable = ? AND pid = ? AND version = ?', [$table, $before['id'], $version]), true);
        $fields = self::MEMBER === $table ? self::PUBLISH_FIELDS : ['published'];

        // Den Antragsstatus ändert nur das Bundle (Freigabe, Ablehnung), auch nicht über eine alte Version.
        if (self::MEMBER === $table && \array_key_exists('dirApplication', $data) && (string) $data['dirApplication'] !== (string) ($before['dirApplication'] ?? '')) {
            throw new AgentException('denied', 'This version has another directory application status; restoring it would change the application, which only the backend decides.');
        }

        // Was die Version nicht ändert, zählt nicht; Werte der Datenbankform wie der gespeicherte Stand.
        $this->assertWrite($table, $before, array_filter(array_intersect_key($data, array_flip($fields)), static fn ($value, $field) => (string) $value !== (string) ($before[$field] ?? ''), ARRAY_FILTER_USE_BOTH), $publish);
    }

    /**
     * Abos zur alten und neuen Adresse, unter Sperre (keine neue Zeile bis zum Ende der Transaktion).
     *
     * @param array<string, mixed> $before Zeile unter Sperre in derselben Transaktion
     * @param array<string, mixed> $values
     *
     * @return array{emails: list<string>, rows: array<int, array{email: string, active: int}>}|null null ohne Newsletter-Bundle oder für andere Tabellen
     */
    public function newsletterSnapshot(string $table, array $before, array $values): array|null
    {
        if (self::MEMBER !== $table || !$this->hasNewsletter()) {
            return null;
        }

        $emails = array_values(array_unique(array_filter([(string) ($before['email'] ?? ''), \is_scalar($values['email'] ?? null) ? trim((string) $values['email']) : ''])));

        return ['emails' => $emails, 'rows' => $this->recipients($emails, true)];
    }

    /**
     * Unterschied seit newsletterSnapshot(); ohne --force Ablehnung (die Transaktion rollt zurück).
     *
     * Gesucht wird wieder über die Adressen, damit auch neu angelegte Abos (Newsletter::synchronize()) zählen.
     *
     * @param array{emails: list<string>, rows: array<int, array{email: string, active: int}>}|null $snapshot
     *
     * @return array<string, int> Anzahlen je Art (created, deleted, rewritten, activated, deactivated), leer = keine Änderung
     */
    public function newsletterChanges(array|null $snapshot, bool $force): array
    {
        if (null === $snapshot || [] === $snapshot['emails']) {
            return [];
        }

        $before = $snapshot['rows'];
        $now = $this->recipients($snapshot['emails'], false) + $this->recipientsById(array_keys($before));
        $changes = [];

        foreach ($before + $now as $id => $row) {
            $old = $before[$id] ?? null;
            $new = $now[$id] ?? null;
            $kind = match (true) {
                null === $old => 'created',
                null === $new => 'deleted',
                0 !== strcasecmp($new['email'], $old['email']) => 'rewritten',
                $new['active'] !== $old['active'] => 1 === $new['active'] ? 'activated' : 'deactivated',
                default => null,
            };

            if (null !== $kind) {
                $changes[$kind] = ($changes[$kind] ?? 0) + 1;
            }
        }

        if ([] !== $changes && !$force) {
            throw new AgentException('conflict', 'Saving this member would change newsletter subscriptions by SQL, without version or undo (Contao newsletter bundle: e-mail change or account status); pass --force only if a human explicitly accepts it.', array_map(strval(...), $changes));
        }

        return $changes;
    }

    /**
     * @param list<string> $emails
     *
     * @return array<int, array{email: string, active: int}>
     */
    private function recipients(array $emails, bool $lock): array
    {
        if ([] === $emails) {
            return [];
        }

        return $this->rows($this->connection->fetchAllAssociative('SELECT id, email, active FROM tl_newsletter_recipients WHERE email IN (?) ORDER BY id'.($lock ? ' FOR UPDATE' : ''), [$emails], [ArrayParameterType::STRING]));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array{email: string, active: int}>
     */
    private function recipientsById(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->rows($this->connection->fetchAllAssociative('SELECT id, email, active FROM tl_newsletter_recipients WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]));
    }

    /**
     * active als Zahl: die Spalte ist je nach Version tinyint oder char ('', '0', '1').
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array{email: string, active: int}>
     */
    private function rows(array $rows): array
    {
        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row['id']] = ['email' => (string) $row['email'], 'active' => (int) $row['active']];
        }

        return $result;
    }

    /**
     * Dateien und Bytes eines Ordners jetzt (null = Ordner fehlt); nach einem Fehler beim Löschen zum Vergleich.
     *
     * @return array{files: int, bytes: int}|null
     */
    public function folderState(string $folder): array|null
    {
        $path = $this->projectDir.'/'.$folder;

        return is_dir($path) ? $this->measure($path, $folder) : null;
    }

    /**
     * Was beim Löschen eines Mitglieds ohne Undo verloren geht. Ordner nicht vollständig ermittelbar → Exit 2, auch mit --force.
     *
     * @param array<string, mixed> $row
     *
     * @return array{files_lost: array{folder: string, files: int, bytes: int}|null, newsletter_lost: int}
     */
    public function deletionLoss(array $row): array
    {
        $files = null;

        if ($this->deletesFolder()) {
            $folder = self::FOLDER.(int) $row['id'];
            $path = $this->projectDir.'/'.$folder;

            if (is_link($path)) {
                throw new AgentException('invalid_input', \sprintf('"%s" is a symbolic link; deleting this member would delete its target. Delete it in the backend.', $folder));
            }

            // Bedingung des Bundles: is_dir(), auch leer oder nur mit .public.
            if (is_dir($path)) {
                $files = ['folder' => $folder] + $this->measure($path, $folder);
            }
        }

        $email = (string) ($row['email'] ?? '');
        $newsletter = '' !== $email && $this->hasNewsletter() ? (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_newsletter_recipients WHERE email = ? FOR UPDATE', [$email]) : 0;

        return ['files_lost' => $files, 'newsletter_lost' => $newsletter];
    }

    /**
     * Löscht der ondelete_callback des Bundles den Mitgliedsordner?
     */
    public function deletesFolder(): bool
    {
        foreach ($GLOBALS['TL_DCA'][self::MEMBER]['config']['ondelete_callback'] ?? [] as $callback) {
            if (\is_array($callback) && self::DELETE_CALLBACK === ltrim((string) ($callback[0] ?? ''), '\\')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<int> $ids
     */
    private function assertNotApplication(array $ids): void
    {
        $ids = array_values(array_filter(array_unique($ids)));

        if ([] !== $ids && 0 < (int) $this->connection->fetchOne("SELECT COUNT(*) FROM tl_member WHERE id IN (?) AND dirApplication != ''", [$ids], [ArrayParameterType::INTEGER])) {
            throw new AgentException('denied', 'Locations of a directory application cannot be written by agents; decide the application in the backend.');
        }
    }

    /**
     * @return array{files: int, bytes: int}
     */
    private function measure(string $path, string $folder): array
    {
        $files = 0;
        $bytes = 0;
        $entries = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);

            foreach ($iterator as $item) {
                /** @var \SplFileInfo $item */
                if (++$entries > self::MAX_FOLDER_ENTRIES) {
                    throw new AgentException('invalid_input', \sprintf('"%s" has more than %d entries; delete this member in the backend.', $folder, self::MAX_FOLDER_ENTRIES));
                }

                if ($item->isLink() || (!$item->isDir() && !$item->isFile()) || !$item->isReadable()) {
                    throw new AgentException('invalid_input', \sprintf('"%s" contains an entry that cannot be checked (%s); delete this member in the backend.', $folder, $iterator->getSubPathname()));
                }

                if ($item->isFile()) {
                    ++$files;
                    $bytes += $item->getSize();
                }
            }
        } catch (\UnexpectedValueException $e) {
            throw new AgentException('invalid_input', \sprintf('"%s" cannot be read completely; delete this member in the backend.', $folder));
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    private function hasNewsletter(): bool
    {
        return $this->newsletter ??= $this->connection->createSchemaManager()->tablesExist(['tl_newsletter_recipients']);
    }

    /**
     * Wert eines gesperrten Felds in der Form, die Contao speichern würde; mehrdeutige Schreibweisen → Exit 2.
     */
    private function normalized(string $field, mixed $value): mixed
    {
        if (\array_key_exists($field, self::RETRACT)) {
            return self::flag($field, $value);
        }

        if ('groups' === $field) {
            foreach (\is_array($value) ? $value : StringUtil::deserialize($value, true) as $id) {
                if (!\is_int($id) && !(\is_string($id) && ctype_digit($id))) {
                    throw new AgentException('invalid_input', 'Field "groups" expects a list of group IDs (numbers).', ['groups' => 'ids only']);
                }
            }
        }

        return $value;
    }

    /**
     * Schalter nur als true/false, 1/0, '1'/'0'/'' oder null; alles andere (1.0, " 1", "&#49;") wäre mehrdeutig.
     */
    private static function flag(string $field, mixed $value): bool
    {
        if (!\in_array($value, [true, false, 1, 0, '1', '0', '', null], true)) {
            throw new AgentException('invalid_input', \sprintf('Field "%s" expects true or false.', $field), [$field => 'true or false']);
        }

        return \in_array($value, [true, 1, '1'], true);
    }

    private function retracts(string $field, mixed $value): bool
    {
        return \array_key_exists($field, self::RETRACT) && self::truthy($value) === self::RETRACT[$field];
    }

    private function differs(string $field, mixed $stored, mixed $value): bool
    {
        if (\array_key_exists($field, self::RETRACT)) {
            return self::truthy($stored) !== self::truthy($value);
        }

        if ('groups' === $field) {
            $ids = static fn (mixed $v): array => array_values(array_unique(array_map('intval', \is_array($v) ? $v : StringUtil::deserialize($v, true))));
            [$a, $b] = [$ids($stored), $ids($value)];
            sort($a);
            sort($b);

            return $a !== $b;
        }

        return (string) ($stored ?? '') !== (string) ($value ?? '');
    }

    private static function truthy(mixed $value): bool
    {
        return \in_array($value, [true, 1, '1'], true);
    }
}
