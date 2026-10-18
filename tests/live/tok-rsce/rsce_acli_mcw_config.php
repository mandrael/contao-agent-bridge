<?php

// TokenAndWidgetLockTest (LGPL-3.0-or-later), nur während des Tests unter templates/ der Instanz: Liste mit einem mehrspaltigen
// Unterfeld. Gegenprobe der MCW-Erkennung allein: registriertes Textfeld mit eval.columnFields (MultiColumnWizard ist
// nicht installiert; die Klassenprüfung greift hier nicht, nur die MCW-Erkennung, auch verschachtelt).
return [
    'label' => ['ACLI MCW', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'texts',
    'fields' => [
        'titel' => [
            'label' => ['Titel', ''],
            'inputType' => 'text',
        ],
        'eintraege' => [
            'label' => ['Einträge', ''],
            'elementLabel' => 'Eintrag %s',
            'inputType' => 'list',
            'fields' => [
                'termine' => [
                    'label' => ['Termine', ''],
                    'inputType' => 'text',
                    'eval' => ['columnFields' => ['dateFrom' => ['label' => ['Von', ''], 'inputType' => 'text']]],
                ],
            ],
        ],
    ],
];
