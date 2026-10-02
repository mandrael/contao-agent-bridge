<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Backend;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DataContainer;
use Contao\DC_Table;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Exception\RetryableException;
use Mandrael\ContaoAgentCliBundle\AgentException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * DC_Table mit Kontrollpunkten für Agenten. Der Speicherweg selbst bleibt der des Backends; geprüft wird nur
 * vor submit(), damit bei Ablehnung und Probelauf weder UPDATE noch onsubmit_callback noch Cache-Invalidierung laufen.
 */
class DcAgent extends DC_Table
{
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

    private \Throwable|null $fatal = null;

    /**
     * Nach erfolgreichem Speichern leitet das Backend per reload() weiter, also mit einer Ausnahme.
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

                throw new DryRunStop();
            }
        }

        parent::submit();

        // noReload setzen Widget-Fehler und Ausnahmen im onbeforesubmit_callback; dann wurde nichts gespeichert.
        $this->submitted = !$this->noReload;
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
            if (($GLOBALS['TL_DCA'][$this->strTable]['fields'][$field]['eval']['mandatory'] ?? false) && self::isEmpty($this->arrSubmit[$field] ?? $current[$field] ?? null)) {
                $missing[] = $field;
            }
        }

        if ([] !== $missing) {
            throw new AgentException('validation', 'Mandatory fields are missing: '.implode(', ', $missing), array_fill_keys($missing, 'mandatory'));
        }
    }

    // ponytail: zusammengesetzte Widgets (inputUnit) gelten als gefüllt, sobald ein Teil gesetzt ist; die Einheit reicht.
    private static function isEmpty(mixed $value): bool
    {
        $value = StringUtil::deserialize($value);

        return \is_array($value) ? [] === array_filter($value, static fn ($item) => '' !== $item && null !== $item) : '' === (string) $value;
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
