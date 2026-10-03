<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Backend;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;

/**
 * Läuft als letzter postUpload-Hook und merkt sich die Pfade, die frühere Hooks per Referenz geändert haben
 * (proper-filenames benennt um). Nur während eines Uploads der Bridge.
 */
#[AsHook('postUpload', priority: -10000)]
class UploadedFilesListener
{
    /**
     * @param array<int, string> $files
     */
    public function __invoke(array $files): void
    {
        if (null !== AgentUpload::$written) {
            AgentUpload::$final = array_values($files);
        }
    }
}
