<?php
declare(strict_types=1);

namespace Pidmr\Service\ViewHelper;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Pidmr\Service\PidmrClient;
use Pidmr\View\Helper\PidmrResolve;

class PidmrResolveFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null): PidmrResolve
    {
        return new PidmrResolve($services->get(PidmrClient::class));
    }
}
