<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\Controller;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\Backend\DcAgent;

/**
 * mandrael/contao-maplibre setzt keine Cache-Tags: eine Seite mit Karte zeigt nach Änderungen an tl_maplibre_location
 * den alten Stand bis zum Cache-Ablauf (Backend ebenso; Messung E1, Abschnitt 7). Die Bridge invalidiert nach jedem
 * Schreiben eines Standorts die Tags aller Kartenelemente (tl_content.type = maplibre_map) samt Eltern, wie bei einer
 * Bearbeitung des Elements.
 *
 * ponytail: alle Karten statt der betroffenen; die genaue Auswahl (nach ID oder Kategorie, LocationsHelper::findPublished()
 * mit Normalisierung der Kategorien) wäre ein Nachbau. Einschränken, falls eine Installation sehr viele Karten hat.
 */
class MaplibreCache
{
    public const TABLE = 'tl_maplibre_location';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param list<string> $tables geschriebene Tabellen
     */
    public function invalidate(array $tables): void
    {
        if (!\in_array(self::TABLE, $tables, true)) {
            return;
        }

        Controller::loadDataContainer('tl_content');

        foreach ($this->connection->fetchAllAssociative("SELECT * FROM tl_content WHERE type = 'maplibre_map'") as $row) {
            DcAgent::invalidateRecordTags('tl_content', $row);
        }
    }
}
