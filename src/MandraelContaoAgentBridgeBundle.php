<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

class MandraelContaoAgentBridgeBundle extends Bundle
{
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
