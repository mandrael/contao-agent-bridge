<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Backend;

/**
 * @internal Signal aus DcAgent::submit(): Probelauf ist validiert, es wird nichts geschrieben.
 */
final class DryRunStop extends \RuntimeException
{
}
