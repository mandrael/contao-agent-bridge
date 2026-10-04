<?php

// MemberDirectoryTest: als contao/dca/tl_member.php der Instanz nur während eines Tests (danach entfernt, cache:clear).
// Läuft, wenn die Bridge die DCA lädt: nach dem Lesen des Datensatzes vor der Transaktion, vor deren Beginn.
$acliVar = Contao\System::getContainer()->getParameter('kernel.project_dir').'/var/';

// Gleichzeitige Änderung simulieren: SQL aus var/acli-md-sql-on-load einmal ausführen.
if (is_file($acliVar.'acli-md-sql-on-load')) {
    $acliSql = (string) file_get_contents($acliVar.'acli-md-sql-on-load');
    unlink($acliVar.'acli-md-sql-on-load');
    Contao\System::getContainer()->get('database_connection')->executeStatement($acliSql);
}

// Fehler nach dem ondelete_callback von contao-member-directory (Ordner schon gelöscht), solange die Marke existiert.
$GLOBALS['TL_DCA']['tl_member']['config']['ondelete_callback'][] = static function (): void {
    if (is_file(Contao\System::getContainer()->getParameter('kernel.project_dir').'/var/acli-md-fail-after-delete')) {
        throw new RuntimeException('acli test: failure after the member folder callback');
    }
};
