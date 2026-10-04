<?php

// TokenAndWidgetLockTest (MIT), nur während des Tests unter templates/ der Instanz: Unterfeld mit Token-Namen und
// Standardwert-Marker (beim Lesen [redacted], nie schreibbar, describe ohne Standardwert).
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
    ],
];
