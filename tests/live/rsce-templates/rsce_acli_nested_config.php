<?php

// Testtyp der Agent Bridge (LGPL-3.0-or-later): Liste in Liste.
return [
    'label' => ['ACLI verschachtelt', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'texts',
    'fields' => [
        'karten' => [
            'label' => ['Karten', ''],
            'elementLabel' => 'Karte %s',
            'inputType' => 'list',
            'fields' => [
                'titel' => [
                    'label' => ['Titel', ''],
                    'inputType' => 'text',
                ],
                'punkte' => [
                    'label' => ['Punkte', ''],
                    'elementLabel' => 'Punkt %s',
                    'inputType' => 'list',
                    'fields' => [
                        'text' => [
                            'label' => ['Text', ''],
                            'inputType' => 'text',
                        ],
                    ],
                ],
            ],
        ],
    ],
];
