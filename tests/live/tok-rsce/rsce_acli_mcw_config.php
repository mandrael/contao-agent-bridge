<?php

// TokenAndWidgetLockTest (MIT), nur während des Tests unter templates/ der Instanz: Liste mit einem mehrspaltigen
// Unterfeld (MultiColumnWizard ist nicht installiert; die Sperre hängt an der Konfiguration, auch verschachtelt).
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
                    'inputType' => 'multiColumnWizard',
                    'eval' => ['columnFields' => ['dateFrom' => ['label' => ['Von', ''], 'inputType' => 'text']]],
                ],
            ],
        ],
    ],
];
