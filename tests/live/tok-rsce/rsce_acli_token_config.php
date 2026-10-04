<?php

// TokenAndWidgetLockTest (MIT), nur während des Tests unter templates/ der Instanz: Unterfeld mit Token-Namen und
// Standardwert-Marker (beim Lesen [redacted], nie schreibbar, describe ohne Standardwert) und eine Liste mit Token-Unterfeld
// (Geschwisterfelder bleiben schreibbar, der Token kommt aus dem gespeicherten Eintrag gleicher Position).
return [
    'label' => ['ACLI Token', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'texts',
    'fields' => [
        'titel' => [
            'label' => ['Titel', ''],
            'inputType' => 'text',
        ],
        'apiToken' => [
            'label' => ['API-Token', ''],
            'inputType' => 'text',
            'default' => 'acli-rsce-default-MARKER',
        ],
        'zeilen' => [
            'label' => ['Zeilen', ''],
            'elementLabel' => 'Zeile %s',
            'inputType' => 'list',
            'fields' => [
                'text' => [
                    'label' => ['Text', ''],
                    'inputType' => 'text',
                ],
                'zeileToken' => [
                    'label' => ['Zeilen-Token', ''],
                    'inputType' => 'text',
                ],
            ],
        ],
    ],
];
