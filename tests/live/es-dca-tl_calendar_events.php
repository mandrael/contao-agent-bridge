<?php

// SchemaVariantsTest: als contao/dca/tl_calendar_events.php der Instanz nur während eines Tests (danach entfernt, cache:clear).
// Installation, die ein Kernfeld entfernt; die Spalte benennt der Test so lange um.
unset($GLOBALS['TL_DCA']['tl_calendar_events']['fields']['address']);
