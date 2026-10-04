<?php

// FieldShiftTest: als contao/dca/tl_news.php der Instanz nur während eines Tests (danach entfernt, cache:clear).
// Simuliert eine Erweiterung, die Felder verschiebt und entfernt: teaser aus der Hauptpalette in die Subpalette
// addEnclosure, canonicalLink aus der DCA (die Spalte bleibt).
$GLOBALS['TL_DCA']['tl_news']['palettes']['default'] = str_replace([',teaser', ',canonicalLink'], '', $GLOBALS['TL_DCA']['tl_news']['palettes']['default']);
$GLOBALS['TL_DCA']['tl_news']['subpalettes']['addEnclosure'] = 'teaser,'.$GLOBALS['TL_DCA']['tl_news']['subpalettes']['addEnclosure'];
unset($GLOBALS['TL_DCA']['tl_news']['fields']['canonicalLink']);

// Restore-Randfälle (Spalten legt der Test per ALTER TABLE an): numerischer SQL-Standard 4, Contao setzt auf den leeren
// Typwert 0 zurück; acli_nover wird nicht versioniert; acli_late ist statisch nicht versioniert, ein onload_callback
// schaltet die Versionierung ein (der Restore-Plan muss nach den onload_callbacks rechnen).
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_num'] = ['sql' => 'int(10) unsigned NOT NULL default 4'];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_nover'] = ['eval' => ['versionize' => false], 'sql' => "varchar(8) NOT NULL default ''"];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_late'] = ['eval' => ['versionize' => false], 'sql' => "varchar(8) NOT NULL default ''"];
$GLOBALS['TL_DCA']['tl_news']['config']['onload_callback'][] = static function (): void {
    unset($GLOBALS['TL_DCA']['tl_news']['fields']['acli_late']['eval']['versionize']);
};
