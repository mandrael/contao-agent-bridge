<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Backend\BackendContext;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Rechte der Lesebefehle für Dateien. Ohne Operator wie bisher ohne Benutzerkontext; mit Operator gelten die Rechte
 * seines Backend-Benutzers: Admin alles, sonst Modul „files“ und Filemounts samt Unterordnern (nach der Pfadprüfung,
 * denn USER_CAN_ACCESS_PATH vergleicht nur Text-Präfixe).
 */
class FileAccess
{
    private bool $entered = false;

    private bool $admin = false;

    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly BackendContext $backend,
        private readonly Security $security,
    ) {
    }

    /**
     * $module/$table: Backend-Modul, das der Befehl verlangt (Dateien; Notification Center: nc_notifications).
     */
    public function enter(string|null $operator, string $module = 'files', string $table = 'tl_files'): void
    {
        $this->framework->initialize();

        if (null === $operator) {
            return;
        }

        $this->backend->enter($operator, ['do' => $module, 'table' => $table]);
        $this->entered = true;
        $user = $this->security->getUser();
        $this->admin = $user instanceof BackendUser && $user->isAdmin;

        if (!$this->security->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, $module)) {
            throw new AgentException('denied', \sprintf('The backend user may not access module "%s".', $module));
        }
    }

    /**
     * @param string $path bereits durch FilePath geprüft
     */
    public function assertPath(string $path): void
    {
        if (!$this->entered || $this->admin) {
            return;
        }

        $this->assertMounted($path);
    }

    /**
     * Filemount des Benutzers im aktuellen Backend-Kontext (ohne enter(), z. B. beim Schreiben eines Datensatzes);
     * Admin darf alles.
     *
     * @param string $path bereits durch FilePath geprüft
     */
    public function assertMounted(string $path): void
    {
        $user = $this->security->getUser();

        if ($user instanceof BackendUser && $user->isAdmin) {
            return;
        }

        // Zusätzlich zum Voter (vergleicht ohne Beachtung der Groß-/Kleinschreibung): Pfad ist ein Mount oder liegt darunter.
        $mounts = $user instanceof BackendUser ? (array) $user->filemounts : [];
        $inside = array_filter($mounts, static fn ($mount): bool => \is_string($mount) && ($path === $mount || str_starts_with($path, $mount.'/')));

        if ([] === $inside || !$this->security->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_PATH, $path)) {
            throw new AgentException('denied', \sprintf('The backend user has no filemount for "%s".', $path));
        }
    }

    /**
     * Wurzel eines Filemounts des Operators (nur Nicht-Admins): nie Quelle von Verschieben, Umbenennen oder Löschen.
     * Contao prüft das bei cut nicht (isValid nur bei edit, paste, delete).
     */
    public function isMountRoot(string $path): bool
    {
        $user = $this->security->getUser();

        return $this->entered && !$this->admin && $user instanceof BackendUser && \in_array($path, (array) $user->filemounts, true);
    }

    /**
     * Details nur aus Tabellen, deren Backend-Modul der Benutzer öffnen darf (Admin und ohne Operator: alle). Module mit
     * disablePermissionChecks (login, favorites …) stehen jedem offen und zählen nicht; Redakteure sehen Benutzer und Gruppen nie.
     * $ptable: bei Tabellen mit dynamischer Elterntabelle die oberste Elterntabelle der Zeile ('' = unbekannt).
     */
    public function canSeeTable(string $table, string|null $ptable = null): bool
    {
        if (!$this->entered || $this->admin) {
            return true;
        }

        if (\in_array($table, RecordReader::BLOCKED_TABLES, true)) {
            return false;
        }

        foreach ($GLOBALS['BE_MOD'] ?? [] as $modules) {
            foreach ($modules as $name => $module) {
                $tables = $module['tables'] ?? [];

                if (!($module['disablePermissionChecks'] ?? false) && \in_array($table, $tables, true) && (null === $ptable || $ptable === $table || \in_array($ptable, $tables, true)) && $this->security->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, $name)) {
                    return true;
                }
            }
        }

        return false;
    }
}
