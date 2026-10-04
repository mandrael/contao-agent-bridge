<?php

// TokenAndWidgetLockTest: als contao/dca/tl_news.php der Instanz nur während eines Tests (danach entfernt, cache:clear).
// Die Spalten legt der Test per ALTER TABLE an und entfernt sie wieder.
// acliSecretTOKEN: Token-Feld mit Eingabefeld, Palettenplatz, Standardwert- und SQL-Standard-Marker (Groß-/Kleinschreibung
// der Regel); acli_plain: Kontrollfeld daneben (bleibt schreibbar); acliAssetToken: Dateiauswahl mit Token-Namen
// (file:usages, Löschschutz). Gegenproben der Widget-Sperre je Erkennung allein: acli_mcw (inputType multiColumnWizard,
// Paket nicht installiert, mit Standardwert), acli_cols (registriertes Textfeld mit eval.columnFields: nur die
// MCW-Erkennung greift), acli_nowidget (inputType ohne Widget-Klasse: nur die Klassenprüfung greift), acli_onload
// (Textfeld, das erst ein onload_callback mehrspaltig macht: Prüfung nach den onload_callbacks).
$GLOBALS['TL_DCA']['tl_news']['palettes']['default'] = str_replace(',headline,', ',headline,acliSecretTOKEN,acli_plain,acli_mcw,acli_cols,acli_nowidget,acli_onload,', $GLOBALS['TL_DCA']['tl_news']['palettes']['default']);
$GLOBALS['TL_DCA']['tl_news']['fields']['acliSecretTOKEN'] = ['label' => ['ACLI Token', ''], 'inputType' => 'text', 'default' => 'acli-tok-default-MARKER', 'eval' => ['maxlength' => 64, 'tl_class' => 'w50'], 'sql' => "varchar(64) NOT NULL default 'acli-sql-MARKER'"];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_plain'] = ['label' => ['ACLI Kontrollfeld', ''], 'inputType' => 'text', 'eval' => ['maxlength' => 64, 'tl_class' => 'w50'], 'sql' => "varchar(64) NOT NULL default ''"];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_mcw'] = ['label' => ['ACLI Termine', ''], 'inputType' => 'multiColumnWizard', 'default' => [['dateFrom' => 'acli-mcw-default']], 'eval' => ['columnFields' => ['dateFrom' => ['label' => ['Von', ''], 'inputType' => 'text']]], 'sql' => 'blob NULL'];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_cols'] = ['label' => ['ACLI Spalten', ''], 'inputType' => 'text', 'eval' => ['columnFields' => ['a' => ['label' => ['A', ''], 'inputType' => 'text']]], 'sql' => 'blob NULL'];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_nowidget'] = ['label' => ['ACLI ohne Widget', ''], 'inputType' => 'acliNoWidget', 'sql' => "varchar(64) NOT NULL default ''"];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_onload'] = ['label' => ['ACLI onload', ''], 'inputType' => 'text', 'eval' => ['maxlength' => 64], 'sql' => "varchar(64) NOT NULL default ''"];
$GLOBALS['TL_DCA']['tl_news']['fields']['acliAssetToken'] = ['label' => ['ACLI Datei-Token', ''], 'inputType' => 'fileTree', 'eval' => ['fieldType' => 'radio', 'filesOnly' => true], 'sql' => 'binary(16) NULL'];
$GLOBALS['TL_DCA']['tl_news']['config']['onload_callback'][] = static function (): void {
    $GLOBALS['TL_DCA']['tl_news']['fields']['acli_onload']['eval']['columnFields'] = ['a' => ['label' => ['A', ''], 'inputType' => 'text']];
};
