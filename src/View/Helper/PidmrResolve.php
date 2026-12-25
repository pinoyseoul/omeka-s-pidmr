<?php
declare(strict_types=1);

namespace Pidmr\View\Helper;

use Laminas\View\Helper\AbstractHelper;
use Pidmr\Service\PidmrClient;

/**
 * View helper exposing PIDMR resolution to Omeka S themes:
 *   $resolved = $this->pidmrResolve('10.5281/zenodo.11192206');
 */
class PidmrResolve extends AbstractHelper
{
    private PidmrClient $client;

    public function __construct(PidmrClient $client)
    {
        $this->client = $client;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function __invoke(string $pid, ?string $mode = null): ?array
    {
        if ($mode !== null) {
            return $this->client->resolve($pid, $mode);
        }
        return $this->client->resolveAllModes($pid);
    }
}
