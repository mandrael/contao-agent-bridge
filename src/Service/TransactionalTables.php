<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * Probelauf, Fehler-Rückweg und Zeilensperren hängen am Rollback. Eine Tabelle ohne Transaktionen (MyISAM, Aria) nähme nichts
 * zurück: record:delete --dry-run löschte wirklich. Darum vor dem ersten Schreiben ablehnen, auch ohne Probelauf; ebenso ohne
 * bekannte Engine (View, defekte Tabelle).
 */
final class TransactionalTables
{
    /**
     * @param list<string> $tables
     */
    public static function assert(Connection $connection, array $tables): void
    {
        $unsafe = $connection->fetchFirstColumn(
            "SELECT t.TABLE_NAME FROM information_schema.TABLES t LEFT JOIN information_schema.ENGINES e ON e.ENGINE = t.ENGINE
             WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME IN (?) AND COALESCE(e.TRANSACTIONS, 'NO') <> 'YES' ORDER BY t.TABLE_NAME",
            [$tables],
            [ArrayParameterType::STRING],
        );

        if ([] !== $unsafe) {
            throw new AgentException('denied', \sprintf('Nothing was written: table "%s" does not support transactions, so a dry run or a failed write could not be rolled back. Convert it to InnoDB (usually contao:migrate).', implode('", "', $unsafe)));
        }
    }
}
