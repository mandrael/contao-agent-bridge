<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Backend;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\Database;
use Contao\DataContainer;
use Contao\DC_Table;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Exception\RetryableException;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * DC_Table mit Kontrollpunkten für Agenten. Der Speicherweg selbst bleibt der des Backends; geprüft wird nur
 * vor submit(), damit bei Ablehnung und Probelauf weder UPDATE noch onsubmit_callback noch Cache-Invalidierung laufen
 * (Ausnahme: FULL_DRY_RUN_TABLES).
 */
class DcAgent extends DC_Table
{
    /**
     * Tabellen, deren onsubmit_callback Folgen hat, die der Probelauf zeigen muss (Warteliste: Nachrücken mit Mail;
     * Kommentar: eine Antwort benachrichtigt die Abonnenten).
     * Hier läuft submit() im Probelauf vollständig; die Transaktion wird danach zurückgerollt, Mails verwirft der
     * MailCounter. ponytail: nur diese Tabelle; weitere Tabellen mit folgenreichem onsubmit bei Bedarf hier ergänzen.
     * Nebenwirkung: Cache-Tags dieser Datensätze werden auch im Probelauf invalidiert (nur ein Cache-Fehltreffer).
     */
    public const FULL_DRY_RUN_TABLES = ['tl_event_registration', 'tl_comments'];

    /** @var list<string> Felder, die der Aufrufer schreiben will */
    public array $requestedFields = [];

    public bool $dryRun = false;

    public bool $forceSave = false;

    /** @var list<string> Felder der aktiven Palette, die das Backend gerendert hat */
    public array $paletteFields = [];

    /** @var list<string> Felder, deren Widget fehlerfrei validiert hat */
    public array $processedFields = [];

    /** @var array<string, string> */
    public array $fieldErrors = [];

    /** @var array<string, mixed> Werte, die submit() schreiben würde (nur beim Probelauf gefüllt) */
    public array $pendingValues = [];

    public bool $submitted = false;

    /** @var \Closure(array<string, mixed>, bool): mixed|null Prüfung nach den Feldern und vor dem Speichern (wirft bei Ablehnung); erhält die zu speichernden Werte und ob Widget-Fehler vorliegen */
    public \Closure|null $beforeSubmit = null;

    private \Throwable|null $fatal = null;

    /**
     * Muster-Datensatz für options_callbacks, die ohne gespeicherten Datensatz laufen (describe).
     *
     * @param array<string, mixed> $row
     */
    public function setActiveRecord(array $row): void
    {
        $this->objActiveRecord = (object) $row;
    }

    /**
     * Löschplan wie DC_Table::delete() (Baum ohne ptable: alle Nachfahren derselben Tabelle, dann je ID die ctable-Kinder),
     * nur lesend, vor jedem Schreiben und jedem ondelete_callback.
     *
     * @return array<string, list<int|string>>
     */
    public function deletePlan(int $id): array
    {
        $db = Database::getInstance();
        $plan = [$this->strTable => [$id]];

        if (!$this->ptable && self::MODE_TREE === ($GLOBALS['TL_DCA'][$this->strTable]['list']['sorting']['mode'] ?? null) && $db->fieldExists('pid', $this->strTable)) {
            $plan[$this->strTable] = [$id, ...$db->getChildRecords($id, $this->strTable)];
        }

        if (!empty($this->ctable)) {
            foreach ($plan[$this->strTable] as $child) {
                $this->deleteChildren($this->strTable, $child, $plan);
            }
        }

        return $plan;
    }

    /**
     * Wie die Schaltfläche „Einfügen in die Wurzel“ im Baum (rootPaste nach den onload_callbacks).
     */
    public function canPasteIntoRoot(): bool
    {
        return (bool) $this->rootPaste;
    }

    /**
     * Nach erfolgreichem Speichern leitet das Backend per reload() weiter, also mit einer Ausnahme.
     * Die ID kommt im Backend als Text aus der URL; so vergleichen auch die Callbacks.
     *
     * @param int|string|null $intId
     *
     * @throws RedirectResponseException
     * @throws DryRunStop
     */
    public function edit($intId = null, $ajaxId = null)
    {
        return parent::edit($intId, $ajaxId);
    }

    /**
     * @throws RedirectResponseException
     */
    public function create($set = [])
    {
        parent::create($set);
    }

    /**
     * @throws RedirectResponseException
     */
    public function undo()
    {
        parent::undo();
    }

    protected function row()
    {
        $this->paletteFields[] = $this->strField;
        $html = parent::row();

        if (preg_match('~<p class="tl_error tl_tip">(.*?)</p>~s', (string) $html, $m)) {
            $this->fieldErrors[$this->strField] = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $html;
    }

    protected function save($varValue)
    {
        $this->processedFields[] = $this->strField;

        try {
            parent::save($varValue);
        } catch (AccessDeniedException|RetryableException $e) {
            // row() würde daraus einen Widget-Fehler machen; Verweigerung und Konflikt behalten ihren eigenen Code.
            $this->fatal ??= $e;

            throw $e;
        }
    }

    protected function submit()
    {
        if (null !== $this->fatal) {
            throw $this->fatal;
        }

        if (null !== $this->beforeSubmit) {
            ($this->beforeSubmit)($this->arrSubmit, [] !== $this->fieldErrors);
        }

        if ([] === $this->fieldErrors) {
            $this->assertAllFieldsProcessed();

            if ($this->forceSave) {
                $this->assertMandatoryFields();
            }

            // Neu angelegter Datensatz (tstamp=0): auch ohne geänderte Werte speichern, sonst bliebe er Entwurf,
            // im Frontend unsichtbar und ohne Version. parent::submit() setzt tstamp dann auf time().
            if ($this->forceSave && [] === $this->arrSubmit) {
                $this->arrSubmit['tstamp'] = time();
            }

            if ($this->dryRun) {
                $this->pendingValues = $this->arrSubmit;
                $this->denyAccessUnlessGranted(ContaoCorePermissions::DC_PREFIX.$this->strTable, new UpdateAction($this->strTable, $this->getCurrentRecord(), $this->arrSubmit));

                if (!\in_array($this->strTable, self::FULL_DRY_RUN_TABLES, true)) {
                    throw new DryRunStop();
                }
            }
        }

        parent::submit();

        // noReload setzen Widget-Fehler und Ausnahmen im onbeforesubmit_callback; dann wurde nichts gespeichert.
        $this->submitted = !$this->noReload;

        // Vollständiger Probelauf: UPDATE und onsubmit_callback sind gelaufen; der Aufrufer rollt zurück.
        if ($this->dryRun && $this->submitted) {
            throw new DryRunStop();
        }
    }

    /**
     * Das Backend-Formular schickt alle Felder der Palette mit, der Agent nur die genannten. Ein ausgelassenes
     * Pflichtfeld würde Contao deshalb nicht prüfen; beim Anlegen holen wir das nach.
     */
    private function assertMandatoryFields(): void
    {
        $current = $this->getCurrentRecord() ?? [];
        $missing = [];

        foreach (array_diff(array_unique($this->paletteFields), $this->requestedFields) as $field) {
            // RSCE-Felder: Platzhalter (__rsce_dummy__), verborgene (dependsOn) und Einträge bis minItems postet das Backend
            // nicht; jedes sichtbare Feld postet RecordWriter selbst (leer als ''), dort prüft das Widget die Pflicht.
            if (str_starts_with($field, 'rsce_field_')) {
                continue;
            }

            $config = $GLOBALS['TL_DCA'][$this->strTable]['fields'][$field] ?? [];

            if (($config['eval']['mandatory'] ?? false) && self::isEmpty($this->arrSubmit[$field] ?? $current[$field] ?? null, $config)) {
                $missing[] = $field;
            }
        }

        if ([] !== $missing) {
            throw new AgentException('validation', 'Mandatory fields are missing: '.implode(', ', $missing), array_fill_keys($missing, 'mandatory'));
        }
    }

    /**
     * ponytail: zusammengesetzte Widgets (inputUnit) gelten als gefüllt, sobald ein Teil gesetzt ist; die Einheit reicht.
     *
     * @param array<string, mixed> $config
     */
    public static function isEmpty(mixed $value, array $config): bool
    {
        $value = StringUtil::deserialize($value);

        if (\is_array($value)) {
            return [] === array_filter($value, static fn ($item) => '' !== $item && null !== $item);
        }

        // Verweise (Picker, Bäume, Fremdschlüssel) stehen ohne Auswahl auf 0; der Picker lehnt das als leer ab.
        $reference = \in_array($config['inputType'] ?? null, ['picker', 'pageTree', 'fileTree'], true) || isset($config['foreignKey']) || isset($config['relation']);

        return '' === (string) $value || ($reference && '0' === (string) $value);
    }

    /**
     * Cache-Tags eines beliebigen Datensatzes wie invalidateCacheTags(): Eltern-Tag, oninvalidate_cache_tags_callback
     * (z. B. Sitemap bei Seiten) und in 5.7 der Tag-Manager (Backend-Suche). undo() invalidiert selbst nur tl_undo.
     *
     * @param array<string, mixed> $row
     */
    public static function invalidateRecordTags(string $table, array $row): void
    {
        // ponytail: Instanz ohne Konstruktor, der Datensatz, Rechte und onload_callbacks laden würde;
        // invalidateCacheTags() und seine Callbacks brauchen Tabelle, ID, aktiven Datensatz und die Elterntabelle.
        $dc = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $dc->strTable = $table;
        $dc->intId = (int) $row['id'];
        $dc->objActiveRecord = (object) $row;

        $config = &$GLOBALS['TL_DCA'][$table]['config'];
        $previous = $config['ptable'] ?? null;
        $config['ptable'] = ($row['ptable'] ?? '') ?: $previous;

        try {
            $dc->invalidateCacheTags();
        } finally {
            $config['ptable'] = $previous;
        }
    }

    private function assertAllFieldsProcessed(): void
    {
        $missing = array_values(array_diff($this->requestedFields, $this->processedFields));

        if ([] === $missing) {
            return;
        }

        $security = System::getContainer()->get('security.helper');
        $denied = array_values(array_filter($missing, fn (string $field): bool => DataContainer::isFieldExcluded($this->strTable, $field) && !$security->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $this->strTable.'::'.$field)));

        if ([] !== $denied) {
            throw new AgentException('denied', 'The backend user may not edit these fields: '.implode(', ', $denied), array_fill_keys($denied, 'excluded'));
        }

        throw new AgentException('not_in_palette', 'Fields were not processed (not in the active palette or read-only): '.implode(', ', $missing), array_fill_keys($missing, 'not processed'));
    }
}
