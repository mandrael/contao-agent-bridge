<?php

// TokenAndWidgetLockTest (LGPL-3.0-or-later), nur während des Tests unter templates/ der Instanz: Unterfeld mit einem inputType ohne
// Widget-Klasse (Gegenprobe der Klassenprüfung für RSCE-Unterfelder).
return [
    'label' => ['ACLI Widget', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'texts',
    'fields' => [
        'titel' => [
            'label' => ['Titel', ''],
            'inputType' => 'text',
        ],
        'datei' => [
            'label' => ['Datei', ''],
            'inputType' => 'acliNoWidget',
        ],
    ],
];
