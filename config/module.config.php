<?php
declare(strict_types=1);

namespace Pidmr;

use Laminas\ServiceManager\Factory\InvokableFactory;
use Pidmr\Form\ConfigForm;
use Pidmr\Service\PidmrClient;
use Pidmr\Service\PidmrClientFactory;
use Pidmr\Service\ViewHelper\PidmrResolveFactory;

return [
    'translator' => [
        'translation_file_patterns' => [
            [
                'type' => 'gettext',
                'base_dir' => dirname(__DIR__) . '/language',
                'pattern' => '%s.mo',
                'text_domain' => null,
            ],
        ],
    ],
    'service_manager' => [
        'factories' => [
            PidmrClient::class => PidmrClientFactory::class,
        ],
    ],
    'form_elements' => [
        'factories' => [
            ConfigForm::class => InvokableFactory::class,
        ],
    ],
    'view_helpers' => [
        'factories' => [
            'pidmrResolve' => PidmrResolveFactory::class,
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            dirname(__DIR__) . '/view',
        ],
    ],
];
