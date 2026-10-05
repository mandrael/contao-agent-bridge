<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Service;

use Mandrael\ContaoAgentBridgeBundle\Service\RowFingerprint;
use PHPUnit\Framework\TestCase;

class RowFingerprintTest extends TestCase
{
    private const ROW = ['id' => 7, 'username' => 'x', 'password' => '$2y$10$abc', 'token' => '1234', 'useTwoFactor' => ''];

    public function testSameRowSameValue(): void
    {
        $fingerprint = new RowFingerprint('test-key');

        $this->assertSame($fingerprint->of(self::ROW), $fingerprint->of(self::ROW));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $fingerprint->of(self::ROW));
    }

    public function testChangedHiddenColumnChangesValue(): void
    {
        $fingerprint = new RowFingerprint('test-key');

        foreach (['password' => '$2y$10$abd', 'token' => '1235', 'useTwoFactor' => '1'] as $column => $value) {
            $this->assertNotSame($fingerprint->of(self::ROW), $fingerprint->of(array_replace(self::ROW, [$column => $value])), $column);
        }
    }

    public function testEmptyKeyIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        (new RowFingerprint(''))->of(self::ROW);
    }

    public function testNotRecomputableWithoutKey(): void
    {
        $this->assertNotSame(sha1(serialize(self::ROW)), (new RowFingerprint('test-key'))->of(self::ROW));
        $this->assertNotSame((new RowFingerprint('key-a'))->of(self::ROW), (new RowFingerprint('key-b'))->of(self::ROW));
    }
}
