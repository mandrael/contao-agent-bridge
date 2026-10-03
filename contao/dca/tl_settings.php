<?php

declare(strict_types=1);

use Contao\CoreBundle\DataContainer\PaletteManipulator;
use Mandrael\ContaoAgentBridgeBundle\Service\TemplateSwitch;

// Schalter „Templates schreiben erlaubt bis“: Feld und save_callback gehören zusammen (ohne Callback könnte jeder
// Benutzer mit dem Modul „Einstellungen“ den Schalter setzen, DC_File prüft keine Feldrechte).
$GLOBALS['TL_DCA']['tl_settings']['fields'][TemplateSwitch::KEY] = [
    'inputType' => 'text',
    'eval' => ['rgxp' => 'datim', 'datepicker' => true, 'tl_class' => 'w50 wizard'],
    'save_callback' => [[TemplateSwitch::class, 'onSave']],
];

PaletteManipulator::create()
    ->addLegend('agent_bridge_legend', 'chmod_legend', PaletteManipulator::POSITION_AFTER)
    ->addField(TemplateSwitch::KEY, 'agent_bridge_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('default', 'tl_settings')
;
