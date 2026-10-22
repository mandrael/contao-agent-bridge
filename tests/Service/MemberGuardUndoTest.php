<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;
use Mandrael\ContaoAgentBridgeBundle\Service\MemberGuard;
use PHPUnit\Framework\TestCase;

class MemberGuardUndoTest extends TestCase
{
    private const MEMBER_ROW = ['id' => 5, 'dirPublish' => '', 'disable' => '1', 'dirAccessSetup' => '', 'login' => '', 'dirApplication' => ''];

    public function testLocationWithoutPublishedKeyCountsAsPublished(): void
    {
        $guard = new MemberGuard($this->createStub(Connection::class), '/tmp');

        try {
            $guard->assertUndo([MemberGuard::MEMBER => [self::MEMBER_ROW], MemberGuard::LOCATION => [['id' => 7, 'pid' => 5]]], false);
            $this->fail('Expected --publish to be required');
        } catch (AgentException $e) {
            $this->assertSame('invalid_input', $e->errorCode);
            $this->assertStringContainsString(MemberGuard::LOCATION.'.7', $e->getMessage());
        }

        // Gegenproben: ausdrücklich nicht veröffentlicht, und mit --publish.
        $guard->assertUndo([MemberGuard::MEMBER => [self::MEMBER_ROW], MemberGuard::LOCATION => [['id' => 7, 'pid' => 5, 'published' => '']]], false);
        $guard->assertUndo([MemberGuard::MEMBER => [self::MEMBER_ROW], MemberGuard::LOCATION => [['id' => 7, 'pid' => 5]]], true);
        $this->addToAssertionCount(1);
    }
}
