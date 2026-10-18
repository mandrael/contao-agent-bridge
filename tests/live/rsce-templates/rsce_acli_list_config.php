<?php

// Testtyp der Agent Bridge (LGPL-3.0-or-later): Liste mit Ober- und Untergrenze.
return [
    'label' => ['ACLI Liste', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'texts',
    'fields' => [
        'eintraege' => [
            'label' => ['Einträge', ''],
            'elementLabel' => 'Eintrag %s',
            'inputType' => 'list',
            'minItems' => 1,
            'maxItems' => 3,
            'fields' => [
                'text' => [
                    'label' => ['Text', ''],
                    'inputType' => 'text',
                    'eval' => ['mandatory' => true],
                ],
                'url' => [
                    'label' => ['URL', ''],
                    'inputType' => 'url',
                ],
            ],
        ],
    ],
];
