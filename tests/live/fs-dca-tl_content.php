<?php

// FieldShiftTest (Contao 5.7): als contao/dca/tl_content.php der Instanz nur während eines Tests. Ein Feld mit
// targetColumn UND sql ist für Contao kein virtuelles Feld (DcaExtractor); sein Schlüssel in jsonData ginge beim Speichern verloren.
$GLOBALS['TL_DCA']['tl_content']['fields']['acli_vsql'] = ['inputType' => 'text', 'targetColumn' => 'jsonData', 'sql' => "varchar(8) NOT NULL default ''"];
