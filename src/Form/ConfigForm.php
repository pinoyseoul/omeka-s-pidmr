<?php
declare(strict_types=1);

namespace Pidmr\Form;

use Laminas\Form\Element;
use Laminas\Form\Form;
use Pidmr\Service\PidmrClient;

class ConfigForm extends Form
{
    public function init(): void
    {
        $this->add([
            'name' => 'pidmr_api_url',
            'type' => Element\Url::class,
            'options' => [
                'label' => 'Primary EOSC PIDMR API URL', // @translate
                'info' => 'Base URL of the EOSC PID Meta Resolver API (default: https://api.pidmr.argo.grnet.gr).', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_api_url',
                'required' => true,
                'placeholder' => PidmrClient::DEFAULT_BASE_URL,
            ],
        ]);

        $this->add([
            'name' => 'pidmr_fallback_url',
            'type' => Element\Url::class,
            'options' => [
                'label' => 'Fallback PIDMR API URL', // @translate
                'info' => 'Optional secondary PIDMR API URL tried on TLS, timeout, or 5xx errors (default: https://api.pidmr.devel.argo.grnet.gr).', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_fallback_url',
                'required' => false,
                'placeholder' => PidmrClient::DEFAULT_FALLBACK_URL,
            ],
        ]);

        $this->add([
            'name' => 'pidmr_custom_resolver_url',
            'type' => Element\Url::class,
            'options' => [
                'label' => 'Optional Custom PIDMR-Compatible Resolver URL', // @translate
                'info' => 'Optional custom resolver base URL supporting /v1/metaresolvers/resolve, tried after the primary and fallback PIDMR hosts.', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_custom_resolver_url',
                'required' => false,
            ],
        ]);

        $this->add([
            'name' => 'pidmr_timeout_seconds',
            'type' => Element\Number::class,
            'options' => [
                'label' => 'HTTP Timeout (seconds)', // @translate
                'info' => 'Strict timeout per request so item pages never hang when an upstream resolver is slow (1 to 30 seconds).', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_timeout_seconds',
                'min' => 1,
                'max' => 30,
                'value' => 5,
            ],
        ]);

        $this->add([
            'name' => 'pidmr_cache_ttl_hours',
            'type' => Element\Number::class,
            'options' => [
                'label' => 'Resolution Cache TTL (hours)', // @translate
                'info' => 'Cache resolved PID links in the system temp directory to keep public item pages fast (0 to disable, default 24 hours).', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_cache_ttl_hours',
                'min' => 0,
                'max' => 168,
                'value' => 24,
            ],
        ]);

        $this->add([
            'name' => 'pidmr_enable_direct_fallback',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Enable Direct Canonical Resolver Fallback', // @translate
                'info' => 'Fall back to standard public resolvers (doi.org, n2t.net, hdl.handle.net, archive.softwareheritage.org, arxiv.org, web.isan.org, isbn.de, portal.issn.org) if PIDMR is unreachable.', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_enable_direct_fallback',
            ],
        ]);

        $this->add([
            'name' => 'pidmr_properties',
            'type' => Element\Text::class,
            'options' => [
                'label' => 'Properties to Scan for PIDs', // @translate
                'info' => 'Comma-separated Omeka S property terms (default: dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn).', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_properties',
                'value' => 'dcterms:identifier, bibo:doi, bibo:isbn, bibo:issn',
            ],
        ]);

        $this->add([
            'name' => 'pidmr_emit_signposting',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Emit FAIR Signposting Links', // @translate
                'info' => 'Add RFC 8288 <link rel="cite-as"> and <link rel="describedby"> tags to public item pages.', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_emit_signposting',
            ],
        ]);

        $this->add([
            'name' => 'pidmr_show_public_block',
            'type' => Element\Checkbox::class,
            'options' => [
                'label' => 'Show Resolved PID Links on Public Item Pages', // @translate
                'info' => 'Render Landing Page, Metadata, and Resource resolution links below public item metadata.', // @translate
            ],
            'attributes' => [
                'id' => 'pidmr_show_public_block',
            ],
        ]);

        $inputFilter = $this->getInputFilter();
        $inputFilter->add(['name' => 'pidmr_fallback_url', 'required' => false, 'allow_empty' => true]);
        $inputFilter->add(['name' => 'pidmr_custom_resolver_url', 'required' => false, 'allow_empty' => true]);
        $inputFilter->add(['name' => 'pidmr_properties', 'required' => false, 'allow_empty' => true]);
    }
}
