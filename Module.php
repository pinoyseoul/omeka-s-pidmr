<?php
declare(strict_types=1);

namespace Pidmr;

use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Module\AbstractModule;
use Pidmr\Form\ConfigForm;
use Pidmr\Service\PidmrClient;

class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function getConfigForm(PhpRenderer $renderer)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $form = $services->get('FormElementManager')->get(ConfigForm::class);

        $form->setData([
            'pidmr_api_url' => $settings->get('pidmr_api_url', PidmrClient::DEFAULT_BASE_URL),
            'pidmr_fallback_url' => $settings->get('pidmr_fallback_url', PidmrClient::DEFAULT_FALLBACK_URL),
            'pidmr_custom_resolver_url' => $settings->get('pidmr_custom_resolver_url', ''),
            'pidmr_timeout_seconds' => $settings->get('pidmr_timeout_seconds', 5),
            'pidmr_cache_ttl_hours' => $settings->get('pidmr_cache_ttl_hours', 24),
            'pidmr_enable_direct_fallback' => $settings->get('pidmr_enable_direct_fallback', true),
            'pidmr_properties' => $settings->get('pidmr_properties', 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn'),
            'pidmr_emit_signposting' => $settings->get('pidmr_emit_signposting', true),
            'pidmr_show_public_block' => $settings->get('pidmr_show_public_block', true),
        ]);

        $form->prepare();

        return $renderer->formCollection($form, false);
    }

    public function handleConfigForm(AbstractController $controller)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $form = $services->get('FormElementManager')->get(ConfigForm::class);
        $params = $controller->params()->fromPost();

        $form->setData($params);
        if (!$form->isValid()) {
            $controller->messenger()->addFormErrors($form);
            return false;
        }

        $data = $form->getData();
        $settings->set('pidmr_api_url', trim((string) ($data['pidmr_api_url'] ?? PidmrClient::DEFAULT_BASE_URL)));
        $settings->set('pidmr_fallback_url', trim((string) ($data['pidmr_fallback_url'] ?? '')));
        $settings->set('pidmr_custom_resolver_url', trim((string) ($data['pidmr_custom_resolver_url'] ?? '')));
        $settings->set('pidmr_timeout_seconds', max(1, min(30, (int) ($data['pidmr_timeout_seconds'] ?? 5))));
        $settings->set('pidmr_cache_ttl_hours', max(0, min(168, (int) ($data['pidmr_cache_ttl_hours'] ?? 24))));
        $settings->set('pidmr_enable_direct_fallback', !empty($data['pidmr_enable_direct_fallback']));
        $settings->set('pidmr_properties', trim((string) ($data['pidmr_properties'] ?? 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn')));
        $settings->set('pidmr_emit_signposting', !empty($data['pidmr_emit_signposting']));
        $settings->set('pidmr_show_public_block', !empty($data['pidmr_show_public_block']));

        return true;
    }

    public function uninstall(ServiceLocatorInterface $serviceLocator): void
    {
        $settings = $serviceLocator->get('Omeka\Settings');
        foreach ([
            'pidmr_api_url',
            'pidmr_fallback_url',
            'pidmr_custom_resolver_url',
            'pidmr_timeout_seconds',
            'pidmr_cache_ttl_hours',
            'pidmr_enable_direct_fallback',
            'pidmr_properties',
            'pidmr_emit_signposting',
            'pidmr_show_public_block',
        ] as $key) {
            $settings->delete($key);
        }

        // Remove temporary file cache created by PidmrClient
        $cacheDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'omeka-s-pidmr-cache';
        if (is_dir($cacheDir)) {
            foreach (glob($cacheDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($cacheDir);
        }
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        // Public item page: emit FAIR Signposting <link> tags and optional resolved PID links block
        $sharedEventManager->attach(
            'Omeka\Controller\Site\Item',
            'view.show.after',
            [$this, 'onSiteItemShowAfter']
        );

        // Admin item sidebar: display PID validation and 3-mode resolution panel
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Item',
            'view.show.sidebar',
            [$this, 'onAdminItemShowAfter']
        );
    }

    public function onSiteItemShowAfter(Event $event): void
    {
        try {
            $services = $this->getServiceLocator();
            $settings = $services->get('Omeka\Settings');
            $emitSignposting = (bool) $settings->get('pidmr_emit_signposting', true);
            $showPublicBlock = (bool) $settings->get('pidmr_show_public_block', true);
            if (!$emitSignposting && !$showPublicBlock) {
                return;
            }

            $view = $event->getTarget();
            $item = $view->item ?? null;
            if (!$item instanceof ItemRepresentation) {
                return;
            }

            $resolved = $this->resolveItemIdentifiers($item);
            if (empty($resolved)) {
                return;
            }

            if ($emitSignposting) {
                foreach ($resolved as $entry) {
                    if (!empty($entry['landingpage'])) {
                        $view->headLink([
                            'rel' => 'cite-as',
                            'href' => $entry['landingpage'],
                        ]);
                    }
                    if (!empty($entry['metadata'])) {
                        $view->headLink([
                            'rel' => 'describedby',
                            'href' => $entry['metadata'],
                        ]);
                    }
                }
            }

            if ($showPublicBlock) {
                echo $view->partial('pidmr/site-item-links', [
                    'resolved' => $resolved,
                ]);
            }
        } catch (\Throwable $e) {
            // Never break public Omeka S item rendering on upstream resolver errors
        }
    }

    public function onAdminItemShowAfter(Event $event): void
    {
        try {
            $view = $event->getTarget();
            $item = $view->item ?? null;
            if (!$item instanceof ItemRepresentation) {
                return;
            }

            $resolved = $this->resolveItemIdentifiers($item);
            if (empty($resolved)) {
                return;
            }

            echo $view->partial('pidmr/admin-item-panel', [
                'resolved' => $resolved,
            ]);
        } catch (\Throwable $e) {
            // Never break admin Omeka S item rendering on upstream resolver errors
        }
    }

    /**
     * Extracts candidate persistent identifiers from configured Omeka S properties
     * and resolves them through PidmrClient.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function resolveItemIdentifiers(ItemRepresentation $item): array
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        /** @var PidmrClient $client */
        $client = $services->get(PidmrClient::class);

        $rawProps = (string) $settings->get('pidmr_properties', 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn');
        $terms = array_values(array_filter(array_map('trim', explode(',', $rawProps))));
        if (empty($terms)) {
            $terms = ['dcterms:identifier'];
        }

        $seen = [];
        $results = [];

        // 1. Interop with omeka-s-modules/PersistentIdentifiers (pid_items) if installed
        try {
            $api = $services->get('Omeka\ApiManager');
            $pidItems = $api->search('pid_items', ['item_id' => $item->id()])->getContent();
            if (is_array($pidItems)) {
                foreach ($pidItems as $pidItem) {
                    if (is_object($pidItem) && method_exists($pidItem, 'pid')) {
                        $officialPid = trim((string) $pidItem->pid());
                        if ($officialPid !== '' && !isset($seen[$officialPid])) {
                            $seen[$officialPid] = true;
                            $bundle = $client->resolveAllModes($officialPid);
                            if ($bundle !== null) {
                                $bundle['property'] = 'PersistentIdentifiers';
                                $results[] = $bundle;
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // PersistentIdentifiers module not installed; continue to metadata properties
        }

        foreach ($terms as $term) {
            $values = $item->value($term, ['all' => true]);
            if (!is_array($values)) {
                continue;
            }
            foreach ($values as $value) {
                $uri = method_exists($value, 'uri') ? trim((string) $value->uri()) : '';
                $literal = trim((string) $value->value());
                // Check URI first so labeled Omeka S URI links (e.g. URI=DOI, label="Record") are resolved
                $candidate = $uri !== '' ? $uri : $literal;
                if ($candidate === '' || isset($seen[$candidate])) {
                    continue;
                }
                $seen[$candidate] = true;

                $bundle = $client->resolveAllModes($candidate);
                if ($bundle !== null) {
                    $bundle['property'] = $term;
                    $results[] = $bundle;
                }
            }
        }

        return $results;
    }
}
