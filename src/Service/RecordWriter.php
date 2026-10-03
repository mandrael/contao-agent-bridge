<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Config;
use Contao\Controller;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\CreateAction;
use Contao\CoreBundle\Security\DataContainer\DeleteAction;
use Contao\DataContainer;
use Contao\Date;
use Contao\DC_Table;
use Contao\Message;
use Contao\StringUtil;
use Contao\System;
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
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Schreibt Datensätze über den Speicherweg des Backends (DC_Table): Widgets, save_callback, onsubmit_callback,
 * Versionen, Protokoll und Cache-Tags laufen wie bei einer Bearbeitung im Backend. Jede Aktion läuft in einer
 * Transaktion; bei Fehlern bleibt nichts gespeichert.
 */
class RecordWriter
{
    // Struktur ändert sich nur über create/move, nie über update.
    private const BLOCKED_FIELDS = ['id', 'pid', 'ptable', 'sorting', 'tstamp'];

    // Baum- und Auswahl-Widgets erwarten mehrere Werte kommagetrennt, nicht als Array; ebenso Picker von Erweiterungen,
    // die wie diese eval.fieldType tragen (z. B. nodePicker aus terminal42/contao-node).
    private const LIST_AS_STRING_WIDGETS = ['fileTree', 'pageTree', 'picker'];

    // Lesbar, aber für Agenten nie schreibbar (auch nicht über undo): Gateways tragen die Transport-Einstellungen jeder Mail.
    public const READ_ONLY_TABLES = ['tl_nc_gateway'];

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly BackendContext $backend,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly RecordReader $reader,
        private readonly FileReader $files,
        private readonly NotificationUsages $notifications,
    ) {
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    public function update(string $table, int $id, array $values, string $operator, bool $dryRun = false, string|null $ifMatch = null): array
    {
        $before = $this->prepare($operator, $table, $id);

        if ([] === $values) {
            throw new AgentException('invalid_input', 'No values given.');
        }

        return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'edit', 'id' => $id], function (Request $request) use ($table, $id, $values, $dryRun, $operator, $before, $ifMatch): array {
            $this->assertFingerprint($table, $id, $ifMatch);

            return $this->edit($request, $table, $id, $values, $before, $operator, $dryRun, false);
        });
    }

    /**
     * Sichtbarkeit über das Umschaltfeld der Tabelle (z. B. tl_content.invisible, tl_news.published), als normale Bearbeitung.
     *
     * @return array<string, mixed>
     */
    public function setVisibility(string $table, int $id, bool $visible, string $operator, bool $dryRun = false, string|null $ifMatch = null): array
    {
        $before = $this->prepare($operator, $table, $id);

        return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'edit', 'id' => $id], function (Request $request) use ($table, $id, $visible, $dryRun, $operator, $before, $ifMatch): array {
            $this->assertFingerprint($table, $id, $ifMatch);

            $field = $this->toggleField($table);
            $value = ($GLOBALS['TL_DCA'][$table]['fields'][$field]['reverseToggle'] ?? false) ? !$visible : $visible;

            return $this->edit($request, $table, $id, [$field => $value], $before, $operator, $dryRun, false);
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
    public function create(string $table, array $values, array $position, string|null $ptable, string $operator, bool $dryRun = false): array
    {
        $this->backend->assertOperator($operator);
        $this->reader->assertTable($table);
        $this->assertWritable($table);
        // Vor INSERT und oncreate_callback (auch im Probelauf): kein verbrauchter AUTO_INCREMENT, keine Wirkung nach außen.
        $this->assertNoCustomElementData($values, [], true);
        [$mode, $pid, $ptable, $parentId] = $this->resolvePosition($table, $position, $ptable);

        $query = array_filter(['act' => 'create', 'mode' => $mode, 'pid' => $pid], static fn ($value) => null !== $value);

        return $this->inBackend($operator, $table, $ptable, $parentId, $query, function (Request $request) use ($table, $values, $dryRun, $operator, $ptable, $position, $mode, $parentId): array {
            // Das Backend lädt die DCA für das Bearbeiten neu (zweiter Request). onload_callbacks des Anlegens, die die
            // DCA ohne Datensatz-ID umbauen (z. B. tl_faq ohne Metafelder), dürfen die Bearbeitung nicht prägen.
            // ponytail: Kopie nur dieser Tabelle; per PHP-Referenz geteilte Felder anderer Tabellen bleiben verändert
            // (kein Vanilla-Fall bekannt). Ausweg wäre ein zweiter Prozess für die Bearbeitung.
            $dca = $GLOBALS['TL_DCA'][$table];

            $dc = new DcAgent($table);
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
                $result = $this->edit($request, $table, $id, $values, $this->fetchRow($table, $id), $operator, $dryRun, true);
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
    public function move(string $table, int $id, array $position, string|null $ptable, string $operator, string|null $ifMatch = null): array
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

        return $this->inBackend($operator, $table, $ptable, $parentId, ['act' => 'cut', 'id' => $id, 'mode' => $mode, 'pid' => $pid], function () use ($table, $id, $operator, $before, $ifMatch, $ptable, $position, $mode, $parentId): array {
            $this->assertFingerprint($table, $id, $ifMatch);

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
            $this->log($operator, 'moved', $table, $id, $changed);

            return $this->result($table, $id, $changed, $after, $before, false);
        });
    }

    /**
     * Löschen wie im Backend: Kinder mit, Wiederherstellung über tl_undo. `cascade` nennt je Tabelle die Zahl der
     * mitgelöschten Zeilen (ohne den Datensatz selbst). Mit $dryRun läuft delete() samt Kaskade und wird zurückgerollt.
     * Löschschutz: eine verwendete Benachrichtigung (Formular, Modul, Termin …) nur mit $force (auch im Probelauf geprüft).
     *
     * @return array<string, mixed>
     */
    public function delete(string $table, int $id, string $operator, string|null $ifMatch = null, bool $dryRun = false, bool $force = false): array
    {
        $before = $this->prepare($operator, $table, $id);
        $guarded = NotificationUsages::TABLE === $table;

        if ($force && !$guarded) {
            throw new AgentException('invalid_input', \sprintf('Option --force only applies to tables with delete protection (%s).', NotificationUsages::TABLE));
        }

        return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'delete', 'id' => $id], function () use ($table, $id, $operator, $ifMatch, $dryRun, $force, $guarded): array {
            $this->assertFingerprint($table, $id, $ifMatch);
            $usages = $guarded ? $this->assertUnused($table, $id, $force) : null;

            $maxUndo = (int) $this->connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM tl_undo');

            $dc = new DcAgent($table);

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
            $extra = null === $usages ? [] : ['usages' => $usages];

            if ($dryRun) {
                throw new DryRunRollback(['table' => $table, 'id' => $id, 'deleted' => false, 'undo_id' => null, 'cascade' => (object) $cascade] + $extra + ['dry_run' => true]);
            }

            $this->log($operator, 'deleted', $table, $id, [], null === $usages || 0 === $usages ? '' : ' despite '.$usages.' usage(s) (--force)');

            return ['table' => $table, 'id' => $id, 'deleted' => true, 'undo_id' => $undo ? (int) $undo['id'] : null, 'cascade' => (object) $cascade] + $extra + ['dry_run' => false];
        });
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
    public function undo(int $undoId, string $operator): array
    {
        $this->backend->assertOperator($operator);

        $undo = $this->connection->fetchAssociative('SELECT fromTable, data FROM tl_undo WHERE id = ?', [$undoId]);

        if (false === $undo) {
            throw new AgentException('not_found', \sprintf('Undo entry %d does not exist.', $undoId));
        }

        return $this->inBackend($operator, 'tl_undo', null, 0, ['act' => 'undo', 'id' => $undoId], function () use ($undoId, $undo, $operator): array {
            $data = StringUtil::deserialize($undo['data'], true);
            $this->assertUndoAllowed($undo['fromTable'], $data);

            $dc = new DcAgent('tl_undo');

            try {
                $dc->undo();
            } catch (RedirectResponseException) {
                // undo() leitet nach der Wiederherstellung weiter.
            }

            if (false !== $this->connection->fetchOne('SELECT id FROM tl_undo WHERE id = ?', [$undoId])) {
                throw new AgentException('conflict', 'The records could not be restored (an ID is already in use).');
            }

            $restored = [];

            foreach ($data as $table => $rows) {
                $restored[$table] = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            }

            $this->invalidateRestored($data);
            $this->log($operator, 'restored undo entry', 'tl_undo', $undoId, []);

            return ['undo_id' => $undoId, 'restored' => $restored];
        });
    }

    /**
     * Setzt einen Datensatz auf eine gespeicherte Version zurück (wie „Version wiederherstellen“ im Backend).
     *
     * @return array<string, mixed>
     */
    public function restoreVersion(string $table, int $id, int $version, string $operator): array
    {
        $before = $this->prepare($operator, $table, $id);

        if (false === $this->connection->fetchOne('SELECT id FROM tl_version WHERE fromTable = ? AND pid = ? AND version = ?', [$table, $id, $version])) {
            throw new AgentException('not_found', \sprintf('Version %d of %s.id=%d does not exist.', $version, $table, $id));
        }

        return $this->inBackend($operator, $table, $before['ptable'] ?? null, (int) ($before['pid'] ?? 0), ['act' => 'edit', 'id' => $id], function (Request $request) use ($table, $id, $version, $operator, $before): array {
            $request->request->replace(['FORM_SUBMIT' => 'tl_version', 'version' => (string) $version]);

            try {
                (new DcAgent($table))->edit((string) $id);
            } catch (RedirectResponseException) {
                // Nach dem Wiederherstellen lädt das Backend die Seite neu.
            }

            // Versions::restore() fängt Datenbankfehler ab, meldet sie als Nachricht und lädt ebenfalls neu.
            if (Message::hasError()) {
                throw new AgentException('restore_failed', $this->messages());
            }

            $after = $this->fetchRow($table, $id);
            $changed = $this->changedFields($table, $before, $after);
            $this->log($operator, 'restored version '.$version.' of', $table, $id, $changed);

            return $this->result($table, $id, $changed, $after, $before, false);
        });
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

        // Wie Backend::getBackendModule(): Sprachdatei der Tabelle vor der DCA, sonst fehlen Labels (Warnungen in 5.3).
        System::loadLanguageFile('default');
        System::loadLanguageFile($table);
        Controller::loadDataContainer($table);

        if (DC_Table::class !== ($GLOBALS['TL_DCA'][$table]['config']['dataContainer'] ?? null)) {
            throw new AgentException('invalid_input', \sprintf('Table "%s" is not edited with DC_Table.', $table));
        }

        try {
            return $this->connection->transactional(static fn (): array => $work($request));
        } catch (DryRunRollback $e) {
            return $e->result;
        } catch (AccessDeniedException $e) {
            throw new AgentException('denied', $e->getMessage());
        } catch (RetryableException $e) {
            // Gleichzeitige Schreibvorgänge können sich in tl_version/tl_log sperren; der Rollback ist vollständig.
            throw new AgentException('conflict', 'Concurrent write was rolled back, retry the command: '.$e->getMessage());
        } catch (UniqueConstraintViolationException $e) {
            // z. B. undo, wenn eine Original-ID inzwischen wieder vergeben ist.
            throw new AgentException('conflict', 'A record with the same ID or unique value already exists: '.$e->getMessage());
        } catch (UnprocessableEntityHttpException $e) {
            throw new AgentException('invalid_input', $e->getMessage());
        }
    }

    /**
     * Bearbeiten über DC_Table::edit() mit POST wie aus dem Backend-Formular.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $before
     *
     * @return array<string, mixed>
     */
    private function edit(Request $request, string $table, int $id, array $values, array $before, string $operator, bool $dryRun, bool $forceSave): array
    {
        $this->assertNoCustomElementData($values, $before, $forceSave);

        $request->request->replace(['FORM_SUBMIT' => $table] + $this->toPost($table, $values));

        // Im Konstruktor laufen onload_callbacks; auch sie gehören in die Transaktion und unter die Rechteprüfung.
        $dc = new DcAgent($table);
        $dc->requestedFields = array_keys($values);
        $dc->dryRun = $dryRun;
        $dc->forceSave = $forceSave;
        $siblings = $this->fallbackSiblings($table, $before);

        try {
            // Als Text wie aus der Backend-URL: Callbacks vergleichen strikt mit new_records (z. B. Auto-Artikel).
            $dc->edit((string) $id);
        } catch (DryRunStop) {
            // Probelauf: Widgets und save_callback sind gelaufen, submit() hat vor dem UPDATE angehalten.
            // Zurückrollen, weil Versions::initialize() oder create() schon geschrieben haben können.
            $changed = array_values(array_diff(array_keys($dc->pendingValues), ['tstamp']));

            // Virtuelle Felder (5.7) zuerst aus der alten JSON-Spalte auflösen, dann die neuen Werte darüberlegen.
            throw new DryRunRollback($this->result($table, $id, $changed, $dc->pendingValues + $this->reader->expandVirtual($table, $before), $before, true) + $this->sideEffects($siblings));
        } catch (RedirectResponseException $e) {
            // Das Backend leitet nach erfolgreichem Speichern weiter. Eine Weiterleitung vor dem Abschluss
            // von submit() (z. B. aus einem save_callback) ist kein Erfolg.
            if (!$dc->submitted) {
                throw new AgentException('callback_response', 'A callback redirected before the record was saved: '.$e->getMessage());
            }

            $after = $this->fetchRow($table, $id);
            $changed = $this->changedFields($table, $before, $after);
            $this->log($operator, $forceSave ? 'created' : 'updated', $table, $id, $changed);

            return $this->result($table, $id, $changed, $after, $before, false) + $this->sideEffects($siblings);
        }

        throw new AgentException('validation', 'The record was not saved.', $dc->fieldErrors ?: ['_record' => $this->messages()]);
    }



    /**
     * RockSolid Custom Elements: RSCE speichert rsce_data nur aus einzeln geposteten rsce_field_*; ein gesendetes
     * rsce_data wird zu {} (Datenverlust), ein Typwechsel auf rsce_* legt ein leeres Gerüst an, einer weg von rsce_*
     * oder zwischen Typen verwirft die Daten beim nächsten Speichern. Bis zum RSCE-Modul alles davon ablehnen, für jede
     * Tabelle (tl_content, tl_module, tl_form_field). Andere Felder, visibility, move, undo und version:restore lassen
     * rsce_data unberührt. Typerkennung über das Präfix wie RSCE selbst.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $before
     */
    private function assertNoCustomElementData(array $values, array $before, bool $create): void
    {
        foreach (array_keys($values) as $field) {
            if ('rsce_data' === $field || str_starts_with((string) $field, 'rsce_field_')) {
                throw new AgentException('invalid_input', \sprintf('Field "%s" of RockSolid Custom Elements cannot be written by agents yet (it would be saved empty); edit it in the backend.', $field));
            }
        }

        $old = (string) ($before['type'] ?? '');

        if (!\array_key_exists('type', $values)) {
            $new = $old;
        } elseif (null === $values['type'] || \is_scalar($values['type'])) {
            // Wie es gespeichert würde: null wird '' (scalarToPost), das Widget trimmt (" rsce_x" → "rsce_x").
            $new = trim((string) self::scalarToPost($values['type']));
        } else {
            throw new AgentException('invalid_input', 'Field "type" expects a single value.');
        }

        if (($create && str_starts_with($new, 'rsce_')) || ($new !== $old && (str_starts_with($new, 'rsce_') || str_starts_with($old, 'rsce_')))) {
            throw new AgentException('invalid_input', \sprintf('Creating RockSolid Custom Elements or changing the type to or from one (%s → %s) is not supported for agents yet; use the backend.', '' === $old || $create ? '-' : $old, $new));
        }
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
        $blocked = array_intersect(array_keys($data), [...RecordReader::BLOCKED_TABLES, ...self::READ_ONLY_TABLES]);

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

        return $this->fetchRow($table, $id);
    }

    private function assertWritable(string $table): void
    {
        if (\in_array($table, self::READ_ONLY_TABLES, true)) {
            throw new AgentException('denied', \sprintf('Table "%s" is read-only for agents (transport settings of every mail); change it in the backend.', $table));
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
        if (null !== $ifMatch && RecordReader::fingerprint($this->fetchRow($table, $id, true)) !== $ifMatch) {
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
     * JSON-Werte in das Format, das die Backend-Widgets per POST erwarten.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function toPost(string $table, array $values): array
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

            $rgxp = $config['eval']['rgxp'] ?? null;

            // Datumsfelder: Zeitstempel in das konfigurierte Eingabeformat umwandeln, Zeichenketten unverändert lassen.
            if (\is_int($value) && \in_array($rgxp, ['date', 'time', 'datim'], true)) {
                $value = Date::parse(Config::get($rgxp.'Format'), $value);
            }

            // Dateiauswahl: UUID oder Pfad files/…; unbekannte Dateien lehnt die Bridge ab, bevor Contao speichert.
            if ('fileTree' === ($config['inputType'] ?? null)) {
                $value = $this->files->fileTreeValue((string) $field, $value, (bool) ($config['eval']['multiple'] ?? false));
            }

            if (\is_array($value) && (\in_array($config['inputType'] ?? null, self::LIST_AS_STRING_WIDGETS, true) || isset($config['eval']['fieldType']))) {
                $value = implode(',', $value);
            }

            // Der Zeilen-Assistent (5.7) liest die Zeilenzahl aus einem eigenen Schlüssel.
            if (\is_array($value) && 'rowWizard' === ($config['inputType'] ?? null)) {
                $value = array_values($value) + ['_rows' => array_fill(0, \count($value), '1')];
            }

            $post[$field] = self::scalarToPost($value);
        }

        return $post;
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
                $values[$field] = $this->reader->decodeField($table, $field, $expanded[$field] ?? null);
            }
        }

        return [
            'table' => $table,
            'id' => $id,
            'changed' => $changed,
            // Beim Probelauf entsteht keine Version; der Fingerabdruck beschreibt dann den unveränderten Stand.
            'version' => $dryRun ? null : $this->latestVersion($table, $id),
            'fingerprint' => RecordReader::fingerprint($dryRun ? $before : $row),
            'values' => (object) $values,
            'dry_run' => $dryRun,
        ];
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
