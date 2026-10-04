<?php

// TokenAndWidgetLockTest (nur Contao 5.7): als contao/dca/tl_content.php der Instanz nur während eines Tests. Virtuelle
// Felder (targetColumn jsonData, ohne sql): eines mit Token-Namen, eines mit mehrspaltiger Eingabe.
$GLOBALS['TL_DCA']['tl_content']['fields']['acliVirtToken'] = ['label' => ['ACLI virtueller Token', ''], 'inputType' => 'text', 'targetColumn' => 'jsonData'];
$GLOBALS['TL_DCA']['tl_content']['fields']['acli_virtmcw'] = ['label' => ['ACLI virtuelle Spalten', ''], 'inputType' => 'text', 'eval' => ['columnFields' => ['a' => ['label' => ['A', ''], 'inputType' => 'text']]], 'targetColumn' => 'jsonData'];
