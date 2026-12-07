<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\BackendUser;
use Contao\Config;
use Contao\Controller;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\DataContainer\VirtualFieldsHandler;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\CreateAction;
use Contao\CoreBundle\Security\DataContainer\DeleteAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\Database;
use Contao\DcaExtractor;
use Contao\DataContainer;
use Contao\Date;
use Contao\DC_Table;
use Contao\Message;
use Contao\StringUtil;
use Contao\System;
use Contao\Widget;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Backend\BackendContext;
use Mandrael\ContaoAgentBridgeBundle\Backend\DcAgent;
use Mandrael\ContaoAgentBridgeBundle\Backend\DryRunStop;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Schreibt Datensätze über den Speicherweg des Backends (DC_Table): Widgets, save_callback, onsubmit_callback,
 * Versionen, Protokoll und Cache-Tags laufen wie bei einer Bearbeitung im Backend. Jede Aktion läuft in einer
 * Transaktion; bei Fehlern bleibt nichts gespeichert.
 */
class RecordWriter
{
    // Dateiauswahl für agent_bridge.hidden_file_fields: genau eine Datei, als binäre UUID (5.7: binary false hieße UUID-Text).
    private const HIDDEN_FILE_EVAL = ['fieldType' => 'radio', 'filesOnly' => true, 'multiple' => false, 'binary' => true];

    // Struktur ändert sich nur über create/move, nie über update.
    private const BLOCKED_FIELDS = ['id', 'pid', 'ptable', 'sorting', 'tstamp'];

    // Baum- und Auswahl-Widgets erwarten mehrere Werte kommagetrennt, nicht als Array; ebenso Picker von Erweiterungen,
    // die wie diese eval.fieldType tragen (z. B. nodePicker aus terminal42/contao-node); cfgTags (codefog/tags-bundle) liest
    // einen Komma-String (explode), ein Array wäre ein TypeError.
    public const LIST_AS_STRING_WIDGETS = ['fileTree', 'pageTree', 'picker', 'cfgTags'];

    // Lesbar, aber für Agenten nie schreibbar (auch nicht über undo), mit Grund: Gateways tragen die Transport-Einstellungen
    // jeder Mail; Einsendungen (terminal42/contao-leads) sind Personendaten, ihr Export bleibt im Backend (strenger als dort).
    public const READ_ONLY_TABLES = [
        'tl_nc_gateway' => 'transport settings of every mail',
        'tl_lead' => 'form submissions are personal data',
        'tl_lead_data' => 'form submissions are personal data',
        'tl_lead_export' => 'exports of form submissions run in the backend',
        'tl_newsletter_recipients' => 'subscribers are personal data and a subscription created by an agent would bypass the double opt-in',
        'tl_job' => 'background jobs are written by Contao itself',
    ];

    // Speichern löst Mails an Dritte aus (Kommentar freigeben oder beantworten benachrichtigt die Abonnenten): ohne --force
    // Konflikt vor dem Versand, im Probelauf mit Anzahl.
    private const MAIL_TABLES = ['tl_comments'];

    // Ohne Eingabefeld (Widgets schreiben sie nie) und auch durch version:restore nicht zu ändern: Versandstatus eines
    // Newsletters (sent, date), Benachrichtigungsmarken eines Kommentars (notified, notifiedReply), 2FA-Schalter eines Mitglieds.
    // Passwörter, 2FA-Daten und Felder auf token gelten immer als solche (restoreVersion()).
    private const STATE_FIELDS = ['tl_newsletter' => ['sent', 'date'], 'tl_comments' => ['notified', 'notifiedReply'], 'tl_member' => ['useTwoFactor']];

    // terminal42/contao-leads: PurgeCron löscht täglich Einsendungen (und mit leadPurgeUploads deren Dateien) aller Formulare
    // mit leadEnabled, leadMain=0 und leadPeriod; jede Änderung daran nur mit --force.
    private const LEAD_PURGE_FIELDS = ['leadEnabled', 'leadMain', 'leadPeriod', 'leadPurgeUploads'];

    /** @var list<string> Felder, die als leeres JSON-Objekt ({}) kamen (withoutEmptyObjects()) */
    private array $emptyObjects = [];

    /** @var list<string> Tabellen mit wirksamer Änderung; MaplibreCache invalidiert erst nach dem Commit (inBackend()). */
    private array $written = [];

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly BackendContext $backend,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly RecordReader $reader,
        private readonly FileReader $files,
        private readonly NotificationUsages $notifications,
        private readonly CustomElementData $customElements,
        private readonly MemberGuard $members,
        private readonly AutolinkGuard $autolink,
        private readonly MemberEmailGuard $memberEmail,
        private readonly MaplibreCache $maps,
        private readonly MailCounter $mails,
        /** @var array<string, list<string>> Tabelle => Felder (agent_bridge.hidden_file_fields) */
        private readonly array $hiddenFileFields = [],
    ) {
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    public function update(string $table, int $id, array $values, string $operator, bool $dryRun = false, string|null $ifMatch = null, bool $publish = false, bool $force = false): array
    {
        $values = $this->withoutEmptyObjects($values);
        $before = $this->prepare($operator, $table, $id);

        if ([] === $values) {
            throw new AgentException('invalid_input', 'No values given.');
        }

        return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'edit', 'id' => $id], function (Request $request) use ($table, $id, $values, $dryRun, $operator, $before, $ifMatch, $publish, $force): array {
            $this->assertForceApplies($table, $force);
            $this->assertFingerprint($table, $id, $ifMatch);
            $before = $this->lockedBefore($table, $id, $before);

            return $this->edit($request, $table, $id, $values, $before, $operator, $dryRun, false, $publish, $force);
        });
    }

    /**
     * Sichtbarkeit über das Umschaltfeld der Tabelle (z. B. tl_content.invisible, tl_news.published), als normale Bearbeitung.
     *
     * @return array<string, mixed>
     */
    public function setVisibility(string $table, int $id, bool $visible, string $operator, bool $dryRun = false, string|null $ifMatch = null, bool $publish = false, bool $force = false): array
    {
        $before = $this->prepare($operator, $table, $id);

        return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'edit', 'id' => $id], function (Request $request) use ($table, $id, $visible, $dryRun, $operator, $before, $ifMatch, $publish, $force): array {
            $this->assertForceApplies($table, $force);
            $this->assertFingerprint($table, $id, $ifMatch);
            $before = $this->lockedBefore($table, $id, $before);

            $field = $this->toggleField($table);
            $value = ($GLOBALS['TL_DCA'][$table]['fields'][$field]['reverseToggle'] ?? false) ? !$visible : $visible;

            return $this->edit($request, $table, $id, [$field => $value], $before, $operator, $dryRun, false, $publish, $force);
        });
    }

    /**
     * Legt einen Datensatz an der gewünschten Stelle an und speichert ihn sofort wie im Backend (create, dann edit),
     * sonst bliebe er mit tstamp=0 ein unsichtbarer Entwurf ohne Version.
     *
     * @param array<string, mixed>                    $values
     * @param array{into?: int, after?: int, before?: int} $position
     *
     * @return array<string, mixed>
     */
    public function create(string $table, array $values, array $position, string|null $ptable, string $operator, bool $dryRun = false, bool $publish = false, bool $force = false): array
    {
        $values = $this->withoutEmptyObjects($values);
        $this->backend->assertOperator($operator);
        $this->reader->assertTable($table);
        $this->assertWritable($table);
        // Vor INSERT und oncreate_callback (auch im Probelauf): kein verbrauchter AUTO_INCREMENT, keine Wirkung nach außen.
        // RSCE-Konfigurationen findet RSCE erst nach der Initialisierung (Template-Loader).
        $this->framework->initialize();

        if (null !== $type = $this->assertCustomElementWrite($values, [], true)) {
            // RSCE liest den Typ ungetrimmt aus dem POST; so, wie Contao ihn speichern würde.
            $values['type'] = $type;
        }
        [$mode, $pid, $ptable, $parentId] = $this->resolvePosition($table, $position, $ptable);

        $query = array_filter(['act' => 'create', 'mode' => $mode, 'pid' => $pid], static fn ($value) => null !== $value);

        return $this->inBackend($operator, $table, $ptable, $parentId, $query, function (Request $request) use ($table, $values, $dryRun, $operator, $ptable, $position, $mode, $parentId, $publish, $force): array {
            // Früh (DCA ist geladen); nach den onload_callbacks noch einmal, vor INSERT und oncreate_callback.
            $this->assertWritableFields($table, $values);
            $this->assertForceApplies($table, $force);
            $this->assertLeadCreate($table, $values, $force);
            // Vor INSERT und oncreate_callback: Veröffentlichung nur mit --publish, keine Standorte an Anträgen.
            $this->members->assertWrite($table, null, $values, $publish, $parentId);

            // Das Backend lädt die DCA für das Bearbeiten neu (zweiter Request). onload_callbacks des Anlegens, die die
            // DCA ohne Datensatz-ID umbauen (z. B. tl_faq ohne Metafelder), dürfen die Bearbeitung nicht prägen.
            // ponytail: Kopie nur dieser Tabelle; per PHP-Referenz geteilte Felder anderer Tabellen bleiben verändert
            // (kein Vanilla-Fall bekannt). Ausweg wäre ein zweiter Prozess für die Bearbeitung.
            $dca = $GLOBALS['TL_DCA'][$table];

            $dc = new DcAgent($table);
            // Der Konstruktor hat die onload_callbacks ausgeführt; sie können ein Feld zu einem nicht unterstützten Widget machen.
            $this->assertWritableFields($table, $values);

            // Dateien schon vor INSERT und oncreate_callback gegen die Filemounts (edit() prüft dieselben Werte danach erneut).
            foreach ($values as $field => $value) {
                $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? [];

                if ('fileTree' === ($config['inputType'] ?? null)) {
                    $this->files->fileTreeValue((string) $field, $value, (bool) ($config['eval']['multiple'] ?? false), true);
                }
            }

            $this->assertParentTable($dc, $ptable);
            $this->assertRootAllowed($dc, $table, $position, $mode, $parentId);

            try {
                $dc->create($this->selectorValues($table, $values));
            } catch (RedirectResponseException) {
                // create() leitet immer weiter, auch nach erfolgreichem INSERT.
            }

            // Die neue ID merkt sich das Backend in der Session (new_records), wie für den Rücksprung im Formular.
            $bag = $request->getSession()->getBag('contao_backend');
            $newRecords = $bag instanceof AttributeBagInterface ? (array) $bag->get('new_records') : [];
            $ids = (array) ($newRecords[$table] ?? []);
            $id = (int) end($ids);

            if ($id < 1) {
                throw new AgentException('denied', 'The record was not created (table closed or creation refused).');
            }

            $GLOBALS['TL_DCA'][$table] = $dca;
            $this->backend->switchQuery($request, ['act' => 'edit', 'id' => $id, 'mode' => null, 'pid' => null]);

            try {
                $result = $this->edit($request, $table, $id, $values, $this->fetchRow($table, $id), $operator, $dryRun, true, $publish, $force);
            } catch (DryRunRollback $e) {
                // Nach dem Rollback gibt es die vergebene ID nicht; sie darf nicht weiterverwendet werden.
                throw new DryRunRollback(['created' => false, 'id' => null, 'fingerprint' => null] + $e->result);
            }

            return ['created' => true] + $result;
        });
    }

    /**
     * @param array{into?: int, after?: int, before?: int} $position
     *
     * @return array<string, mixed>
     */
    public function move(string $table, int $id, array $position, string|null $ptable, string $operator, string|null $ifMatch = null, bool $publish = false): array
    {
        $before = $this->prepare($operator, $table, $id);

        if (1 !== \count($position)) {
            throw new AgentException('invalid_input', 'Exactly one of --into, --after or --before is required.');
        }

        [$mode, $pid, $ptable, $parentId] = $this->resolvePosition($table, $position, $ptable ?? ($before['ptable'] ?? null));

        // Verschieben in sich selbst oder in eigene Kinder lehnt cut() selbst ab (Zirkelbezug, invalid_input).
        if (($position['after'] ?? $position['before'] ?? null) === $id) {
            throw new AgentException('invalid_input', 'A record cannot be moved relative to itself.');
        }

        return $this->inBackend($operator, $table, $ptable, $parentId, ['act' => 'cut', 'id' => $id, 'mode' => $mode, 'pid' => $pid], function () use ($table, $id, $operator, $before, $ifMatch, $ptable, $position, $mode, $parentId, $publish): array {
            $this->assertFingerprint($table, $id, $ifMatch);
            $before = $this->lockedBefore($table, $id, $before);
            $this->members->assertMove($table, $before, $parentId, $publish);

            $dc = new DcAgent($table);
            $this->assertParentTable($dc, $ptable);
            $this->assertRootAllowed($dc, $table, $position, $mode, $parentId);

            // cut() kehrt ohne Leserecht still zurück; die Prüfung vorab macht daraus eine Verweigerung.
            $dc->getCurrentRecord();
            $dc->cut(true);

            // cut() invalidiert keine Cache-Tags; die Seite zeigt sonst die alte Reihenfolge.
            $dc->invalidateCacheTags();

            $after = $this->fetchRow($table, $id);
            $changed = $this->changedFields($table, $before, $after);
            $this->wrote($table, $changed);
            $this->log($operator, 'moved', $table, $id, $changed);

            return $this->result($table, $id, $changed, $after, $before, false);
        });
    }

    /**
     * Löschen wie im Backend: Kinder mit, Wiederherstellung über tl_undo. `cascade` nennt je Tabelle die Zahl der
     * mitgelöschten Zeilen (ohne den Datensatz selbst). Mit $dryRun läuft delete() samt Kaskade und wird zurückgerollt.
     * Löschschutz: eine verwendete Benachrichtigung (Formular, Modul, Termin …) nur mit $force (auch im Probelauf geprüft).
     * Ebenso ein Mitglied, wenn ohne Undo etwas verloren ginge: der Ordner files/member-directory/<id>/ (ondelete_callback
     * von contao-member-directory) oder Newsletter-Abos seiner Adresse (Newsletter::updateAccount() bei act=delete).
     * Probelauf ohne $force: Konflikt mit Anzahlen; mit $force: voller Bericht, nichts geändert.
     *
     * @return array<string, mixed>
     */
    public function delete(string $table, int $id, string $operator, string|null $ifMatch = null, bool $dryRun = false, bool $force = false): array
    {
        $before = $this->prepare($operator, $table, $id);
        $guarded = NotificationUsages::TABLE === $table;

        if ($force && !$guarded && MemberGuard::MEMBER !== $table) {
            throw new AgentException('invalid_input', \sprintf('Option --force only applies to tables with delete protection (%s, %s).', NotificationUsages::TABLE, MemberGuard::MEMBER));
        }

        // Verschwindet der Ordner ganz oder teilweise, und danach scheitert etwas, rollt die Datenbank zurück, die Dateien
        // bleiben weg. $folder = Stand vor dem Löschen (Ordner, Dateien, Bytes).
        $folder = null;

        try {
            return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'delete', 'id' => $id], function () use ($table, $id, $operator, $ifMatch, $dryRun, $force, $guarded, &$folder): array {
                return $this->deleteInBackend($table, $id, $operator, $ifMatch, $dryRun, $force, $guarded, $folder);
            });
        } catch (\Throwable $e) {
            if (null !== $folder && !$dryRun) {
                try {
                    $now = $this->members->folderState($folder['folder']);
                } catch (AgentException) {
                    $now = ['files' => -1, 'bytes' => -1]; // nicht mehr vollständig lesbar: als verändert werten
                }

                if (null === $now || $now['files'] !== $folder['files'] || $now['bytes'] !== $folder['bytes']) {
                    throw new AgentException('inconsistent', \sprintf('Files of the member folder %s were deleted, then the deletion failed and the database was rolled back: those files are lost, the record remains. Do not retry; tell a human. Cause: %s', $folder['folder'], $e->getMessage()), ['folder' => $folder['folder'], 'files_before' => (string) $folder['files'], 'files_after' => (string) ($now['files'] ?? 0), 'bytes_before' => (string) $folder['bytes'], 'bytes_after' => (string) ($now['bytes'] ?? 0)]);
                }
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteInBackend(string $table, int $id, string $operator, string|null $ifMatch, bool $dryRun, bool $force, bool $guarded, array|null &$folder): array
    {
        $this->assertFingerprint($table, $id, $ifMatch);
        // Standorte eines Antrags (contao-member-directory) schreibt kein Agent, auch nicht löschend.
        $this->members->assertWrite($table, $this->fetchRow($table, $id, MemberGuard::LOCATION === $table), [], true);
        $usages = $guarded ? $this->assertUnused($table, $id, $force) : null;
        $loss = MemberGuard::MEMBER === $table ? $this->assertNoLoss($id, $force) : null;
        $folder = $loss['files_lost'] ?? null;

        $maxUndo = (int) $this->connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM tl_undo');

        $dc = new DcAgent($table);

        // Kaskade (ctable) in eine gesperrte Tabelle: vor jedem Schreiben und jedem ondelete_callback ablehnen, anhand
        // desselben Löschplans, den delete() bildet (DcAgent::deletePlan(), liest nur). Im Kern und in den
        // getesteten Erweiterungen gibt es keine solche ctable; die Sperre gilt für jede installierte Erweiterung.
        $tables = array_keys($dc->deletePlan($id));

        if ([] !== ($locked = array_values(array_intersect($tables, [...RecordReader::BLOCKED_TABLES, ...RecordReader::UNREADABLE_TABLES, ...array_keys(self::READ_ONLY_TABLES)])))) {
            throw new AgentException('denied', \sprintf('Deleting this record would also delete records of table "%s", which agents cannot write.', implode('", "', $locked)));
        }

        TransactionalTables::assert($this->connection, $tables);

        // Im Probelauf keine ondelete_callbacks: sie können außerhalb der Datenbank wirken (Dateien, APIs), was kein
        // Rollback zurücknimmt. Die Kaskade steht vorher schon in tl_undo; was ein Callback selbst löscht, fehlt dort ohnehin.
        if ($dryRun) {
            unset($GLOBALS['TL_DCA'][$table]['config']['ondelete_callback']);
        }

        $dc->delete(true);

        if (false !== $this->connection->fetchOne('SELECT id FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?', [$id])) {
            throw new AgentException('denied', 'The record was not deleted.');
        }

        $undo = $this->connection->fetchAssociative('SELECT id, data FROM tl_undo WHERE id > ? AND fromTable = ? ORDER BY id DESC', [$maxUndo, $table]);
        $cascade = [];

        // tl_undo hält alle mitgelöschten Zeilen je Tabelle (Kinder, Unterbaum); der Datensatz selbst zählt nicht.
        foreach (StringUtil::deserialize($undo['data'] ?? '', true) as $deleted => $rows) {
            if (0 < ($count = \count($rows) - ($deleted === $table ? 1 : 0))) {
                $cascade[$deleted] = $count;
            }
        }


        // Verwender, die nach dem Löschen ins Leere zeigen (nur mit --force > 0); agent:undo heilt sie.
        $extra = (null === $usages ? [] : ['usages' => $usages]) + (null === $loss ? [] : ['files_lost' => null === $loss['files_lost'] ? null : (object) $loss['files_lost'], 'newsletter_lost' => $loss['newsletter_lost']]);

        if ($dryRun) {
            throw new DryRunRollback(['table' => $table, 'id' => $id, 'deleted' => false, 'undo_id' => null, 'cascade' => (object) $cascade] + $extra + ['dry_run' => true]);
        }

        $this->wrote($table, ['id']);
        $lost = null === $loss ? '' : (null === $loss['files_lost'] ? '' : ' with '.$loss['files_lost']['folder'].' ('.$loss['files_lost']['files'].' file(s))').(0 < $loss['newsletter_lost'] ? ' and '.$loss['newsletter_lost'].' newsletter subscription(s)' : '');
        $this->log($operator, 'deleted', $table, $id, [], (null === $usages || 0 === $usages ? '' : ' despite '.$usages.' usage(s) (--force)').('' === $lost ? '' : $lost.' (--force)'));

        return ['table' => $table, 'id' => $id, 'deleted' => true, 'undo_id' => $undo ? (int) $undo['id'] : null, 'cascade' => (object) $cascade] + $extra + ['dry_run' => false];
    }

    /**
     * Mitglieder, Standorte und autolink-Begriffe: Schutzregeln prüfen den Stand unter Sperre in der Transaktion, nicht den
     * vor ihr gelesenen (sonst schaltete ein paralleler Aufruf regex an, und dieser prüfte den alten Schalter).
     *
     * @param array<string, mixed> $before
     *
     * @return array<string, mixed>
     */
    private function lockedBefore(string $table, int $id, array $before): array
    {
        return \in_array($table, [MemberGuard::MEMBER, MemberGuard::LOCATION, AutolinkGuard::TABLE], true) ? $this->fetchRow($table, $id, true) : $before;
    }

    /**
     * Undo stellt Mitglieder nur her, wenn der Benutzer das Modul darf, über das die Bridge sie schreibt (do=member);
     * Contaos Rechteprüfung akzeptiert jedes Modul mit tl_member.
     *
     * @param array<string, mixed> $data
     */
    private function assertUndoModules(array $data): void
    {
        if (!isset($data[MemberGuard::MEMBER])) {
            return;
        }

        $module = $this->backend->moduleFor(MemberGuard::MEMBER, null);

        if (!System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, $module)) {
            throw new AgentException('denied', \sprintf('The backend user may not access the backend module "%s", which edits %s.', $module, MemberGuard::MEMBER));
        }
    }

    /**
     * Datumsfelder, deren Wert dem gespeicherten in der Genauigkeit des Eingabeformats gleicht, nicht posten: das Widget
     * speicherte sonst den gekürzten Wert (Sekunden weg; bei tl_member.start früher veröffentlicht, ohne --publish).
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function withoutUnchangedDates(string $table, array $before, array $values): array
    {
        foreach ($values as $field => $value) {
            $rgxp = $GLOBALS['TL_DCA'][$table]['fields'][$field]['eval']['rgxp'] ?? null;
            $stored = $before[$field] ?? null;

            if (!\in_array($rgxp, ['date', 'time', 'datim'], true) || !is_numeric($stored)) {
                continue;
            }

            $format = Config::get($rgxp.'Format');

            if ((\is_int($value) ? Date::parse($format, $value) : $value) === Date::parse($format, (int) $stored)) {
                unset($values[$field]);
            }
        }

        return $values;
    }

    /**
     * --force beim Speichern gilt für Mitglieder (Newsletter-Nebenwirkungen, offener E-Mail-Wechsel, Anmeldename), für
     * Regex-Begriffe von contao-autolink, für verworfene JSON-Schlüssel in Tabellen mit virtuellen Feldern (5.7) und für
     * Kommentare (Mails an Abonnenten). Braucht die geladene DCA.
     */
    private function assertForceApplies(string $table, bool $force): void
    {
        if ($force && MemberGuard::MEMBER !== $table && !\in_array($table, self::MAIL_TABLES, true) && !$this->autolink->active($table) && [] === $this->virtualTargets($table) && [] === $this->leadPurgeFields($table)) {
            throw new AgentException('invalid_input', \sprintf('Option --force only applies to %s (newsletter subscriptions, pending e-mail change, login name), to %s (regular expressions), to tables with virtual fields (stored JSON keys without a field definition are dropped), to the lead settings of tl_form and to %s (mails to subscribers).', MemberGuard::MEMBER, AutolinkGuard::TABLE, implode(', ', self::MAIL_TABLES)));
        }
    }

    /**
     * @return list<string> Felder von tl_form, die den Lösch-Cron von terminal42/contao-leads steuern (ohne Leads: keine)
     */
    private function leadPurgeFields(string $table): array
    {
        return 'tl_form' === $table ? array_values(array_filter(self::LEAD_PURGE_FIELDS, static fn (string $field): bool => isset($GLOBALS['TL_DCA']['tl_form']['fields'][$field]))) : [];
    }

    /**
     * Geänderte Lead-Einstellungen eines Formulars nur mit --force: der tägliche PurgeCron löscht danach Einsendungen (und
     * mit leadPurgeUploads ihre Dateien) ohne Undo; auch das Abschalten ist eine Entscheidung über Personendaten.
     *
     * @param list<string> $changed
     */
    private function assertLeadSettings(string $table, int $id, array $changed, bool $force): void
    {
        $fields = array_values(array_intersect($changed, $this->leadPurgeFields($table)));

        if ([] !== $fields && !$force) {
            throw new AgentException('conflict', \sprintf('Changing %s of %s.id=%d decides which form submissions terminal42/contao-leads deletes (daily purge, with uploads if leadPurgeUploads is set; no undo). Pass --force only if a human explicitly accepts it.', implode(', ', $fields), $table, $id), array_fill_keys($fields, 'lead_purge'));
        }
    }

    /**
     * Anlegen (auch als Kopie aus record:get --palette) mit aktiver Löschfrist nur mit --force, vor INSERT: PurgeCron löscht
     * Einsendungen aller Formulare mit leadEnabled, leadMain=0 und leadPeriod (PurgeCron.php:30).
     *
     * @param array<string, mixed> $values
     */
    private function assertLeadCreate(string $table, array $values, bool $force): void
    {
        if ([] === $this->leadPurgeFields($table) || $force || !self::leadPurgeActive($values)) {
            return;
        }

        throw new AgentException('conflict', \sprintf('Creating a record of %s with leadEnabled and leadPeriod sets a retention period: terminal42/contao-leads deletes its form submissions daily (with uploads if leadPurgeUploads is set; no undo). Pass --force only if a human explicitly accepts it.', $table), ['leadPeriod' => 'lead_purge']);
    }

    /**
     * Undo eines Formulars mit aktiver Löschfrist nur mit --force: seine Einsendungen sind beim Löschen stehen geblieben und
     * fielen nach der Wiederherstellung sofort unter den nächsten PurgeCron.
     *
     * @param array<mixed> $data
     */
    private function assertLeadUndo(int $undoId, array $data, bool $force): void
    {
        $active = array_filter((array) ($data['tl_form'] ?? []), static fn ($row): bool => \is_array($row) && isset($row['leadEnabled']) && self::leadPurgeActive($row));

        if ([] !== $active && !$force) {
            throw new AgentException('conflict', \sprintf('Undo entry %d restores form(s) %s with a lead retention period: terminal42/contao-leads would then delete their remaining form submissions (and uploads if leadPurgeUploads is set) on its next daily run. Pass --force only if a human explicitly accepts it.', $undoId, implode(', ', array_map(static fn (array $row): string => (string) ($row['id'] ?? '?'), $active))), ['leadPeriod' => 'lead_purge']);
        }
    }

    /**
     * Wie PurgeCron: leadEnabled gesetzt, kein Hauptformular, Frist mit Wert (Array {value, unit} oder serialisiert).
     *
     * @param array<string, mixed> $row
     */
    private static function leadPurgeActive(array $row): bool
    {
        $period = \is_string($row['leadPeriod'] ?? null) ? StringUtil::deserialize($row['leadPeriod']) : ($row['leadPeriod'] ?? null);

        // Fail-closed: alles, was die Checkbox als gesetzt annähme (auch 1.0, 'on'), zählt als aktiv.
        return !\in_array($row['leadEnabled'] ?? null, [null, false, 0, 0.0, '0', ''], true) && 0 === (int) ($row['leadMain'] ?? 0) && \is_array($period) && !empty($period['value']);
    }

    /**
     * Leere JSON-Objekte ({}, von readJson() als stdClass markiert) wie bisher als [] weitergeben und merken: og_properties
     * lehnt sie ab (eine Objektform ist keine Liste und leerte das Feld sonst still).
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function withoutEmptyObjects(array $values): array
    {
        $this->emptyObjects = array_map('strval', array_keys(array_filter($values, static fn ($value): bool => $value instanceof \stdClass)));

        return array_map(static fn ($value) => $value instanceof \stdClass ? [] : $value, $values);
    }

    /**
     * Virtuelle Felder wie Contao selbst (DcaExtractor, 5.7: targetColumn und keine sql); in 5.3 keine.
     *
     * @return array<string, string> Feld => JSON-Zielspalte
     */
    private function virtualFields(string $table): array
    {
        // Virtuelle Felder gibt es erst ab 5.7 (VirtualFieldsHandler, DcaExtractor::getVirtualFields()).
        // Eigene Instanz statt getInstance(): der prozessweite Zwischenspeicher hielte sonst die DCA vor den onload_callbacks
        // fest, und Contaos submit() arbeitete mit dieser Feldmenge.
        if (!class_exists(VirtualFieldsHandler::class)) {
            return [];
        }

        $extractor = new class($table) extends DcaExtractor {
            public function __construct(string $table)
            {
                parent::__construct($table);
            }
        };

        return $extractor->getVirtualFields(); // erst ab 5.7 (phpstan.neon: Ausnahme für 5.3)
    }

    /**
     * @return list<string> JSON-Zielspalten, die Contao beim Speichern neu schreibt
     */
    private function virtualTargets(string $table): array
    {
        return array_values(array_unique($this->virtualFields($table)));
    }

    /**
     * Contao 5.7 schreibt eine JSON-Zielspalte beim Speichern aus den heute definierten virtuellen Feldern neu
     * (DC_Table::submit(), VirtualFieldsHandler::combineFields()); Schlüssel ohne Felddefinition (z. B. von einer entfernten
     * Erweiterung) gehen dabei verloren, ohne Version des Werts. Ohne --force vorher ablehnen (Zeile unter Sperre).
     *
     * ponytail: meldet auch, wenn Contao die Spalte gar nicht neu schreibt (nichts geändert, kein bekanntes Feld im JSON).
     *
     * @return list<string> verworfene Schlüssel
     */
    private function assertNoVirtualLoss(string $table, int $id, bool $force): array
    {
        $targets = $this->virtualTargets($table);

        if ([] === $targets) {
            return [];
        }

        $row = $this->fetchRow($table, $id, true);
        $fields = $this->virtualFields($table);
        $orphans = [];

        foreach ($targets as $target) {
            $json = json_decode((string) ($row[$target] ?? ''), true);

            foreach (\is_array($json) ? array_keys($json) : [] as $key) {
                if (($fields[$key] ?? null) !== $target) {
                    $orphans[] = (string) $key;
                }
            }
        }

        if ([] !== $orphans && !$force) {
            throw new AgentException('conflict', \sprintf('%s.id=%d stores values of virtual fields that no longer exist (%s); saving would drop them for good (Contao rewrites the JSON column %s). Pass --force (here: accept losing these values) only if a human explicitly accepts it.', $table, $id, implode(', ', $orphans), implode(', ', $targets)), array_fill_keys($orphans, 'dropped'));
        }

        return $orphans;
    }

    /**
     * Mitglied löschen: Rechte zuerst (wie assertUnused), dann zählen, was ohne Undo verloren ginge; ohne $force Konflikt.
     *
     * @return array{files_lost: array{folder: string, files: int, bytes: int}|null, newsletter_lost: int}
     */
    private function assertNoLoss(int $id, bool $force): array
    {
        $row = $this->fetchRow(MemberGuard::MEMBER, $id, true);

        if (!System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::DC_PREFIX.MemberGuard::MEMBER, new DeleteAction(MemberGuard::MEMBER, $row))) {
            throw new AgentException('denied', \sprintf('The backend user may not delete %s.id=%d.', MemberGuard::MEMBER, $id));
        }

        $loss = $this->members->deletionLoss($row);

        if (!$force && (null !== $loss['files_lost'] || 0 < $loss['newsletter_lost'])) {
            $fields = (null === $loss['files_lost'] ? [] : ['files' => (string) $loss['files_lost']['files'], 'bytes' => (string) $loss['files_lost']['bytes'], 'folder' => $loss['files_lost']['folder']]) + (0 < $loss['newsletter_lost'] ? ['newsletter_recipients' => (string) $loss['newsletter_lost']] : []);

            throw new AgentException('conflict', \sprintf('Deleting member %d would lose data that agent:undo cannot restore (member folder with its files, newsletter subscriptions of its e-mail address); pass --force only if a human explicitly accepts it (--dry-run --force shows the full report).', $id), $fields);
        }

        return $loss;
    }

    /**
     * Löschschutz wie file:delete: Rechte zuerst (sonst verriete der Konflikt Verwender an Unberechtigte), dann alle
     * Verweise ohne Rechtefilter zählen; der Konflikt nennt nur Anzahlen je Tabelle (Details: agent:nc:show).
     *
     * @return int Zahl der Verweise
     */
    private function assertUnused(string $table, int $id, bool $force): int
    {
        if (!System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::DC_PREFIX.$table, new DeleteAction($table, $this->fetchRow($table, $id)))) {
            throw new AgentException('denied', \sprintf('The backend user may not delete %s.id=%d.', $table, $id));
        }

        $references = $this->notifications->references($id);

        if ([] !== $references && !$force) {
            $counts = array_count_values(array_column($references, 'table'));

            throw new AgentException('conflict', \sprintf('Notification %d is used by %d reference(s); see agent:nc:show %d, or pass --force to delete it anyway (agent:undo restores it).', $id, \count($references), $id), array_map(strval(...), $counts));
        }

        return \count($references);
    }

    /**
     * Stellt einen gelöschten Datensatz samt Kindern mit den ursprünglichen IDs wieder her (tl_undo).
     *
     * @return array<string, mixed>
     */
    public function undo(int $undoId, string $operator, bool $publish = false, bool $force = false): array
    {
        $this->backend->assertOperator($operator);

        $undo = $this->connection->fetchAssociative('SELECT pid, fromTable, data FROM tl_undo WHERE id = ?', [$undoId]);

        if (false === $undo) {
            throw new AgentException('not_found', \sprintf('Undo entry %d does not exist.', $undoId));
        }

        return $this->inBackend($operator, 'tl_undo', null, 0, ['act' => 'undo', 'id' => $undoId], function () use ($undoId, $undo, $operator, $publish, $force): array {
            $user = System::getContainer()->get('security.helper')->getUser();

            // Nur eigene Einträge, wie die Undo-Liste im Backend.
            if (!$user instanceof BackendUser || (!$user->isAdmin && (int) $undo['pid'] !== (int) $user->id)) {
                throw new AgentException('denied', \sprintf('Undo entry %d belongs to another backend user.', $undoId));
            }

            $data = StringUtil::deserialize($undo['data'], true);
            $this->assertUndoAllowed($undo['fromTable'], $data);
            TransactionalTables::assert($this->connection, array_map('strval', array_keys($data)));
            $this->assertUndoModules($data);
            $this->members->assertUndo($data, $publish);
            $dropped = $this->assertNoUndoLoss($undoId, $data, $force);
            $this->assertLeadUndo($undoId, $data, $force);

            // Regex-Begriffe (contao-autolink) wie beim Schreiben: kompilierbar und nur mit --force; vor dem Undo, der Eintrag bleibt.
            if (isset($data[AutolinkGuard::TABLE])) {
                Controller::loadDataContainer(AutolinkGuard::TABLE);

                if ($this->autolink->active(AutolinkGuard::TABLE)) {
                    $this->autolink->assertRestore(array_values((array) $data[AutolinkGuard::TABLE]), $force);
                }
            }

            $dc = new DcAgent('tl_undo');

            try {
                $dc->undo();
            } catch (RedirectResponseException) {
                // undo() leitet nach der Wiederherstellung weiter.
            }

            if (false !== $this->connection->fetchOne('SELECT id FROM tl_undo WHERE id = ?', [$undoId])) {
                throw new AgentException('conflict', 'The records could not be restored (an ID is already in use).');
            }

            // Die Voter prüfen Kindzeilen gegen den Elternsatz, der vor dem Undo fehlt: erst jetzt prüfbar. Eine Verweigerung
            // rollt die ganze Transaktion zurück (Zeilen und Löschung des tl_undo-Eintrags), der Eintrag bleibt.
            $this->assertRestoredRowsAllowed($undo['fromTable'], $data);

            $restored = [];

            foreach ($data as $table => $rows) {
                $restored[$table] = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            }

            $this->invalidateRestored($data);
            foreach (array_keys($data) as $restoredTable) {
                $this->wrote((string) $restoredTable, ['id']);
            }

            $this->log($operator, 'restored undo entry', 'tl_undo', $undoId, [], [] === $dropped ? '' : ' dropping '.implode(', ', $dropped).' (--force)');

            return ['undo_id' => $undoId, 'restored' => $restored, 'dropped_fields' => $dropped];
        });
    }

    /**
     * Setzt einen Datensatz auf eine gespeicherte Version zurück (wie „Version wiederherstellen“ im Backend).
     *
     * @return array<string, mixed>
     */
    public function restoreVersion(string $table, int $id, int $version, string $operator, bool $publish = false, bool $dryRun = false, bool $force = false): array
    {
        $before = $this->prepare($operator, $table, $id);

        if (false === $this->connection->fetchOne('SELECT id FROM tl_version WHERE fromTable = ? AND pid = ? AND version = ?', [$table, $id, $version])) {
            throw new AgentException('not_found', \sprintf('Version %d of %s.id=%d does not exist.', $version, $table, $id));
        }

        return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'edit', 'id' => $id], function (Request $request) use ($table, $id, $version, $operator, $publish, $dryRun, $force): array {
            // Unter Sperre: reset_fields vergleicht mit dem aktuellen Stand.
            $before = $this->fetchRow($table, $id, true);
            $this->members->assertVersion($table, $before, $version, $publish);
            // Wie beim Speichern: E-Mail-Änderung bei offenem Wechsel (confirm-member-email-change). tl_autolink hat keine Versionen.
            $data = StringUtil::deserialize($this->connection->fetchOne('SELECT data FROM tl_version WHERE fromTable = ? AND pid = ? AND version = ?', [$table, $id, $version]), true);
            $this->memberEmail->assertNoPendingChange($table, $before, array_intersect_key($data, ['email' => true]), $force);
            $letters = $this->members->newsletterSnapshot($table, $before, []);
            // disable wie gespeichert mitsenden: Newsletter::updateAccount() vergleicht sonst null mit dem Kontostatus.
            $request->request->replace(['FORM_SUBMIT' => 'tl_version', 'version' => (string) $version] + $this->memberPost($table, $before, [], false));

            // Der Konstruktor führt die onload_callbacks aus; der Plan rechnet mit derselben DCA wie Versions::restore().
            $dc = new DcAgent($table);

            // Zustandsfelder und Zugangsdaten bleiben, wie sie sind (wie versionize=false: Contao überspringt sie, der Plan meldet
            // skipped_fields): eine alte Version darf ein geändertes Passwort oder 2FA-Geheimnis nicht wieder aktivieren.
            // Spalten ohne Felddefinition sieht kein Agent; sie bleiben ebenso (etwa ein Passwort einer Erweiterung ohne DCA-Eintrag).
            foreach (array_keys($before) as $field) {
                if (!isset($GLOBALS['TL_DCA'][$table]['fields'][$field]) || \in_array($field, self::STATE_FIELDS[$table] ?? [], true) || RecordReader::isSecretName($field) || RecordReader::flaggedHidden($GLOBALS['TL_DCA'][$table]['fields'][$field])) {
                    $GLOBALS['TL_DCA'][$table]['fields'][$field]['eval']['versionize'] = false;
                }
            }

            // Auch im Probelauf: darf der Benutzer diesen Datensatz mit dem Versionsstand als neuen Werten speichern (wie edit())?
            if (null === $dc->getCurrentRecord() || !System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::DC_PREFIX.$table, new UpdateAction($table, $before, $data))) {
                throw new AgentException('denied', \sprintf('The backend user may not edit %s.id=%d.', $table, $id));
            }

            $plan = $this->restorePlan($table, $id, $version, $before);
            $this->assertVersionFieldsAllowed($table, $before, $data, $plan['reset_fields']);
            $this->assertNoSecretVirtualChange($table, $id, $version, $before);
            $this->assertLeadSettings($table, $id, $this->versionChanges($table, $id, $version, $before), $force);

            if ([] !== $plan['reset_fields'] && !$force) {
                throw new AgentException('conflict', \sprintf('Restoring version %d of %s.id=%d would reset the current values of %s to empty (columns added after the version, or unique values now taken by another record), and the restore does not save the current state as a version. Pass --force (here: accept the reset) only if a human explicitly accepts it; --dry-run --force shows the full report.', $version, $table, $id, implode(', ', $plan['reset_fields'])), array_fill_keys($plan['reset_fields'], 'reset') + array_fill_keys($plan['dropped_fields'], 'dropped'));
            }

            if ($dryRun) {
                // onload_callbacks (z. B. Newsletter::updateAccount()) sind gelaufen; wie beim echten Restore prüfen, dann zurückrollen.
                $this->members->newsletterChanges($letters, false);

                throw new DryRunRollback(['table' => $table, 'id' => $id, 'version' => null, 'fingerprint' => $this->reader->fingerprint($before)] + $plan + ['dry_run' => true]);
            }

            try {
                $dc->edit((string) $id);
            } catch (RedirectResponseException) {
                // Nach dem Wiederherstellen lädt das Backend die Seite neu.
            }

            // Versions::restore() fängt Datenbankfehler ab, meldet sie als Nachricht und lädt ebenfalls neu.
            if (Message::hasError()) {
                throw new AgentException('restore_failed', $this->messages());
            }

            $this->members->newsletterChanges($letters, false);
            $after = $this->fetchRow($table, $id);
            $changed = $this->changedFields($table, $before, $after);
            $this->wrote($table, $changed);
            $this->log($operator, 'restored version '.$version.' of', $table, $id, $changed, [] === $plan['reset_fields'] ? '' : ' resetting '.implode(', ', $plan['reset_fields']).' (--force)');

            // Der Anmeldename ist ein Zugangsmerkmal: setzt die Version ihn, nur als Nebenwirkung melden, ohne Wert (die
            // Wiederherstellung ist ausdrücklich, kein --force nötig).
            $username = MemberGuard::MEMBER === $table && \in_array('username', $changed, true) ? ['side_effects' => ['username_changed' => true]] : [];

            return self::withoutValues($this->result($table, $id, $changed, $after, $before, false), [] === $username ? [] : ['username']) + $username + $plan;
        });
    }

    /**
     * Wie beim Speichern: jedes Feld, das die Version ändert oder leert, muss der Benutzer bearbeiten dürfen, und neu verwiesene
     * Dateien müssen in seinem Filemount liegen. Dateien, die es nicht mehr gibt, bleiben ungeprüft (der Verweis führt ins Leere).
     *
     * @param array<string, mixed> $before
     * @param array<mixed>         $data
     * @param list<string>         $reset
     */
    private function assertVersionFieldsAllowed(string $table, array $before, array $data, array $reset): void
    {
        $security = System::getContainer()->get('security.helper');
        $fields = $GLOBALS['TL_DCA'][$table]['fields'] ?? [];
        $old = $this->reader->expandVirtual($table, $data);
        $now = $this->reader->expandVirtual($table, $before);
        $denied = [];

        foreach ($fields as $field => $config) {
            $field = (string) $field;

            if (isset($config['targetColumn'])) {
                $changed = false !== ($fields[$config['targetColumn']]['eval']['versionize'] ?? null) && ($old[$field] ?? null) !== ($now[$field] ?? null);
            } elseif (!\array_key_exists($field, $before) || false === ($config['eval']['versionize'] ?? null) || \in_array($field, ['id', 'pid', 'ptable', 'sorting', 'tstamp'], true)) {
                continue;
            } else {
                $changed = \in_array($field, $reset, true) || (\array_key_exists($field, $data)
                    && (!\is_scalar($data[$field] ?? '') || !\is_scalar($before[$field] ?? '') || (string) $data[$field] !== (string) $before[$field]));
            }

            if (!$changed) {
                continue;
            }

            if (DataContainer::isFieldExcluded($table, $field) && !$security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table.'::'.$field)) {
                $denied[] = $field;

                continue;
            }

            // Dateiverweise: fileTree-Spalten (binär), virtuelle fileTree-Felder und RSCE-Dateifelder in rsce_data (UUID-Text).
            $files = match (true) {
                isset($config['targetColumn']) && 'fileTree' === ($config['inputType'] ?? null) => [$old[$field] ?? null, $now[$field] ?? null],
                'fileTree' === ($config['inputType'] ?? null) && \array_key_exists($field, $data) => [$data[$field], $before[$field] ?? null],
                'rsce_data' === $field && \array_key_exists($field, $data) => [$data[$field], $before[$field] ?? null],
                // agent_bridge.hidden_file_fields: in diesem Prozess ohne inputType, aber eine Datei wie singleSRC.
                \in_array($field, $this->hiddenFileFields[$table] ?? [], true) && self::isUuidColumn($config['sql'] ?? null) && \array_key_exists($field, $data) => [$data[$field], $before[$field] ?? null],
                default => null,
            };

            if (null !== $files) {
                $new = array_values(array_diff(self::fileUuids($files[0]), self::fileUuids($files[1])));
                $known = array_values(array_filter($new, fn (string $uuid): bool => false !== $this->connection->fetchOne('SELECT id FROM tl_files WHERE uuid = ?', [StringUtil::uuidToBin($uuid)])));

                if ([] !== $known) {
                    $this->files->fileTreeValue($field, $known, true, true);
                }
            }
        }

        if ([] !== $denied) {
            throw new AgentException('denied', 'The backend user may not edit these fields, which the version would change: '.implode(', ', $denied), array_fill_keys($denied, 'excluded'));
        }
    }

    /**
     * UUIDs in einem gespeicherten Dateiwert: binär (einzeln oder serialisiert, wie storedUuids()) oder als Text (JSON von RSCE,
     * virtuelle Felder), kleingeschrieben.
     *
     * @return list<string>
     */
    private static function fileUuids(mixed $value): array
    {
        $text = \is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
        preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $text, $matches);

        return array_values(array_unique([...self::storedUuids($value), ...array_map('strtolower', $matches[0])]));
    }

    /**
     * Virtuelle Felder (5.7) liegen in einer JSON-Spalte, die Contao nur ganz zurückschreibt: hält die Version für ein geheimes
     * virtuelles Feld einen anderen Wert als heute, ablehnen, statt ein altes Zugangsmerkmal zurückzuholen.
     *
     * @param array<string, mixed> $before
     */
    private function assertNoSecretVirtualChange(string $table, int $id, int $version, array $before): void
    {
        $data = StringUtil::deserialize($this->connection->fetchOne('SELECT data FROM tl_version WHERE fromTable = ? AND pid = ? AND version = ?', [$table, $id, $version]), true);
        $old = $this->reader->expandVirtual($table, $data);
        $now = $this->reader->expandVirtual($table, $before);

        $fields = $GLOBALS['TL_DCA'][$table]['fields'] ?? [];

        foreach ($fields as $field => $config) {
            // Bleibt die Zielspalte ohnehin stehen (versionize=false), holt Contao nichts zurück.
            if (isset($config['targetColumn']) && \array_key_exists($config['targetColumn'], $before) && false !== ($fields[$config['targetColumn']]['eval']['versionize'] ?? null)
                && (RecordReader::isSecretName((string) $field) || RecordReader::flaggedHidden($config) || RecordReader::flaggedHidden($fields[$config['targetColumn']] ?? []))
                && ($old[$field] ?? null) !== ($now[$field] ?? null)) {
                throw new AgentException('denied', \sprintf('Version %d of %s.id=%d holds another value of the secret field %s; restoring it would bring back an old access value. Restore it in the backend.', $version, $table, $id, $field), [(string) $field => 'secret']);
            }
        }

        // JSON-Spalten, in denen die Bridge Schlüssel auf „token“ schwärzt (rsce_data, form_data, Zielspalten virtueller Felder),
        // schreibt Contao nur ganz zurück. Ändert die Version eine solche Spalte und steht „token“ in alter oder heutiger Fassung,
        // ablehnen: fail-closed, auch wenn das Wort nur im Text vorkommt; Werte werden nicht verglichen, nur der Rohtext.
        // Über die heutigen Spalten: fehlt die Spalte in der Version, setzte Contao sie leer und verwürfe einen heutigen Token.
        foreach ($before as $column => $current) {
            $container = \in_array($column, ['rsce_data', 'form_data'], true) || ($fields[$column]['virtualTarget'] ?? false);

            if (!$container || false === ($fields[$column]['eval']['versionize'] ?? null)) {
                continue;
            }

            $value = $data[$column] ?? '';
            $old = \is_scalar($value) ? (string) $value : serialize($value);
            $now = (string) $current;

            // Jede Fassung mit dem Typ beider Fassungen lesen: bleibt der heutige Typ stehen, gilt dessen Lesefilter.
            if ($old !== $now && ($this->holdsSecret($table, $column, $old, $data) || $this->holdsSecret($table, $column, $old, $before)
                || $this->holdsSecret($table, $column, $now, $before) || $this->holdsSecret($table, $column, $now, $data))) {
                throw new AgentException('denied', \sprintf('Version %d of %s.id=%d changes %s, which holds access values under keys ending in "token" (or mentions them); restoring it could bring back or drop such a value. Restore it in the backend.', $version, $table, $id, $column), [(string) $column => 'secret']);
            }
        }
    }

    /**
     * „token“ im Rohtext oder, wenn er JSON ist, im dekodierten Text (Unicode-Escapes wie Token, die der Lesefilter
     * dekodiert und schwärzt).
     */
    private static function mentionsToken(string $raw, int $depth = 0): bool
    {
        if (false !== stripos($raw, 'token')) {
            return true;
        }

        // Verschachtelt kodierte Texte (JSON in JSON, serialisierte Werte mit Hex-Escapes) wie die Lesefilter auflösen.
        $decoded = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);

        if (!\is_array($decoded) && str_contains($raw, ':{')) {
            $decoded = @unserialize($raw, ['allowed_classes' => false]);
        }

        if (!\is_array($decoded)) {
            return false;
        }

        // Tiefer als jede gewöhnliche RSCE-Liste: lieber ablehnen als nicht prüfen.
        if ($depth > 32) {
            return true;
        }

        foreach ($decoded as $key => $value) {
            if ((\is_string($key) && self::mentionsToken($key, $depth + 1)) || (\is_string($value) && self::mentionsToken($value, $depth + 1))
                || (\is_array($value) && self::mentionsToken((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), $depth + 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Geheimnis in einer JSON-Spalte: „token“ im Text (mentionsToken()) oder was der Lesefilter beim Ausgeben schwärzt
     * (auch serialisiert oder anders kodiert, wie RecordReader::decodeField() es dekodiert).
     *
     * @param array<string, mixed> $row Zeile dieser Fassung (für den Typ bei rsce_data)
     */
    private function holdsSecret(string $table, string $column, string $raw, array $row): bool
    {
        if (self::mentionsToken($raw)) {
            return true;
        }

        // Formulardaten: was der Filter entfernt oder schwärzt (Anmelde-UUIDs, Token), zählt.
        $normal = \is_array($json = json_decode($raw, true)) ? (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $raw;

        if ('form_data' === $column && $this->reader->redactFormData($raw) !== $normal) {
            return true;
        }

        $read = $this->reader->decodeField($table, $column, $raw, $row);

        return str_contains((string) json_encode($read, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), '[redacted]');
    }

    /**
     * Undo-Datensatz (auch Kindzeilen) mit Spalten, die es nicht mehr gibt: DC_Table::undo() verwirft sie und löscht danach
     * den Undo-Eintrag, die Werte wären unwiederbringlich weg. Ohne --force ablehnen. Spalten wie Contao (getFieldNames()).
     *
     * @param array<mixed> $data
     *
     * @return list<string> tabelle.spalte
     */
    private function assertNoUndoLoss(int $undoId, array $data, bool $force): array
    {
        $dropped = [];
        $missing = [];

        foreach ($data as $table => $rows) {
            // Tabelle ganz entfernt (Erweiterung deinstalliert): Contaos undo() kann sie nicht lesen, auch --force hilft nicht.
            if (!$this->connection->createSchemaManager()->tablesExist([(string) $table])) {
                $missing[] = (string) $table;

                continue;
            }

            $columns = array_flip(Database::getInstance()->getFieldNames((string) $table));

            foreach ((array) $rows as $row) {
                foreach (array_keys(array_diff_key((array) $row, $columns)) as $column) {
                    $dropped[$table.'.'.$column] = true;
                }
            }
        }

        $dropped = array_keys($dropped);

        if ([] !== $missing) {
            throw new AgentException('conflict', \sprintf('Undo entry %d holds rows of tables that no longer exist (%s); Contao cannot restore it, not even with --force. Reinstall the extension that provides the table first.', $undoId, implode(', ', $missing)), array_fill_keys($missing, 'missing_table'));
        }

        if ([] !== $dropped && !$force) {
            throw new AgentException('conflict', \sprintf('Undo entry %d holds columns that no longer exist (%s); Contao would discard their values and then delete the undo entry, so they could not be recovered. Pass --force (here: accept losing these values) only if a human explicitly accepts it.', $undoId, implode(', ', $dropped)), array_fill_keys($dropped, 'dropped'));
        }

        return $dropped;
    }

    /**
     * Was Versions::restore() (5.3 und 5.7 gleich) mit den Spalten macht, vor dem Aufruf: dropped_fields = Schlüssel der
     * Version ohne Spalte (verworfen, bleiben in tl_version); reset_fields = Spalten, die die Version nicht kennt und deren
     * aktueller Wert vom leeren Typwert (Widget::getEmptyValueByFieldType()) abweicht, dazu unique-Felder, deren
     * Versionswert schon ein anderer Datensatz hat und deren heutiger Wert nicht leer ist (Contao leert sie);
     * skipped_fields = versionize=false (bleiben) und solche unique-Felder mit schon leerem Wert.
     *
     * @param array<string, mixed> $before
     *
     * @return array{dropped_fields: list<string>, reset_fields: list<string>, skipped_fields: list<string>}
     */
    private function restorePlan(string $table, int $id, int $version, array $before): array
    {
        $data = StringUtil::deserialize($this->connection->fetchOne('SELECT data FROM tl_version WHERE fromTable = ? AND pid = ? AND version = ?', [$table, $id, $version]));
        $plan = ['dropped_fields' => [], 'reset_fields' => [], 'skipped_fields' => []];

        // Keine lesbare Version: Contao stellt nichts her.
        if (!\is_array($data)) {
            return $plan;
        }

        $columns = Database::getInstance()->getFieldNames($table);
        $plan['dropped_fields'] = array_map('strval', array_keys(array_diff_key($data, array_flip($columns))));

        foreach ($columns as $column) {
            $config = $GLOBALS['TL_DCA'][$table]['fields'][$column] ?? [];

            if (false === ($config['eval']['versionize'] ?? null)) {
                $plan['skipped_fields'][] = $column;
                continue;
            }

            if (\in_array($column, ['id', 'pid', 'ptable', 'sorting'], true)) {
                continue;
            }

            $empty = Widget::getEmptyValueByFieldType($config['sql'] ?? []);

            if (!\array_key_exists($column, $data)) {
                if (!self::sameValue($before[$column] ?? null, $empty)) {
                    $plan['reset_fields'][] = $column;
                }
            } elseif (true === ($config['eval']['unique'] ?? null) && !self::sameValue($data[$column], $empty)
                && 0 < (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$this->connection->quoteIdentifier($table).' WHERE '.$this->connection->quoteIdentifier($column).' = ? AND id != ?', [$data[$column], $id])) {
                // Contao leert das Feld: ein heutiger Wert ginge verloren wie bei reset_fields.
                $plan[self::sameValue($before[$column] ?? null, $empty) ? 'skipped_fields' : 'reset_fields'][] = $column;
            }
        }

        return $plan;
    }

    /**
     * Lead-Einstellungen (tl_form), die die Version anders gespeichert hat als der aktuelle Stand; fehlende Spalten meldet
     * restorePlan() als reset_fields.
     *
     * @param array<string, mixed> $before
     *
     * @return list<string>
     */
    private function versionChanges(string $table, int $id, int $version, array $before): array
    {
        $fields = $this->leadPurgeFields($table);
        $data = [] === $fields ? null : StringUtil::deserialize($this->connection->fetchOne('SELECT data FROM tl_version WHERE fromTable = ? AND pid = ? AND version = ?', [$table, $id, $version]));

        return \is_array($data) ? array_values(array_filter($fields, static fn (string $field): bool => \array_key_exists($field, $data) && (string) $data[$field] !== (string) ($before[$field] ?? ''))) : [];
    }

    private static function sameValue(mixed $stored, mixed $empty): bool
    {
        if (null === $stored || null === $empty) {
            return $stored === $empty;
        }

        $empty = \is_bool($empty) ? (int) $empty : $empty;

        return is_numeric($stored) && is_numeric($empty) ? (float) $stored === (float) $empty : (string) $stored === (string) $empty;
    }

    /**
     * Gemeinsamer Rahmen: Backend-Kontext betreten, DCA laden, Arbeit in einer Transaktion, Fehler auf Codes abbilden.
     *
     * @param array<string, string|int> $query
     * @param \Closure(Request): array<string, mixed> $work
     *
     * @return array<string, mixed>
     */
    private function inBackend(string $operator, string $table, string|null $ptable, int $parentId, array $query, \Closure $work): array
    {
        // BE_MOD ist erst nach der Initialisierung bekannt; die DCA wird dagegen erst mit dem Backend-Request geladen.
        $this->framework->initialize();

        $query = ['do' => $this->backend->moduleFor($table, $this->reader->rootPtable($table, $ptable, $parentId)), 'table' => $table] + $query;

        // Verschachtelte Elemente (z. B. Inhaltselemente in Inhaltselementen) verlangen ptable in der Query.
        if ($ptable === $table) {
            $query['ptable'] = $table;
        }

        $request = $this->backend->enter($operator, $query);

        // Contaos Rechteprüfung akzeptiert jedes Modul, das die Tabelle führt; geschrieben wird aber mit Palette und
        // Callbacks des gewählten Moduls. Also muss der Benutzer genau dieses Modul dürfen.
        if (!System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, $query['do'])) {
            throw new AgentException('denied', \sprintf('The backend user may not access the backend module "%s", which edits %s.', $query['do'], $table));
        }

        // Wie Backend::getBackendModule(): Sprachdatei der Tabelle vor der DCA, sonst fehlen Labels (Warnungen in 5.3).
        System::loadLanguageFile('default');
        System::loadLanguageFile($table);
        Controller::loadDataContainer($table);

        if (DC_Table::class !== ($GLOBALS['TL_DCA'][$table]['config']['dataContainer'] ?? null)) {
            throw new AgentException('invalid_input', \sprintf('Table "%s" is not edited with DC_Table.', $table));
        }

        // Vor den onload_callbacks; die Tabellen der Löschkaskade und eines Undo prüfen delete() und undo() selbst.
        TransactionalTables::assert($this->connection, [$table, 'tl_undo', 'tl_version']);

        $this->written = [];

        try {
            $result = $this->connection->transactional(static fn (): array => $work($request));
        } catch (DryRunRollback $e) {
            return $e->result;
        } catch (AccessDeniedException $e) {
            throw new AgentException('denied', $e->getMessage());
        } catch (RetryableException $e) {
            // Gleichzeitige Schreibvorgänge können sich in tl_version/tl_log sperren; der Rollback ist vollständig.
            throw new AgentException('conflict', 'Concurrent write was rolled back, retry the command: '.$e->getMessage());
        } catch (UniqueConstraintViolationException $e) {
            // z. B. undo, wenn eine Original-ID inzwischen wieder vergeben ist. Der Datenbanktext nennt den Wert (Duplicate
            // entry '…'), bei einem Token-Feld das Geheimnis; kein Teil davon geht hinaus (auch nicht der Index: der Wert kann
            // „' for key '“ enthalten).
            throw new AgentException('conflict', 'A record with the same ID or unique value already exists; the database message is withheld because it contains the value.');
        } catch (UnprocessableEntityHttpException $e) {
            throw new AgentException('invalid_input', $e->getMessage());
        }

        // Erst nach dem Commit: ein Rollback ließe sonst Seiten ohne Grund aus dem Cache fallen. Ein Fehler hier ändert
        // nichts mehr am Geschriebenen; er wird gemeldet statt das Ergebnis (id, undo_id) zu verlieren.
        try {
            $this->maps->invalidate($this->written);
        } catch (\Throwable $e) {
            $result['warnings']['cache_invalidation_failed'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Bearbeiten über DC_Table::edit() mit POST wie aus dem Backend-Formular.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $before
     *
     * @return array<string, mixed>
     */
    private function edit(Request $request, string $table, int $id, array $values, array $before, string $operator, bool $dryRun, bool $forceSave, bool $publish, bool $force): array
    {
        // Nur beim Bearbeiten (create kommt mit forceSave): vor toPost(), damit Dateiprüfung und Filemounts greifen.
        $exposed = [];

        if (!$forceSave) {
            $this->assertHiddenFileFieldGate($table, $values);
            $this->exposeHiddenFileFields($table, $values, $exposed);
        }

        // Früh (vor Sperren und Newsletter-Schnappschuss); nach den onload_callbacks noch einmal (unten, nach new DcAgent()).
        $this->assertWritableFields($table, $values);

        // Beim Anlegen hat create() schon geprüft (vor dem INSERT, gegen die Standardwerte).
        if (!$forceSave) {
            $values = $this->withoutUnchangedDates($table, $before, $values);
            $this->members->assertWrite($table, $before, $values, $publish);
        }

        // RSCE: Typprüfung, dependsOn auf Spalten und Basis des Zusammenführens aus der Zeile unter Sperre (in der
        // Transaktion), nicht aus dem Lesen davor; sonst setzte ein mitgelesener alter Typ eine gleichzeitige Änderung zurück.
        if (\array_key_exists('type', $values) || \array_key_exists('rsce_data', $values) || str_starts_with((string) ($before['type'] ?? ''), 'rsce_')) {
            $before = $this->fetchRow($table, $id, true);
        }

        $type = $this->assertCustomElementWrite($values, $before, $forceSave);
        $orphans = $this->assertNoVirtualLoss($table, $id, $force);
        $lost = [] === $orphans ? [] : ['dropped_fields' => $orphans];
        $plain = $this->openGraphPost($table, $id, array_diff_key($values, ['rsce_data' => true]), $before);

        // rootPageDependentSelect: ein leerer Wert auf einer nie gefüllten Spalte (NULL, record:get liefert null) bleibt
        // ungepostet; sonst schriebe der Rundlauf a:0:{} statt NULL (Matrix L1b, 5.3).
        foreach ($plain as $field => $value) {
            if ('rootPageDependentSelect' === ($GLOBALS['TL_DCA'][$table]['fields'][$field]['inputType'] ?? null) && \in_array($value, [null, '', []], true) && \in_array($before[$field] ?? null, [null, ''], true)) {
                unset($plain[$field], $values[$field]);
            }
        }

        $extra = $this->memberPost($table, $before, $values, $forceSave);
        $post = ['FORM_SUBMIT' => $table] + $this->toPost($table, $plain, true, $before) + $extra;
        $plan = null;
        $stored = null;

        // RSCE: Stufe 1 postet die Struktur (FORM_FIELDS[] je Listeneintrag, rsce_data leer); im Konstruktor baut RSCE
        // daraus die Felder. Stufe 2 setzt die Werte über toPost() mit der echten DCA (Datei, Datum, Mehrfachwerte).
        if (null !== $type) {
            // Ohne Feldrecht legt RSCE still keine Felder an (CustomElements.php:724); als Verweigerung melden.
            if (!System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table.'::rsce_data')) {
                throw new AgentException('denied', \sprintf('The backend user may not edit %s.rsce_data (RockSolid Custom Elements data).', $table), ['rsce_data' => 'excluded']);
            }

            $stored = $before['rsce_data'] ?? null;
            $plan = $this->customElements->plan($type, (array) ($values['rsce_data'] ?? []), $stored, $plain + $before);
            $post += ['rsce_data' => '', 'FORM_FIELDS' => $plan['form_fields']];
        }

        $request->request->replace($post);

        // Abos vor den onload_callbacks (Newsletter::updateAccount() schreibt dort schon), unter Sperre.
        $letters = $this->members->newsletterSnapshot($table, $before, $values);

        // Im Konstruktor laufen onload_callbacks; auch sie gehören in die Transaktion und unter die Rechteprüfung.
        $dc = new DcAgent($table);

        // Ein onload_callback kann die Palette neu gesetzt haben; erneut einhängen (idempotent).
        if (!$forceSave) {
            // Ein onload_callback kann das letzte bearbeitbare Feld ausgeschlossen haben: Tor erneut prüfen.
            $this->assertHiddenFileFieldGate($table, $values);
            $this->exposeHiddenFileFields($table, $values, $exposed);
        }

        // Ein onload_callback kann ein Feld zu einem nicht unterstützten Widget gemacht haben; vor jedem Speichern prüfen.
        $this->assertWritableFields($table, $values);
        $dc->requestedFields = array_keys($values);

        // disable nur für Newsletter::updateAccount() im onload (Vergleich mit dem Kontostatus), nicht als Feld speichern:
        // sein save_callback (Newsletter::onToggleVisibility) setzte sonst alle Abos auf den Kontostatus.
        if (\array_key_exists('disable', $extra)) {
            $request->request->remove('disable');
        }

        // Newsletter-Änderungen so früh wie möglich ablehnen: nach dem onload und vor submit() (also vor den
        // onsubmit_callbacks, die z. B. Nominatim aufrufen); nach dem Speichern noch einmal.
        $this->members->newsletterChanges($letters, $force);
        // Werte, die Contao speichern wird (nur geänderte), für die Prüfungen der eigenen Bundles und den Vergleich danach.
        $submit = [];
        $dc->beforeSubmit = function (array $values, bool $fieldErrors) use ($table, $before, $letters, $force, &$submit): void {
            $this->members->newsletterChanges($letters, $force);

            // Bei Widget-Fehlern speichert Contao nicht; deren Meldung hat Vorrang.
            if (!$fieldErrors) {
                $submit = $values;
                $this->autolink->assertWrite($table, $before, $values, $force);
                $this->memberEmail->assertNoPendingChange($table, $before, $values, $force);
            }
        };

        if (null !== $plan) {
            foreach ($plan['post'] as $name => $value) {
                $request->request->set($name, $this->customElementPost($table, $name, $value, $plan['stored'][$name] ?? null));
            }

            $dc->requestedFields = [...array_keys($plain), ...array_keys($plan['post']), 'rsce_data'];
        }

        $dc->dryRun = $dryRun;
        $dc->forceSave = $forceSave;
        // Mails an Abonnenten: ohne --force sperren und zählen; wären welche ausgegangen, rollt der Konflikt alles zurück.
        $mailGuard = !$force && \in_array($table, self::MAIL_TABLES, true);
        $mailGuard && $this->mails->block();
        $siblings = $this->fallbackSiblings($table, $before);

        try {
            // Als Text wie aus der Backend-URL: Callbacks vergleichen strikt mit new_records (z. B. Auto-Artikel).
            $dc->edit((string) $id);
        } catch (DryRunStop) {
            // Probelauf: Widgets und save_callback sind gelaufen, submit() hat vor dem UPDATE angehalten.
            // Zurückrollen, weil Versions::initialize() oder create() schon geschrieben haben können.
            // disable geht unverändert mit (memberPost()); Contao vergleicht '' mit 0 als Text und hielte es für geändert.
            $changed = array_values(array_diff(array_keys($dc->pendingValues), ['tstamp'], \array_key_exists('disable', $extra) ? ['disable'] : []));

            if (!$forceSave) {
                $this->assertLeadSettings($table, $id, $changed, $force);
            }

            // Virtuelle Felder (5.7) zuerst aus der alten JSON-Spalte auflösen, dann die neuen Werte darüberlegen.
            $dropped = null === $plan ? [] : ['dropped' => $this->customElements->dropped((string) $type, $plan['merged'], $dc->pendingValues['rsce_data'] ?? $stored)];
            $letters = $this->newsletterResult($this->members->newsletterChanges($letters, $force));
            $this->assertNoMails($table, $mailGuard);

            $preview = $this->memberEmail->usernameMayChange($table, $before, $dc->pendingValues) ? ['side_effects' => ['username_may_change' => true]] : [];
            $pending = $dc->pendingValues + $this->reader->expandVirtual($table, $before);

            throw new DryRunRollback($this->result($table, $id, $changed, $pending, $before, true) + $dropped + $lost + $this->sideEffects($siblings) + $preview + $letters + $this->geocodingPreview($table, $values, $dc->pendingValues) + $this->warnings($request, $table, $plain, $pending));
        } catch (RedirectResponseException $e) {
            // Das Backend leitet nach erfolgreichem Speichern weiter. Eine Weiterleitung vor dem Abschluss
            // von submit() (z. B. aus einem save_callback) ist kein Erfolg.
            if (!$dc->submitted) {
                throw new AgentException('callback_response', 'A callback redirected before the record was saved: '.$e->getMessage());
            }

            $letters = $this->newsletterResult($this->members->newsletterChanges($letters, $force));
            $this->assertNoMails($table, $mailGuard);
            $after = $this->fetchRow($table, $id);
            // Vor dem Protokoll: ohne --force rollt der Konflikt alles zurück.
            $username = $this->memberEmail->usernameEffect($table, $id, $before, $submit, $after, $forceSave, $force);
            $changed = $this->changedFields($table, $before, $after);

            // Nach dem Speichern, in der Transaktion: der Konflikt rollt das UPDATE zurück (Neuanlage ausgenommen).
            if (!$forceSave) {
                $this->assertLeadSettings($table, $id, $changed, $force);
            }

            $this->log($operator, $forceSave ? 'created' : 'updated', $table, $id, $changed, [] === $orphans ? '' : ' dropping stored keys '.implode(', ', $orphans).' (--force)');
            // Was RSCE nicht gespeichert hat, obwohl es einen Wert hatte (dependsOn, Altschlüssel ohne Konfiguration).
            $dropped = null === $plan ? [] : ['dropped' => $this->customElements->dropped((string) $type, $plan['merged'], $after['rsce_data'] ?? null)];

            $this->wrote($table, $changed);
            // Den vom Bundle gesetzten Anmeldenamen (= E-Mail-Adresse) nur als Name in changed, nicht als Wert ausgeben.
            $result = self::withoutValues($this->result($table, $id, $changed, $after, $before, false), [] === $username || \array_key_exists('username', $values) ? [] : ['username']);

            return $result + $dropped + $lost + $this->sideEffects($siblings) + ([] === $username ? [] : ['side_effects' => $username]) + $letters + $this->warnings($request, $table, $plain, $this->reader->expandVirtual($table, $after));
        }

        throw new AgentException('validation', 'The record was not saved.', $dc->fieldErrors ?: ['_record' => $this->messages()]);
    }



    private function assertNoMails(string $table, bool $guarded): void
    {
        $mails = $this->mails->counts()['mails_triggered'];

        if ($guarded && 0 < $mails) {
            throw new AgentException('conflict', \sprintf('Saving this %s record would send %d mail(s) to subscribers (publishing a comment or adding a reply notifies them); nothing was saved or sent. Pass --force to save and send.', $table, $mails), ['mails' => (string) $mails]);
        }
    }

    /**
     * og_properties (numero2/contao-opengraph3): gelesene Liste {property, value} in die POST-Form des Widgets, geprüft gegen
     * den og_type, mit dem gespeichert wird (gesendet oder gespeichert). Ein og_type-Wechsel ohne og_properties, der
     * gespeicherte Zeilen außerhalb des neuen Typs ließe, ist ein Konflikt: das Backend verwirft sie beim nächsten Speichern.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $before
     *
     * @return array<string, mixed>
     */
    private function openGraphPost(string $table, int $id, array $values, array $before): array
    {
        $fields = array_keys(array_filter($GLOBALS['TL_DCA'][$table]['fields'] ?? [], static fn ($config): bool => \is_array($config) && OpenGraphProperties::applies($config)));

        if ([] === $fields) {
            return $values;
        }

        $sent = $values['og_type'] ?? null;
        $type = \array_key_exists('og_type', $values) ? (\is_scalar($sent) ? trim((string) self::browserValue((string) $sent)) : '') : (string) ($before['og_type'] ?? '');

        foreach ($fields as $field) {
            if (\array_key_exists($field, $values)) {
                $values[$field] = OpenGraphProperties::post($table, (string) $field, \in_array($field, $this->emptyObjects, true) ? new \stdClass() : $values[$field], $type, self::browserValue(...));
            } elseif (\array_key_exists('og_type', $values) && [] !== ($outside = OpenGraphProperties::outside($before[$field] ?? null, $type))) {
                throw new AgentException('conflict', \sprintf('%s.id=%d stores %s rows that og_type "%s" does not offer (%s); the backend would drop them on its next save. Send %s in the same update (as record:get returns it, without or with changed rows).', $table, $id, $field, $type, implode(', ', $outside), $field), [$field => 'outside_og_type']);
            }
        }

        return $values;
    }

    /**
     * Felder, die kein Agent schreibt, vor jedem Speichern (auch im Probelauf): Namen auf „token“ (Zugangsmerkmale setzt
     * nur das Backend) und Widgets, die die Bridge nicht bedienen kann (MultiColumnWizard, ohne Widget-Klasse).
     * Nicht über toPost(): RSCE postet gespeicherte Unterfelder (rsce_field_…token) unverändert mit.
     *
     * @param array<string, mixed> $values
     */
    /**
     * Felder aus agent_bridge.hidden_file_fields, die der Aufruf ausdrücklich setzt: für diesen Prozess als
     * Dateiauswahl (eine Datei) in jede Palette, damit DC_Table sie wie ein Backend-Feld prüft und speichert.
     * Nur Felder ohne inputType mit Spalte binary(16); alles andere ist ein Konfigurationsfehler.
     *
     * @param array<string, mixed> $values
     * @param array<string, true>  $exposed im ersten Aufruf eingehängte Felder (der zweite erkennt so einen neu aufgebauten Eintrag)
     */
    private function exposeHiddenFileFields(string $table, array $values, array &$exposed = []): void
    {
        $fields = array_intersect(array_map('strval', array_keys($values)), $this->hiddenFileFields[$table] ?? []);

        foreach ($fields as $field) {
            $config = &$GLOBALS['TL_DCA'][$table]['fields'][$field];

            if (!\is_array($config)) {
                throw new AgentException('invalid_input', \sprintf('agent_bridge.hidden_file_fields names %s.%s, which the DCA does not define.', $table, $field), [$field => 'unknown field']);
            }

            $selector = \in_array($field, (array) ($GLOBALS['TL_DCA'][$table]['palettes']['__selector__'] ?? []), true);

            // Zweiter Aufruf nach den onload_callbacks: schon eingehängt, solange kein Callback Widget, Einstellungen oder
            // Selektoren geändert hat (sonst schriebe das Widget Mehrfachwerte, Ordner oder UUID-Text in die Spalte).
            // Ohne Marker, aber schon eingehängt: ein Callback hat den Feldeintrag neu aufgebaut (exclude wäre verloren).
            if ((!($config['agentBridgeHidden'] ?? false) && isset($exposed[$field])) || (($config['agentBridgeHidden'] ?? false) && ($selector || isset($config['input_field_callback']) || 'fileTree' !== ($config['inputType'] ?? null) || !self::hasHiddenFileEval((array) ($config['eval'] ?? [])) || !self::isUuidColumn($config['sql'] ?? null)))) {
                throw new AgentException('invalid_input', \sprintf('A callback changed %s.%s after it was exposed (agent_bridge.hidden_file_fields).', $table, $field), [$field => 'not a hidden file field']);
            }

            // Entfernt ein Callback exclude, gälte das Feld wegen des gesetzten inputType als ausgeschlossen.
            if ($config['agentBridgeHidden'] ?? false) {
                $config['exclude'] ??= $config['agentBridgeExclude'];
            }

            if (!($config['agentBridgeHidden'] ?? false)) {
                // Ein Selektor holte über seine Subpalette weitere Felder in die Palette; ein input_field_callback ersetzte das Widget.
                if (isset($config['inputType']) || isset($config['input_field_callback']) || !self::isUuidColumn($config['sql'] ?? null) || $selector) {
                    throw new AgentException('invalid_input', \sprintf('agent_bridge.hidden_file_fields names %s.%s, but only fields without inputType or input_field_callback, with a binary(16) column and not a palette selector are allowed.', $table, $field), [$field => 'not a hidden file field']);
                }

                // Wie vor dem Einhängen: ohne inputType gilt ein Feld ohne exclude als nicht ausgeschlossen, mit inputType als
                // ausgeschlossen (DataContainer::isFieldExcluded()); in den Feldrechten der Gruppe steht es ohne inputType nie.
                $config['exclude'] = $config['agentBridgeExclude'] = DataContainer::isFieldExcluded($table, $field);
                $config['label'] ??= [$field, ''];
                $config['inputType'] = 'fileTree';
                $config['eval'] = self::HIDDEN_FILE_EVAL + ($config['eval'] ?? []);
                $config['agentBridgeHidden'] = true;
                $exposed[$field] = true;
            }

            unset($config);

            foreach ($GLOBALS['TL_DCA'][$table]['palettes'] ?? [] as $name => $palette) {
                if ('__selector__' !== $name && \is_string($palette) && !\in_array($field, preg_split('/[,;]/', $palette) ?: [], true)) {
                    $GLOBALS['TL_DCA'][$table]['palettes'][$name] = $palette.','.$field;
                }
            }
        }
    }

    /**
     * Contaos TableAccessVoter lässt Bearbeiten nur zu, wenn ein Feld der Tabelle exclude: false hat oder der Benutzer ein
     * Feldrecht der Tabelle besitzt. Das exclude: false eines eingehängten Felds darf dieses Tor nicht erst öffnen; deshalb vor
     * dem Einhängen wie der Voter prüfen.
     *
     * @param array<string, mixed> $values
     */
    private function assertHiddenFileFieldGate(string $table, array $values): void
    {
        $fields = array_intersect(array_map('strval', array_keys($values)), $this->hiddenFileFields[$table] ?? []);

        if ([] === $fields) {
            return;
        }

        // Selbst eingehängte Felder zählen nicht (ihr exclude: false stammt von der Bridge).
        foreach ($GLOBALS['TL_DCA'][$table]['fields'] ?? [] as $config) {
            if (!($config['agentBridgeHidden'] ?? false) && !($config['exclude'] ?? true)) {
                return;
            }
        }

        if (!System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELDS_OF_TABLE, $table)) {
            throw new AgentException('denied', \sprintf('The backend user may not edit any field of %s; agent_bridge.hidden_file_fields does not grant that.', $table), array_fill_keys(array_values($fields), 'excluded'));
        }
    }

    /**
     * Jede Einstellung aus HIDDEN_FILE_EVAL mit genau diesem Wert (Reihenfolge egal).
     *
     * @param array<string, mixed> $eval
     */
    private static function hasHiddenFileEval(array $eval): bool
    {
        foreach (self::HIDDEN_FILE_EVAL as $key => $value) {
            if (($eval[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Spalte für eine einzelne Datei-UUID: binary(16) als SQL-Text oder als Doctrine-Definition.
     */
    public static function isUuidColumn(mixed $sql): bool
    {
        if (\is_string($sql)) {
            return 1 === preg_match('/^binary\(16\)(\s|$)/i', trim($sql));
        }

        return \is_array($sql) && 'binary' === ($sql['type'] ?? null) && 16 === (int) ($sql['length'] ?? 0) && ($sql['fixed'] ?? false);
    }

    private function assertWritableFields(string $table, array $values): void
    {
        $denied = [];

        foreach (array_keys($values) as $field) {
            $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null;

            if (RecordReader::isSecretName((string) $field)) {
                $denied[$field] = 'secret';
            } elseif (\is_array($config) && RecordReader::unsupportedWidget($config)) {
                $denied[$field] = 'unsupported_widget';
            }
        }

        // Zeilenform vor DC_Table::create() prüfen (sonst liefen INSERT und oncreate_callback schon).
        foreach ($values as $field => $value) {
            if ([] === $denied && 'rowWizard' === ($GLOBALS['TL_DCA'][$table]['fields'][$field]['inputType'] ?? null)) {
                $this->rowWizardRows((string) $field, $GLOBALS['TL_DCA'][$table]['fields'][$field], $value);
            }
        }

        if ([] === $denied) {
            return;
        }

        $reasons = array_unique($denied);

        throw new AgentException('denied', \sprintf('Fields of %s cannot be written by agents: %s.%s%s Use the backend.', $table, implode(', ', array_keys($denied)), \in_array('secret', $reasons, true) ? ' Names ending in "token" hold secrets (never read or written by agents).' : '', \in_array('unsupported_widget', $reasons, true) ? ' Their input widget (multi-column wizard or a widget without class) is not supported yet.' : ''), $denied);
    }

    /**
     * RockSolid Custom Elements: RSCE speichert rsce_data nur aus einzeln geposteten rsce_field_*; ein gesendeter
     * Text würde zu {} (Datenverlust), ein Typwechsel auf rsce_* legt ein leeres Gerüst an, einer weg von rsce_* oder
     * zwischen Typen verwirft die Daten. Schreibbar ist rsce_data deshalb nur als Objekt (wie record:get es liefert) und
     * nur für rsce_*-Typen mit Konfiguration; Typwechsel bleiben gesperrt, rsce_field_* direkt ebenso. Gilt für jede
     * Tabelle (tl_content, tl_module, tl_form_field). Typerkennung über das Präfix wie RSCE selbst.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $before
     *
     * @return string|null RSCE-Typ, wenn rsce_data über das RSCE-Modul geschrieben wird (bei create immer), sonst null
     */
    private function assertCustomElementWrite(array $values, array $before, bool $create): string|null
    {
        foreach (array_keys($values) as $field) {
            if (str_starts_with((string) $field, 'rsce_field_')) {
                throw new AgentException('invalid_input', \sprintf('Field "%s" of RockSolid Custom Elements cannot be written directly; send rsce_data as an object, as record:get returns it.', $field));
            }
        }

        $old = (string) ($before['type'] ?? '');

        if (!\array_key_exists('type', $values)) {
            $new = $old;
        } elseif (null === $values['type'] || \is_scalar($values['type'])) {
            // Wie es gespeichert würde: null wird '' (scalarToPost), toPost() löst Entitäten wie der Browser auf, das Widget
            // trimmt (" rsce_x" → "rsce_x").
            $new = trim((string) self::browserValue(self::scalarToPost($values['type'])));
        } else {
            throw new AgentException('invalid_input', 'Field "type" expects a single value.');
        }

        if (!$create && $new !== $old && (str_starts_with($new, 'rsce_') || str_starts_with($old, 'rsce_'))) {
            throw new AgentException('invalid_input', \sprintf('Changing the type to or from RockSolid Custom Elements types (%s → %s) is not supported for agents; create a new element instead.', '' === $old ? '-' : $old, $new));
        }

        $type = $create ? $new : $old;
        $given = \array_key_exists('rsce_data', $values);

        if (!str_starts_with($type, 'rsce_')) {
            if ($given) {
                throw new AgentException('invalid_input', 'Field "rsce_data" of RockSolid Custom Elements only applies to rsce_* types.');
            }

            return null;
        }

        if (!$given && !$create) {
            return null; // Andere Felder: rsce_data wird nicht gepostet und bleibt unverändert.
        }

        if ($given && !\is_array($values['rsce_data'])) {
            throw new AgentException('invalid_input', 'Field "rsce_data" of RockSolid Custom Elements takes an object (as record:get returns it), not a JSON string; a string would be saved empty.');
        }

        if (null === $this->customElements->config($type)) {
            throw new AgentException('invalid_input', \sprintf('Type "%s" has no RockSolid Custom Elements configuration (rsce_*_config.php); its data cannot be written by agents, use the backend.', $type));
        }

        if ($given && [] !== ($secret = CustomElementData::secretPaths($values['rsce_data'], 'rsce_data', $this->customElements->config($type)['fields'] ?? []))) {
            throw new AgentException('denied', \sprintf('%s cannot be written by agents: names ending in "token" and password or hidden subfields hold secrets; omit them (stored values stay; a list with stored values cannot be changed by agents). Use the backend.', implode(', ', $secret)), array_fill_keys($secret, 'secret'));
        }

        // RSCE baut rsce_data bei jedem Speichern aus allen Unterfeldern neu; ein nicht unterstütztes Unterfeld ginge verloren.
        if ($this->customElements->hasUnsupportedWidget($type)) {
            throw new AgentException('denied', \sprintf('Type "%s" contains a field whose widget agents cannot write (multi-column wizard or widget without class); its rsce_data (and new elements of this type) only in the backend. Other fields stay writable.', $type), ['rsce_data' => 'unsupported_widget']);
        }

        return $type;
    }

    /**
     * POST-Wert eines RSCE-Feldes über toPost() mit der von RSCE gebauten DCA. Dateien auch als gelesenes Objekt
     * {uuid, path}; neu zugewiesene über fileTreeValue() mit Filemount-Prüfung, nur der unveränderte Wert desselben
     * Feldpfads ungeprüft (wie im Backend, auch eine nicht mehr vorhandene Datei).
     */
    private function customElementPost(string $table, string $name, mixed $value, mixed $stored): mixed
    {
        $config = $GLOBALS['TL_DCA'][$table]['fields'][$name] ?? null;

        if (null === $config) {
            throw new AgentException('invalid_input', \sprintf('RockSolid Custom Elements did not create field "%s".', $name));
        }

        if ('fileTree' === ($config['inputType'] ?? null)) {
            $value = self::fileReference($value);
            $multiple = (bool) ($config['eval']['multiple'] ?? false);

            // Unverändert: gleiche Form (einzeln Text, mehrfach Liste) und gleicher Wert wie gespeichert an diesem Pfad.
            if ($value === self::fileReference($stored) && ($multiple ? \is_array($value) && array_is_list($value) : \is_string($value)) && '' !== $value && [] !== $value) {
                return \is_array($value) ? implode(',', $value) : $value;
            }
        }

        return $this->toPost($table, [$name => $value], true)[$name];
    }

    /**
     * Wie DataContainer::row() (core:contao/classes/DataContainer.php:481-487): Tabelle global, Feld kann abwählen.
     *
     * @param array<string, mixed> $config
     */
    private static function usesRawRequestData(string $table, array $config): bool
    {
        $field = $config['eval']['useRawRequestData'] ?? null;

        return true === $field || (true === ($GLOBALS['TL_DCA'][$table]['config']['useRawRequestData'] ?? null) && false !== $field);
    }

    /**
     * Was der Browser für einen gespeicherten Wert zurückschickt: Widget::specialcharsValue() (core:contao/library/Contao/
     * Widget.php:1561, in 5.3 und 5.7 gleich, von Text-, Textarea-, Auswahl-, Radio-, Checkbox-, InputUnit-, Trbl- und
     * Wizard-Widgets benutzt) kodiert alles doppelt außer den neun &#NN; des Eingabefilters; der Browser dekodiert einmal.
     */
    private static function browserValue(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map(self::browserValue(...), $value);
        }

        if (!\is_string($value)) {
            return $value;
        }

        $html = str_replace(
            ['&amp;#35;', '&amp;#60;', '&amp;#62;', '&amp;#40;', '&amp;#41;', '&amp;#92;', '&amp;#61;', '&amp;#34;', '&amp;#39;'],
            ['&#35;', '&#60;', '&#62;', '&#40;', '&#41;', '&#92;', '&#61;', '&#34;', '&#39;'],
            StringUtil::specialchars($value, false, true),
        );

        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function fileReference(mixed $value): mixed
    {
        if (\is_array($value) && \array_key_exists('uuid', $value)) {
            return ($value['uuid'] ?? '') ?: ($value['path'] ?? '');
        }

        return \is_array($value) && array_is_list($value) ? array_map(self::fileReference(...), $value) : $value;
    }

    /**
     * Hinweise nach dem Speichern, der Datensatz ist wie im Backend gespeichert: contao_messages = Fehlermeldungen, die
     * Callbacks per Message::addError() für die Folgeseite hinterlegt haben (z. B. fehlgeschlagenes Geocoding);
     * emptied_fields = gesendete, nicht leere Felder, die danach leer sind (z. B. ein Widget verwirft einen unbekannten Wert).
     *
     * @param array<string, mixed> $sent
     * @param array<string, mixed> $row  gespeicherter (bzw. im Probelauf zu speichernder) Stand, virtuelle Felder aufgelöst
     *
     * @return array<string, array<string, list<string>>>
     */
    private function warnings(Request $request, string $table, array $sent, array $row): array
    {
        $messages = [];
        $session = $request->getSession();

        foreach ($session instanceof FlashBagAwareSessionInterface ? $session->getFlashBag()->peekAll() : [] as $type => $list) {
            if (str_starts_with((string) $type, 'contao.') && str_ends_with((string) $type, '.error')) {
                foreach ((array) $list as $message) {
                    if ('' !== $text = trim(html_entity_decode(strip_tags((string) $message), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) {
                        $messages[] = $text;
                    }
                }
            }
        }

        $emptied = [];

        foreach ($sent as $field => $value) {
            $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? [];

            // Nur gespeicherte Spalten. Einzelne Checkboxen nicht: dort setzt meist ein Callback einen Auslöser zurück
            // (z. B. maplibre_regeocode, dirRegeocode); ein Widget verwirft „an“ nicht.
            if (!\array_key_exists($field, $row) || ('checkbox' === ($config['inputType'] ?? null) && !($config['eval']['multiple'] ?? false))) {
                continue;
            }

            if (!self::sentEmpty($value) && DcAgent::isEmpty($row[$field], $config)) {
                $emptied[] = (string) $field;
            }
        }

        $warnings = array_filter(['contao_messages' => array_values(array_unique($messages)), 'emptied_fields' => $emptied]);

        return [] === $warnings ? [] : ['warnings' => $warnings];
    }

    /**
     * Gesendet, aber ohne Inhalt: null, '', nur Leerzeichen, false, 0, '0' (eine abgewählte Checkbox) oder nur leere Einträge.
     */
    private static function sentEmpty(mixed $value): bool
    {
        if (\is_array($value)) {
            return [] === array_filter($value, static fn ($item): bool => !self::sentEmpty($item));
        }

        return \in_array($value, [null, false, 0, '0'], true) || (\is_string($value) && '' === trim($value));
    }

    /**
     * Notification Center: der save_callback an tl_nc_language.fallback nimmt der bisherigen Fallback-Sprache derselben
     * Nachricht den Fallback per SQL (ohne Version, ohne tstamp). Stand der Geschwister vor dem Speichern, für side_effects.
     *
     * @param array<string, mixed> $row
     *
     * @return array{int, array<int, array{language: string, fallback: bool}>}|null
     */
    private function fallbackSiblings(string $table, array $row): array|null
    {
        if ('tl_nc_language' !== $table) {
            return null;
        }

        return [(int) $row['pid'], $this->languages((int) $row['pid'], (int) $row['id'])];
    }

    /**
     * Geänderte Geschwister nach dem Speichern (auch im Probelauf vor dem Rollback), damit der Agent zurückstellen kann.
     *
     * @param array{int, array<int, array{language: string, fallback: bool}>}|null $siblings
     *
     * @return array<string, mixed>
     */
    private function sideEffects(array|null $siblings): array
    {
        if (null === $siblings) {
            return [];
        }

        [$pid, $before] = $siblings;
        $effects = [];

        foreach ($this->languages($pid, null) as $id => $now) {
            if (isset($before[$id]) && $before[$id]['fallback'] !== $now['fallback']) {
                $effects[] = ['table' => 'tl_nc_language', 'id' => $id, 'language' => $now['language'], 'field' => 'fallback', 'old' => $before[$id]['fallback'], 'new' => $now['fallback'], 'versioned' => false];
            }
        }

        return ['side_effects' => $effects];
    }

    /**
     * Mitglieder: Felder, die das Backend-Formular immer mitsendet, der Agent aber nicht genannt hat (nicht in
     * requestedFields, also ohne Rechte- und Palettenpflicht). disable wie gespeichert, sonst vergleicht
     * Newsletter::updateAccount() null mit dem Kontostatus und schaltet Abos um (Newsletter.php:983); beim Anlegen
     * dirAlias leer, damit der save_callback von contao-member-directory den Alias erzeugt.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $values
     *
     * @return array<string, string>
     */
    private function memberPost(string $table, array $before, array $values, bool $create): array
    {
        if (MemberGuard::MEMBER !== $table) {
            return [];
        }

        $post = [];

        if (isset($GLOBALS['TL_DCA'][$table]['fields']['disable']) && !\array_key_exists('disable', $values)) {
            $post['disable'] = (string) ($before['disable'] ?? '');
        }

        if ($create && isset($GLOBALS['TL_DCA'][$table]['fields']['dirAlias']) && !\array_key_exists('dirAlias', $values)) {
            $post['dirAlias'] = '';
        }

        return $post;
    }

    /**
     * @param array<string, int> $changes
     *
     * @return array<string, object>
     */
    private function newsletterResult(array $changes): array
    {
        return [] === $changes ? [] : ['newsletter_changes' => (object) $changes];
    }

    /**
     * Probelauf: onsubmit_callbacks laufen nicht, also auch kein Geocoding von contao-member-directory. Vorab-Erkennung
     * aus den geänderten Adressfeldern; maßgeblich ist http_requests der echten Antwort.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $pending
     *
     * @return array<string, mixed>
     */
    private function geocodingPreview(string $table, array $values, array $pending): array
    {
        if (!$this->members->directory($table)) {
            return [];
        }

        $coordinates = MemberGuard::MEMBER === $table ? ['dirLatitude', 'dirLongitude'] : ['latitude', 'longitude'];
        $address = [] !== array_intersect(['street', 'postal', 'city', 'country'], array_keys($pending)) || \in_array($pending['dirRegeocode'] ?? null, [1, '1', true], true);
        $likely = $address && [] === array_intersect($coordinates, array_keys($values));

        return ['geocoding' => $likely ? 'likely' : 'unlikely', 'onsubmit_run' => false];
    }

    /**
     * @return array<int, array{language: string, fallback: bool}>
     */
    private function languages(int $pid, int|null $except): array
    {
        $languages = [];

        foreach ($this->connection->fetchAllAssociative('SELECT id, language, fallback FROM tl_nc_language WHERE pid = ? ORDER BY id', [$pid]) as $row) {
            if ((int) $row['id'] !== $except) {
                $languages[(int) $row['id']] = ['language' => (string) $row['language'], 'fallback' => (bool) $row['fallback']];
            }
        }

        return $languages;
    }

    /**
     * --ptable wählt nur das Backend-Modul; die Elterntabelle bestimmt Contao daraus. Weicht sie ab, wäre die Position falsch.
     */
    private function assertParentTable(DcAgent $dc, string|null $ptable): void
    {
        if (null !== $ptable && $dc->parentTable !== $ptable) {
            throw new AgentException('invalid_input', \sprintf('Parent table "%s" does not fit the backend module (expected "%s").', $ptable, $dc->parentTable));
        }
    }

    /**
     * Wurzelebene eines Baums (z. B. tl_node, tl_page) anlegen oder dorthin verschieben nur, wo das Backend „Einfügen in
     * die Wurzel“ anbietet (rootPaste, nach den onload_callbacks); ohne Position nur bei Bäumen, sonst bleibt eine Position Pflicht.
     *
     * @param array{into?: int, after?: int, before?: int} $position
     */
    private function assertRootAllowed(DcAgent $dc, string $table, array $position, int|null $mode, int $parentId): void
    {
        if (null === $mode || 0 !== $parentId) {
            return;
        }

        $tree = DataContainer::MODE_TREE === (int) ($GLOBALS['TL_DCA'][$table]['list']['sorting']['mode'] ?? 0);

        if ([] === $position && !$tree) {
            throw new AgentException('invalid_input', 'Exactly one of --into, --after or --before is required.');
        }

        if ($tree && !$dc->canPasteIntoRoot()) {
            throw new AgentException('denied', \sprintf('The backend user may not place records at the root of "%s".', $table));
        }
    }

    /**
     * Umschaltfeld wie im Backend: das Feld der Operation „toggle“, sonst das einzige Feld mit toggle/reverseToggle.
     * Bei News steht featured vor published; das erste Umschaltfeld wäre falsch.
     */
    private function toggleField(string $table): string
    {
        $fields = array_keys(array_filter($GLOBALS['TL_DCA'][$table]['fields'] ?? [], static fn ($config): bool => (bool) (($config['toggle'] ?? false) || ($config['reverseToggle'] ?? false))));
        parse_str(html_entity_decode((string) ($GLOBALS['TL_DCA'][$table]['list']['operations']['toggle']['href'] ?? '')), $params);
        $field = $params['field'] ?? (1 === \count($fields) ? $fields[0] : null);

        if (!\is_string($field) || !\in_array($field, $fields, true)) {
            throw new AgentException('invalid_input', \sprintf('Table "%s" has no unique visibility toggle field.', $table));
        }

        return $field;
    }

    /**
     * Wie die Schaltfläche im Backend: Wiederherstellen nur, wenn der Benutzer den Hauptdatensatz anlegen dürfte.
     * Gesperrte Tabellen (Backend-Benutzer) bleiben auch über tl_undo gesperrt.
     *
     * @param array<mixed> $data
     */
    private function assertUndoAllowed(string $fromTable, array $data): void
    {
        $blocked = array_intersect(array_keys($data), [...RecordReader::BLOCKED_TABLES, ...RecordReader::UNREADABLE_TABLES, ...array_keys(self::READ_ONLY_TABLES)]);

        if ([] !== $blocked) {
            throw new AgentException('denied', \sprintf('Records of table "%s" cannot be restored by agents.', implode('", "', $blocked)));
        }

        Controller::loadDataContainer($fromTable);
        $row = $data[$fromTable][0] ?? null;

        if (!\is_array($row) || !System::getContainer()->get('security.helper')->isGranted(ContaoCorePermissions::DC_PREFIX.$fromTable, new CreateAction($fromTable, $row))) {
            throw new AgentException('denied', \sprintf('The backend user may not restore this %s record.', $fromTable));
        }
    }

    /**
     * Alle wiederhergestellten Zeilen außer der Hauptzeile (die prüft assertUndoAllowed() vorab) müssen CreateAction bestehen;
     * Contaos undo() fügt sie sonst ungeprüft ein.
     *
     * @param array<mixed> $data
     */
    private function assertRestoredRowsAllowed(string $fromTable, array $data): void
    {
        $security = System::getContainer()->get('security.helper');

        foreach ($data as $table => $rows) {
            Controller::loadDataContainer((string) $table);
            // Zurückholen ist kein Anlegen: ab Contao 5.7 lehnt der Voter CreateAction bei closed ab, das träfe sonst Kindzeilen
            // geschlossener Tabellen (Anmeldungen eines Termins), deren Hauptzeile der Benutzer zurückholen darf.
            unset($GLOBALS['TL_DCA'][$table]['config']['closed'], $GLOBALS['TL_DCA'][$table]['config']['notCreatable']);

            foreach (array_values((array) $rows) as $index => $row) {
                if (($table === $fromTable && 0 === $index) || (\is_array($row) && $security->isGranted(ContaoCorePermissions::DC_PREFIX.$table, new CreateAction((string) $table, $row)))) {
                    continue;
                }

                throw new AgentException('denied', \sprintf('The backend user may not restore a record of table "%s" contained in this undo entry; nothing was restored.', $table));
            }
        }
    }

    /**
     * undo() invalidiert nur tl_undo; ohne diese Tags zeigt die Seite den gelöschten Stand bis zum Cache-Ablauf.
     *
     * @param array<string, list<array<string, mixed>>> $data
     */
    private function invalidateRestored(array $data): void
    {
        foreach ($data as $table => $rows) {
            Controller::loadDataContainer($table);

            foreach ($rows as $row) {
                DcAgent::invalidateRecordTags($table, $row);
            }
        }
    }

    /**
     * Erst der Operator, dann jeder Datenbankzugriff: ein unbekannter Operator erfährt nichts über Tabellen und IDs.
     *
     * @return array<string, mixed>
     */
    private function prepare(string $operator, string $table, int $id): array
    {
        $this->backend->assertOperator($operator);
        $this->reader->assertTable($table);
        $this->assertWritable($table);

        // Ohne Spalte id (Suchindex) kein DC_Table; die DCA darf hier noch nicht geladen werden (erst im Backend-Request, inBackend()).
        if (!isset($this->connection->createSchemaManager()->listTableColumns($table)['id'])) {
            throw new AgentException('invalid_input', \sprintf('Table "%s" is not edited with DC_Table.', $table));
        }

        return $this->fetchRow($table, $id);
    }

    private function assertWritable(string $table): void
    {
        if (isset(self::READ_ONLY_TABLES[$table])) {
            throw new AgentException('denied', \sprintf('Table "%s" is read-only for agents (%s); change it in the backend.', $table, self::READ_ONLY_TABLES[$table]));
        }

        if (\in_array($table, RecordReader::UNREADABLE_TABLES, true)) {
            throw new AgentException('denied', \sprintf('Table "%s" holds copies of other records or tokens and is not writable by agents.', $table));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(string $table, int $id, bool $lock = false): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.$this->connection->quoteIdentifier($table).' WHERE id = ?'.($lock ? ' FOR UPDATE' : ''), [$id]);

        if (false === $row) {
            throw new AgentException('not_found', \sprintf('Record %s.id=%d does not exist.', $table, $id));
        }

        return $row;
    }

    /**
     * Optimistische Sperre: Schreiben nur, wenn der Datensatz seit dem Lesen (Fingerabdruck) unverändert ist.
     * Die Zeile bleibt bis zum Ende der Transaktion gesperrt.
     */
    private function assertFingerprint(string $table, int $id, string|null $ifMatch): void
    {
        if (null !== $ifMatch && $this->reader->fingerprint($this->fetchRow($table, $id, true)) !== $ifMatch) {
            throw new AgentException('conflict', \sprintf('Record %s.id=%d has changed since it was read (fingerprint mismatch).', $table, $id));
        }
    }

    /**
     * Einfügeposition in Contao-Begriffen: mode 1 = nach Datensatz pid, mode 2 = als erstes Kind von pid.
     * --into hängt ans Ende an, --before setzt hinter den Vorgänger (oder an den Anfang).
     *
     * @param array{into?: int, after?: int, before?: int} $position
     *
     * Tabellen ohne Elternspalte (z. B. tl_member, tl_theme) legen ohne Position an: mode und pid sind dann null.
     *
     * @return array{int|null, int|null, string|null, int} mode, pid für die Query, Elterntabelle, ID des Eltern-Datensatzes
     */
    private function resolvePosition(string $table, array $position, string|null $ptable): array
    {
        $quoted = $this->connection->quoteIdentifier($table);
        $columns = $this->connection->createSchemaManager()->listTableColumns($table);
        $hasPtable = isset($columns['ptable']);
        $hasSorting = isset($columns['sorting']);

        if (!isset($columns['pid'])) {
            if ([] !== $position) {
                throw new AgentException('invalid_input', \sprintf('Table "%s" has no parent records; omit --into, --after and --before.', $table));
            }

            return [null, null, $ptable, 0];
        }

        // Ohne Position: Wurzelebene (ans Ende); ob die Tabelle ein Baum ist und Wurzeln erlaubt, prüft create() mit DCA.
        if ([] === $position && !$hasPtable && $hasSorting) {
            $last = $this->connection->fetchOne("SELECT id FROM $quoted WHERE pid = 0 ORDER BY sorting DESC, id DESC LIMIT 1");

            return false === $last ? [DataContainer::PASTE_INTO, 0, $ptable, 0] : [DataContainer::PASTE_AFTER, (int) $last, $ptable, 0];
        }

        if (1 !== \count($position)) {
            throw new AgentException('invalid_input', 'Exactly one of --into, --after or --before is required.');
        }

        if (isset($position['after']) || isset($position['before'])) {
            if (!$hasSorting) {
                throw new AgentException('invalid_input', \sprintf('Table "%s" is not sorted manually; use --into.', $table));
            }

            $sibling = $this->fetchRow($table, (int) ($position['after'] ?? $position['before']));
            $ptable = $hasPtable ? (string) $sibling['ptable'] : $ptable;

            if (isset($position['after'])) {
                return [DataContainer::PASTE_AFTER, (int) $sibling['id'], $ptable, (int) $sibling['pid']];
            }

            $previous = $this->connection->fetchOne(
                "SELECT id FROM $quoted WHERE pid = ? AND sorting < ?".($hasPtable ? ' AND ptable = ?' : '').' ORDER BY sorting DESC LIMIT 1',
                $hasPtable ? [$sibling['pid'], $sibling['sorting'], $ptable] : [$sibling['pid'], $sibling['sorting']],
            );

            return false === $previous ? [DataContainer::PASTE_INTO, (int) $sibling['pid'], $ptable, (int) $sibling['pid']] : [DataContainer::PASTE_AFTER, (int) $previous, $ptable, (int) $sibling['pid']];
        }

        // Inhaltselemente hängen standardmäßig an Artikeln; andere Tabellen mit dynamischer Elterntabelle brauchen --ptable.
        $ptable ??= 'tl_content' === $table ? 'tl_article' : null;

        if ($hasPtable && null === $ptable) {
            throw new AgentException('invalid_input', 'Option --ptable is required for this table.');
        }

        if (!$hasSorting) {
            return [DataContainer::PASTE_INTO, (int) $position['into'], $ptable, (int) $position['into']];
        }

        $last = $this->connection->fetchOne(
            "SELECT id FROM $quoted WHERE pid = ?".($hasPtable ? ' AND ptable = ?' : '').' ORDER BY sorting DESC LIMIT 1',
            $hasPtable ? [$position['into'], $ptable] : [$position['into']],
        );

        return false === $last ? [DataContainer::PASTE_INTO, (int) $position['into'], $ptable, (int) $position['into']] : [DataContainer::PASTE_AFTER, (int) $last, $ptable, (int) $position['into']];
    }

    /**
     * Palettenschalter (z. B. type) gehören schon in create(): Rechteprüfung und Standardwerte hängen davon ab.
     * Nur Auswahlfelder; create() schreibt die Werte ungeprüft, eine leere Checkbox wäre in einer Boolean-Spalte ungültig.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function selectorValues(string $table, array $values): array
    {
        $selectors = array_filter(
            array_flip($GLOBALS['TL_DCA'][$table]['palettes']['__selector__'] ?? []),
            static fn (string $field): bool => \in_array($GLOBALS['TL_DCA'][$table]['fields'][$field]['inputType'] ?? null, ['select', 'radio'], true),
            ARRAY_FILTER_USE_KEY,
        );

        return array_map(self::scalarToPost(...), array_filter(array_intersect_key($values, $selectors), static fn ($value) => is_scalar($value)));
    }

    /**
     * UUID-Texte einer gespeicherten fileTree-Spalte (binär einzeln oder serialisierte Liste); diese Dateien prüft
     * toPost() nicht gegen die Filemounts, damit ein unverändert mitgesendeter Wert nicht scheitert.
     *
     * @return list<string>
     */
    private static function storedUuids(mixed $raw): array
    {
        $items = \is_string($raw) && str_starts_with($raw, 'a:') ? StringUtil::deserialize($raw, true) : [$raw];

        return array_values(array_map(StringUtil::binToUuid(...), array_filter($items, static fn ($bin): bool => \is_string($bin) && 16 === \strlen($bin))));
    }

    /**
     * JSON-Werte in das Format, das die Backend-Widgets per POST erwarten.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $stored gespeicherte Zeile (Dateien darin prüft die Filemount-Prüfung nicht erneut)
     *
     * @return array<string, mixed>
     */
    private function toPost(string $table, array $values, bool $checkFileMounts = false, array $stored = []): array
    {
        $post = [];

        foreach ($values as $field => $value) {
            $config = $GLOBALS['TL_DCA'][$table]['fields'][$field] ?? null;

            if (null === $config) {
                throw new AgentException('unknown_field', \sprintf('Field "%s.%s" does not exist.', $table, $field), [$field => 'unknown']);
            }

            if (\in_array($field, self::BLOCKED_FIELDS, true) || 'password' === ($config['inputType'] ?? null)) {
                throw new AgentException('denied', \sprintf('Field "%s.%s" cannot be written by update.', $table, $field), [$field => 'blocked']);
            }

            // Wie der Browser: Contao kodiert beim Speichern " ' < > # ( ) = \ als &#NN; (Input::encodeInput, nicht
            // idempotent: aus &#34; würde &&#35;34;). Das Formular gibt den Wert so aus, dass der Browser genau diese
            // Entitäten auflöst und alle anderen (&amp; &copy; …) wörtlich zurückschickt; dasselbe hier. Felder mit
            // useRawRequestData liest Contao ungefiltert aus dem Request: dort nie auflösen (sonst würde &lt;script&gt; zu Markup).
            // og_properties kodiert OpenGraphProperties::post() schon je Unterfeld.
            if (!self::usesRawRequestData($table, $config) && !OpenGraphProperties::applies($config)) {
                $value = self::browserValue($value);
            }

            $rgxp = $config['eval']['rgxp'] ?? null;

            // Datumsfelder: Zeitstempel in das konfigurierte Eingabeformat umwandeln, Zeichenketten unverändert lassen.
            if (\is_int($value) && \in_array($rgxp, ['date', 'time', 'datim'], true)) {
                $value = Date::parse(Config::get($rgxp.'Format'), $value);
            }

            // Dateiauswahl: UUID oder Pfad files/…; unbekannte Dateien lehnt die Bridge ab, bevor Contao speichert.
            if ('fileTree' === ($config['inputType'] ?? null)) {
                $value = $this->files->fileTreeValue((string) $field, $value, (bool) ($config['eval']['multiple'] ?? false), $checkFileMounts, self::storedUuids($stored[$field] ?? null));
            }

            if (\is_array($value) && (\in_array($config['inputType'] ?? null, self::LIST_AS_STRING_WIDGETS, true) || isset($config['eval']['fieldType']))) {
                $value = implode(',', $value);
            }

            // Zeilen-Assistenten ohne Zeilen: record:get liefert null (Spalte NULL) oder ''; validate() verlangt eine Liste
            // (array_values(), TypeError). Das Backend schickt dann keine Zeile und speichert a:0:{}.
            // rootPageDependentSelect (5.3): save_callback verlangt string, bekäme sonst null (TypeError, Matrix L1b 06.10.2026).
            if (\in_array($config['inputType'] ?? null, ['keyValueWizard', 'optionWizard', 'rootPageDependentSelect'], true) && (null === $value || '' === $value)) {
                $value = [];
            }

            // Der Zeilen-Assistent (5.7) liest die Zeilenzahl aus einem eigenen Schlüssel.
            if ('rowWizard' === ($config['inputType'] ?? null)) {
                $value = $this->rowWizardRows((string) $field, $config, $value);
                $value += ['_rows' => array_fill(0, \count($value), '1')];
            }

            // Leere Bildgröße: record:get liefert '', das Formular schickt drei leere Felder; '' brächte das Widget zum Absturz
            // („Cannot assign an empty string to a string offset“).
            if ('imageSize' === ($config['inputType'] ?? null) && ('' === $value || null === $value)) {
                $value = ['', '', ''];
            }

            // Widgets ohne Listenform: Widget::validator() prüft bei einem Array nur die Einträge (auch [] umgeht Pflichtfelder),
            // DC_Table serialisiert es dann (a:0:{} im Textfeld, falscher Wert in einer Checkbox).
            if (\is_array($value) && \in_array($config['inputType'] ?? null, ['text', 'textarea', 'select', 'radio', 'radioTable', 'checkbox'], true) && !($config['eval']['multiple'] ?? false)) {
                throw new AgentException('invalid_input', \sprintf('Field "%s.%s" expects a single value, not a list.', $table, $field), [$field => 'invalid']);
            }

            $post[$field] = self::scalarToPost($value);
        }

        return $post;
    }

    /**
     * Zeilen eines rowWizard streng prüfen, bevor Contao etwas anlegt: das Widget verwirft unbekannte Spalten und Spalten
     * ohne Eingabefeld still, nimmt Objekte mit Schlüsseln als Zeilen, speichert Arrays in Textzellen, prüft min/max nur im
     * Browser und bricht bei einem String mit TypeError ab (gemessen 05.10.2026, Contao 5.7). null oder ''
     * heißt keine Zeile (record:get liefert null für eine leere Spalte), {} wird abgelehnt; jede Zeile nennt jede Spalte.
     * Felder mit anderen als einfachen Spalten sperrt RecordReader::simpleRows() schon vorher. Datum und Zeit stehen als Text
     * im Format der Systemeinstellungen.
     *
     * @param array<string, mixed> $config
     *
     * @return list<array<string, mixed>>
     */
    private function rowWizardRows(string $field, array $config, mixed $value): array
    {
        if (null === $value || '' === $value) {
            $value = [];
        } elseif (!\is_array($value) || !array_is_list($value) || ([] === $value && \in_array($field, $this->emptyObjects, true))) {
            throw new AgentException('invalid_input', \sprintf('Field "%s" expects a list of rows (JSON array of objects).', $field), [$field => 'list of rows']);
        }

        $columns = RecordReader::rowColumns($config);
        $eval = $config['eval'] ?? [];
        $keys = [...array_keys($columns), ...(\in_array('enable', (array) ($eval['actions'] ?? []), true) ? ['enable'] : [])];
        [$min, $max] = [$eval['min'] ?? null, $eval['max'] ?? null];

        if ((null !== $min && \count($value) < $min) || (null !== $max && \count($value) > $max)) {
            throw new AgentException('invalid_input', \sprintf('Field "%s" takes %s to %s rows, %d given.', $field, $min ?? 0, $max ?? 'any number of', \count($value)), [$field => 'row count']);
        }

        foreach ($value as $i => $row) {
            if ($row instanceof \stdClass || !\is_array($row) || [] === $row || array_is_list($row)) {
                throw new AgentException('invalid_input', \sprintf('Row %d of field "%s" must be an object with the columns %s.', $i, $field, implode(', ', $keys)), [$field.'['.$i.']' => 'object']);
            }

            // Das Widget setzt jede nicht gesendete Spalte auf null: Teilzeilen löschten still.
            if ([] !== ($missing = array_diff($keys, array_keys($row)))) {
                throw new AgentException('invalid_input', \sprintf('Row %d of field "%s" lacks the columns %s; send every column (null for empty), as record:get returns them.', $i, $field, implode(', ', $missing)), [$field.'['.$i.']' => 'incomplete']);
            }

            foreach ($row as $column => $cell) {
                $path = $field.'['.$i.'].'.$column;

                if (!\in_array($column, $keys, true)) {
                    throw new AgentException('invalid_input', \sprintf('Field "%s" has no column "%s" (columns: %s).', $field, $column, implode(', ', $keys)), [$path => 'unknown']);
                }

                // Schalter „enable“: das Backend speichert "1" oder null (nicht gepostet); "" wäre eine stille Abweichung.
                if ('enable' === $column) {
                    if (!\in_array($cell, [null, true, false, '1', 1, '', 0, '0'], true)) {
                        throw new AgentException('invalid_input', \sprintf('Column "enable" of field "%s" takes "1" or null.', $field), [$path => 'switch']);
                    }

                    if (!\in_array($cell, [true, '1', 1], true)) {
                        unset($value[$i]['enable']);
                    }

                    continue;
                }

                // Einfache Checkbox wie der Schalter: aus heißt nicht posten (Backend speichert null, gepostetes "" bliebe "").
                if ('checkbox' === ($columns[$column]['inputType'] ?? null) && !($columns[$column]['eval']['multiple'] ?? false) && \in_array($cell, [null, false, '', 0, '0'], true)) {
                    unset($value[$i][$column]);

                    continue;
                }

                // Mehrfachwerte (Auswahl, Checkbox, Text mit size) nur als Liste; eine leere Liste füllt keine Pflichtzelle, die
                // das Unter-Widget sonst annähme.
                $multiple = (bool) ($columns[$column]['eval']['multiple'] ?? false);
                $scalar = static fn (mixed $v): bool => null === $v || \is_scalar($v);

                if ($multiple ? !(\is_array($cell) && array_is_list($cell) && array_filter($cell, $scalar) === $cell) && null !== $cell : !$scalar($cell)) {
                    throw new AgentException('invalid_input', \sprintf('Column "%s" of field "%s" takes %s.', $column, $field, $multiple ? 'a list of values' : 'a single value'), [$path => $multiple ? 'list' : 'scalar']);
                }

                if ($multiple && [] === array_filter((array) $cell, static fn ($v): bool => null !== $v && '' !== $v) && ($columns[$column]['eval']['mandatory'] ?? false)) {
                    throw new AgentException('invalid_input', \sprintf('Column "%s" of field "%s" is mandatory.', $column, $field), [$path => 'mandatory']);
                }
            }
        }

        return $value;
    }

    private static function scalarToPost(mixed $value): mixed
    {
        return match (true) {
            \is_array($value) => array_map(self::scalarToPost(...), $value),
            \is_bool($value) => $value ? '1' : '',
            null === $value => '',
            default => (string) $value,
        };
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string>
     */
    private function changedFields(string $table, array $before, array $after): array
    {
        // Virtuelle Felder (5.7) einzeln vergleichen statt ihrer gemeinsamen JSON-Spalte.
        [$before, $after] = [$this->reader->expandVirtual($table, $before), $this->reader->expandVirtual($table, $after)];
        $changed = array_filter($after, static fn ($value, $field) => $value !== ($before[$field] ?? null), ARRAY_FILTER_USE_BOTH);

        return array_values(array_diff(array_keys($changed), ['tstamp']));
    }

    /**
     * @param list<string> $changed
     */
    private function log(string $operator, string $action, string $table, int $id, array $changed, string $suffix = ''): void
    {
        $this->logger->info(\sprintf('contao-agent-bridge: operator "%s" %s %s.id=%d%s%s', $operator, $action, $table, $id, [] === $changed ? '' : ' ('.implode(', ', $changed).')', $suffix));
    }

    /**
     * @param list<string>         $changed
     * @param array<string, mixed> $row
     * @param array<string, mixed> $before
     *
     * @return array<string, mixed>
     */
    private function result(string $table, int $id, array $changed, array $row, array $before, bool $dryRun): array
    {
        $values = [];
        $expanded = $this->reader->expandVirtual($table, $row);

        // Verborgene Felder (Passwort-Hash, 2FA) nur als Name in changed, nie als Wert (z. B. nach version:restore).
        foreach ($changed as $field) {
            if (!$this->reader->isHidden($table, $field)) {
                $values[$field] = $this->reader->decodeField($table, $field, $expanded[$field] ?? null, $expanded);
            }
        }

        return [
            'table' => $table,
            'id' => $id,
            'changed' => $changed,
            // Beim Probelauf entsteht keine Version; der Fingerabdruck beschreibt dann den unveränderten Stand.
            'version' => $dryRun ? null : $this->latestVersion($table, $id),
            'fingerprint' => $this->reader->fingerprint($dryRun ? $before : $row),
            'values' => (object) $values,
            'dry_run' => $dryRun,
        ];
    }

    /**
     * @param list<string> $changed
     */
    private function wrote(string $table, array $changed): void
    {
        if ([] !== $changed) {
            $this->written[] = $table;
        }
    }

    /**
     * @param array<string, mixed> $result
     * @param list<string>         $fields
     *
     * @return array<string, mixed>
     */
    private static function withoutValues(array $result, array $fields): array
    {
        if ([] !== $fields) {
            $result['values'] = (object) array_diff_key((array) $result['values'], array_flip($fields));
        }

        return $result;
    }

    private function latestVersion(string $table, int $id): int|null
    {
        $version = $this->connection->fetchOne('SELECT MAX(version) FROM tl_version WHERE fromTable = ? AND pid = ?', [$table, $id]);

        return null === $version || false === $version ? null : (int) $version;
    }

    private function messages(): string
    {
        $messages = \Contao\Message::generateUnwrapped(null, true);

        return trim(html_entity_decode(strip_tags($messages), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: 'unknown reason';
    }
}

/**
 * @internal Trägt das Ergebnis des Probelaufs aus der Transaktion, die dabei zurückgerollt wird.
 */
final class DryRunRollback extends \RuntimeException
{
    /**
     * @param array<string, mixed> $result
     */
    public function __construct(public readonly array $result)
    {
        parent::__construct('dry run');
    }
}
