<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Tests\Mcp;

use Mandrael\ContaoAgentBridgeBundle\Mcp\BucketedLockFactory;
use PHPUnit\Framework\TestCase;

class RunLockTest extends TestCase
{
    public function testLimiterLocksUseAFixedNumberOfFiles(): void
    {
        $project = new FakeProject();
        $factory = new BucketedLockFactory($project->dir.'/var/agent-bridge');

        foreach (range(1, 400) as $i) {
            $lock = $factory->createLock('agent_bridge_mcp_ip-198.51.100.'.$i);
            $this->assertTrue($lock->acquire());
            $lock->release();
        }

        $files = glob($project->dir.'/var/agent-bridge/*');
        $this->assertLessThanOrEqual(BucketedLockFactory::BUCKETS, \count($files), 'one file per bucket, not one per address');
        $this->assertGreaterThan(1, \count($files));
    }
}
