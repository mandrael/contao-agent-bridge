<?php

// Testtyp der Agent Bridge (MIT): Frontend-Modul mit Linkliste.
return [
    'label' => ['ACLI Modul', 'Testmodul der Agent Bridge'],
    'types' => ['module'],
    'moduleCategory' => 'miscellaneous',
    'fields' => [
        'links' => [
            'label' => ['Links', ''],
            'elementLabel' => 'Link %s',
            'inputType' => 'list',
            'fields' => [
                'label' => [
                    'label' => ['Beschriftung', ''],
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
