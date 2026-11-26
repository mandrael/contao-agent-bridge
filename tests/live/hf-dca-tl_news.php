<?php

// HiddenFileFieldTest: als contao/dca/tl_news.php der Instanz nur während eines Tests (danach entfernt, cache:clear).
// Datei-Feld ohne Eingabefeld wie tl_member_location.photo (contao-member-directory); die Spalte legt der Test per
// ALTER TABLE an.
$GLOBALS['TL_DCA']['tl_news']['fields']['acliHiddenPhoto'] = ['eval' => ['doNotCopy' => true], 'sql' => 'binary(16) NULL'];
