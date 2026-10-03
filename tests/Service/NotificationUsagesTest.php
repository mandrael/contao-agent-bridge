<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Type;
use Mandrael\ContaoAgentBridgeBundle\Service\NotificationUsages;
use PHPUnit\Framework\TestCase;

/**
 * Verwender-Erkennung mit künstlicher DCA: in den Testinstanzen fehlen markocupic und Mehrfachfelder.
 */
class NotificationUsagesTest extends TestCase
{
    public function testUsageFields(): void
    {
        $int = new Column('x', Type::getType('integer'));
        $text = new Column('x', Type::getType('string'));
        $blob = new Column('x', Type::getType('blob'));
        $select = ['inputType' => 'select', 'sql' => ['type' => 'integer']];

        // Feste Liste: Formular, NC-Module, markocupic (nur options_callback, keine Relation).
        $this->assertTrue(NotificationUsages::isUsageField('tl_form', 'nc_notification', $select, $int));
        $this->assertTrue(NotificationUsages::isUsageField('tl_calendar', 'subscribeNotification', $select, $int));
        $this->assertTrue(NotificationUsages::isUsageField('tl_calendar', 'optInSuccessNotification', $select, $int));
        // Relation oder foreignKey, auch als Mehrfachfeld in einer Blob-Spalte.
        $this->assertTrue(NotificationUsages::isUsageField('tl_foo', 'reg_x', ['inputType' => 'select', 'relation' => ['table' => 'tl_nc_notification']], $int));
        $this->assertTrue(NotificationUsages::isUsageField('tl_foo', 'notes', ['inputType' => 'checkbox', 'foreignKey' => 'tl_nc_notification.title', 'eval' => ['multiple' => true]], $blob));
        // Heuristik: Auswahlfeld auf …notification mit Ganzzahlspalte, unbekannte Erweiterung.
        $this->assertTrue(NotificationUsages::isUsageField('tl_foo', 'welcomeNotification', $select, $int));
        $this->assertTrue(NotificationUsages::isUsageField('tl_foo', 'nc_notification', ['inputType' => 'radio'], $int));
        // Keine Verwender: Text, Textspalte, anderer Name, eigene Tabellen des Notification Centers.
        $this->assertFalse(NotificationUsages::isUsageField('tl_foo', 'emailNotification', ['inputType' => 'text'], $int));
        $this->assertFalse(NotificationUsages::isUsageField('tl_foo', 'emailNotification', $select, $text));
        $this->assertFalse(NotificationUsages::isUsageField('tl_foo', 'notificationText', $select, $int));
        $this->assertFalse(NotificationUsages::isUsageField('tl_nc_message', 'pid', ['foreignKey' => 'tl_nc_notification.title'], $int));
    }

    public function testValues(): void
    {
        $this->assertSame([4], NotificationUsages::values('4', false));
        $this->assertSame([], NotificationUsages::values('0', false));
        $this->assertSame([], NotificationUsages::values('', false));
        $this->assertSame([2, 7], NotificationUsages::values(serialize(['2', '0', 7]), true));
        $this->assertSame([], NotificationUsages::values(null, true));
        $this->assertSame([3], NotificationUsages::values('3', true), 'Single value in a multiple field');
    }
}
