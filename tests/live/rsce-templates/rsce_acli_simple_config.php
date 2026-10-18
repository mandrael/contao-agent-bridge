<?php

// Testtyp der Agent Bridge (LGPL-3.0-or-later): einfache Felder, Standardfelder, Pflichtfeld hinter dependsOn.
return [
    'label' => ['ACLI einfach', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'texts',
    'standardFields' => ['headline', 'cssID'],
    'fields' => [
        'titel' => [
            'label' => ['Titel', ''],
            'inputType' => 'text',
            'default' => 'Grüße & „Zitat“',
            'eval' => ['mandatory' => true, 'maxlength' => 200],
        ],
        'text' => [
            'label' => ['Text', ''],
            'inputType' => 'textarea',
        ],
        'link' => [
            'label' => ['Link', ''],
            'inputType' => 'url',
        ],
        'linktext' => [
            'label' => ['Linktext', 'Nur mit Link'],
            'inputType' => 'text',
            'dependsOn' => 'link',
            'eval' => ['mandatory' => true],
        ],
        'ziel' => [
            'label' => ['Ziel', ''],
            'inputType' => 'select',
            'options' => ['_self' => 'Gleiches Fenster', '_blank' => 'Neues Fenster'],
            'default' => '_self',
        ],
        'neu' => [
            'label' => ['Neu', ''],
            'inputType' => 'checkbox',
        ],
    ],
];
