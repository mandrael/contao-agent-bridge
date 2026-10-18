<?php

// Testtyp der Agent Bridge (LGPL-3.0-or-later): Dateiauswahl einzeln und mehrfach, Bildgröße.
return [
    'label' => ['ACLI Medien', 'Testelement der Agent Bridge'],
    'types' => ['content'],
    'contentCategory' => 'media',
    'fields' => [
        'bild' => [
            'label' => ['Bild', ''],
            'inputType' => 'fileTree',
            'eval' => ['fieldType' => 'radio', 'filesOnly' => true, 'extensions' => 'jpg,jpeg,gif,png,webp,svg'],
        ],
        'bilder' => [
            'label' => ['Bilder', ''],
            'inputType' => 'fileTree',
            'eval' => ['fieldType' => 'checkbox', 'multiple' => true, 'filesOnly' => true, 'isGallery' => true, 'extensions' => 'jpg,jpeg,gif,png,webp,svg'],
        ],
        'groesse' => [
            'label' => ['Bildgröße', ''],
            'inputType' => 'imageSize',
            'options' => ['crop', 'proportional', 'box'],
            'reference' => &$GLOBALS['TL_LANG']['MSC'],
            'eval' => ['rgxp' => 'natural', 'includeBlankOption' => true],
        ],
        'beschriftung' => [
            'label' => ['Beschriftung', ''],
            'inputType' => 'text',
        ],
    ],
];
