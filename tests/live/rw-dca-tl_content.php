<?php

// RowWizardTest (nur Contao 5.7): als contao/dca/tl_content.php der Instanz nur während eines Tests. Das Kernfeld data
// (rowWizard, text NULL) bekommt die Spalten von Terminfeldern (Datum/Zeit mit rgxp, Datepicker) plus Pflicht, gruppierte
// Auswahl, Checkbox, Zeilengrenzen und den Schalter „enable“. RowWizardTest hängt für die Sperrprobe eine Dateispalte an.
$GLOBALS['TL_DCA']['tl_content']['fields']['data']['fields'] = [
    'dateFrom' => ['label' => ['Von', ''], 'inputType' => 'text', 'eval' => ['rgxp' => 'date', 'mandatory' => true, 'datepicker' => true]],
    'dateTo' => ['label' => ['Bis', ''], 'inputType' => 'text', 'eval' => ['rgxp' => 'date', 'datepicker' => true]],
    'timeStart' => ['label' => ['Beginn', ''], 'inputType' => 'text', 'eval' => ['rgxp' => 'time']],
    'timeEnd' => ['label' => ['Ende', ''], 'inputType' => 'text', 'eval' => ['rgxp' => 'time']],
    'kind' => ['label' => ['Art', ''], 'inputType' => 'select', 'options' => ['Arten' => ['kurs' => 'Kurs', 'pruefung' => 'Prüfung']]],
    'online' => ['label' => ['Online', ''], 'inputType' => 'checkbox'],
];
$GLOBALS['TL_DCA']['tl_content']['fields']['data']['eval'] += ['min' => 1, 'max' => 3, 'actions' => ['copy', 'delete', 'enable']];
