<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

class MandraelContaoAgentCliBundle extends Bundle
{
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
