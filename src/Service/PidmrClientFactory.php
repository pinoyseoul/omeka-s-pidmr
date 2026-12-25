<?php
declare(strict_types=1);

namespace Pidmr\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class PidmrClientFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null): PidmrClient
    {
        $settings = $services->get('Omeka\Settings');

        $baseUrls = [
            (string) $settings->get('pidmr_api_url', PidmrClient::DEFAULT_BASE_URL),
            (string) $settings->get('pidmr_fallback_url', PidmrClient::DEFAULT_FALLBACK_URL),
            (string) $settings->get('pidmr_custom_resolver_url', ''),
        ];

        $timeout = (int) $settings->get('pidmr_timeout_seconds', 5);
        $enableFallback = (bool) $settings->get('pidmr_enable_direct_fallback', true);
        $cacheTtlHours = max(0, min(168, (int) $settings->get('pidmr_cache_ttl_hours', 24)));

        // Use Omeka S core HTTP client when available
        $httpClient = $services->has('Omeka\HttpClient') ? $services->get('Omeka\HttpClient') : null;
        $httpGet = null;

        if ($httpClient !== null) {
            $httpGet = static function (string $url, int $timeoutSeconds) use ($httpClient): array {
                try {
                    $client = clone $httpClient;
                    $client->resetParameters();
                    $client->setUri($url);
                    $client->setMethod('GET');
                    $client->setOptions(['timeout' => $timeoutSeconds]);
                    $client->setHeaders([
                        'Accept' => 'application/json',
                        'User-Agent' => 'omeka-s-pidmr/0.1.0',
                    ]);
                    $response = $client->send();
                    return [
                        'status' => (int) $response->getStatusCode(),
                        'body' => (string) $response->getBody(),
                    ];
                } catch (\Throwable $e) {
                    return ['status' => 0, 'body' => ''];
                }
            };
        }

        return new PidmrClient($baseUrls, $timeout, $enableFallback, $httpGet, $cacheTtlHours * 3600);
    }
}
