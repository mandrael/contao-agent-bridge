<?php

// Testtyp der Agent Bridge (LGPL-3.0-or-later): Felder hinter dependsOn (Wert, Checkbox, relativ in einer Liste).
return [
    'label' => ['ACLI Abhängigkeiten', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'texts',
    'fields' => [
        'modus' => [
            'label' => ['Modus', ''],
            'inputType' => 'select',
            'options' => ['a' => 'Modus A', 'b' => 'Modus B'],
            'default' => 'a',
        ],
        'nur_b' => [
            'label' => ['Nur bei B', ''],
            'inputType' => 'text',
            'dependsOn' => ['field' => 'modus', 'value' => 'b'],
        ],
        'zeigen' => [
            'label' => ['Hinweis zeigen', ''],
            'inputType' => 'checkbox',
        ],
        'hinweis' => [
            'label' => ['Hinweis', ''],
            'inputType' => 'text',
            'dependsOn' => 'zeigen',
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
                'extra' => [
                    'label' => ['Extra', 'Nur bei Modus B'],
                    'inputType' => 'text',
                    'dependsOn' => ['field' => '../modus', 'value' => 'b'],
                ],
            ],
        ],
    ],
];
