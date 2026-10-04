<?php

// TokenAndWidgetLockTest: als contao/dca/tl_news.php der Instanz nur während eines Tests (danach entfernt, cache:clear).
// Die Spalten legt der Test per ALTER TABLE an und entfernt sie wieder.
// acliSecretTOKEN: Token-Feld mit Eingabefeld, Palettenplatz und Standardwert-Marker (Groß-/Kleinschreibung der Regel);
// acli_plain: Kontrollfeld daneben (bleibt schreibbar); acli_mcw: MultiColumnWizard (Paket nicht installiert, die Sperre
// hängt am inputType) mit Standardwert; acliAssetToken: Dateiauswahl mit Token-Namen (file:usages, Löschschutz).
$GLOBALS['TL_DCA']['tl_news']['palettes']['default'] = str_replace(',headline,', ',headline,acliSecretTOKEN,acli_plain,acli_mcw,', $GLOBALS['TL_DCA']['tl_news']['palettes']['default']);
$GLOBALS['TL_DCA']['tl_news']['fields']['acliSecretTOKEN'] = ['label' => ['ACLI Token', ''], 'inputType' => 'text', 'default' => 'acli-tok-default-MARKER', 'eval' => ['maxlength' => 64, 'tl_class' => 'w50'], 'sql' => "varchar(64) NOT NULL default ''"];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_plain'] = ['label' => ['ACLI Kontrollfeld', ''], 'inputType' => 'text', 'eval' => ['maxlength' => 64, 'tl_class' => 'w50'], 'sql' => "varchar(64) NOT NULL default ''"];
$GLOBALS['TL_DCA']['tl_news']['fields']['acli_mcw'] = ['label' => ['ACLI Termine', ''], 'inputType' => 'multiColumnWizard', 'default' => [['dateFrom' => 'acli-mcw-default']], 'eval' => ['columnFields' => ['dateFrom' => ['label' => ['Von', ''], 'inputType' => 'text']]], 'sql' => 'blob NULL'];
$GLOBALS['TL_DCA']['tl_news']['fields']['acliAssetToken'] = ['label' => ['ACLI Datei-Token', ''], 'inputType' => 'fileTree', 'eval' => ['fieldType' => 'radio', 'filesOnly' => true], 'sql' => 'binary(16) NULL'];
