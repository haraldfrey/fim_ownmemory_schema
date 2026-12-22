<?php

declare(strict_types=1);

return [
    'frontend' => [
        'fim-ownmemory-schema/schema-org-injector' => [
            'target' => \Fim\OwnmemorySchema\Middleware\SchemaOrgInjector::class,
            'after' => [
                'typo3/cms-frontend/prepare-tsfe-rendering',
            ],
            'before' => [
                'typo3/cms-frontend/content-length-headers',
            ],
        ],
    ],
];
