<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Backend;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\DC_Folder;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * DC_Folder mit Kontrollpunkten für Agenten. Anders als DC_Table hat DC_Folder kein submit(): save() schreibt jedes
 * Feld sofort, Umbenennen geschieht sofort auf der Platte. Darum:
 * - Probelauf (stopBeforeWrite): Abbruch in der letzten Rechteprüfung jeder Methode; davor liegen in create, cut,
 *   delete und edit fop (Konstruktor), isValid und isMounted, danach erst Dateisystem und Datenbank.
 * - Erfolg von edit() nur über die Weiterleitung nach dem Speichern bei noReload=false; kehrt edit() zurück, ist es
 *   ein Fehlschlag (Contao hat den Message-Bag dann schon geleert), die Feldfehler kommen aus row().
 */
class DcFolderAgent extends DC_Folder
{
    public bool $stopBeforeWrite = false;

    /** @var list<string> Felder, deren Widget fehlerfrei validiert hat */
    public array $processedFields = [];

    /** @var array<string, string> */
    public array $fieldErrors = [];

    public bool $submitted = false;

    /** Umbenennen ist auf der Platte gescheitert; danach läuft kein Feld und kein Callback mehr (protected, syncExclude). */
    public bool $renameFailed = false;

    private RetryableException|AccessDeniedException|null $fatal = null;

    /**
     * @throws RedirectResponseException nach erfolgreichem Speichern ($submitted) oder aus einem Callback
     * @throws DryRunStop
     */
    public function edit()
    {
        try {
            $html = parent::edit();
        } catch (\Throwable $e) {
            // Contao deklariert die Weiterleitung nicht (@throws); darum allgemein fangen.
            if ($e instanceof RedirectResponseException) {
                $this->submitted = null === $this->fatal && !$this->noReload;
            }

            throw $this->fatal ?? $e;
        }

        if (null !== $this->fatal) {
            throw $this->fatal;
        }

        return $html;
    }

    /**
     * @throws RedirectResponseException zur Bearbeitung von pid/__new__
     * @throws DryRunStop
     */
    public function create()
    {
        parent::create();
    }

    /**
     * Upload über BackendUser->uploader (AgentUpload).
     *
     * @throws RedirectResponseException nach dem Upload (reload), auch beim leeren Upload des Probelaufs
     */
    public function move($blnIsAjax = false)
    {
        return parent::move($blnIsAjax);
    }

    /**
     * @param string|null $source mit Quelle ohne Weiterleitung
     *
     * @throws DryRunStop
     */
    public function cut($source = null)
    {
        parent::cut($source);
    }

    /**
     * @param string|null $source mit Quelle ohne Weiterleitung
     *
     * @throws DryRunStop
     */
    public function delete($source = null)
    {
        parent::delete($source);
    }

    protected function denyAccessUnlessGranted($attribute, $subject): void
    {
        parent::denyAccessUnlessGranted($attribute, $subject);

        if ($this->stopBeforeWrite) {
            throw new DryRunStop();
        }
    }

    protected function row()
    {
        // Reine Anzeige ohne Wert; das Rendern erzeugt nur Vorschaubilder unter assets/images. Nach gescheitertem
        // Umbenennen würde protectFolder sonst auf dem alten Pfad (__new__) .public und Symlink anlegen.
        if ('preview' === $this->strField || $this->renameFailed) {
            return '';
        }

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
        } catch (RetryableException|AccessDeniedException $e) {
            // row() würde daraus einen Feldfehler machen; Konflikt und Verweigerung behalten ihren eigenen Code.
            $this->fatal ??= $e;

            throw $e;
        } catch (\Throwable $e) {
            $this->renameFailed = 'name' === $this->strField;

            throw $e;
        }

        // Contao ignoriert ein false von Files::rename und setzt die ID trotzdem auf das Ziel (5.7) bzw. scheitert erst
        // in Dbafs::addResource (5.3). Fehlt der Pfad auf der Platte, ist das Umbenennen gescheitert.
        if ('name' === $this->strField && !file_exists($this->strRootDir.'/'.$this->intId)) {
            $this->renameFailed = true;

            throw new \RuntimeException(\sprintf('Renaming failed on disk ("%s" does not exist).', $this->intId));
        }
    }
}
