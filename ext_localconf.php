<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Not a request-lifetime cache with an expiry policy - a local, file-backed
// mirror of whatever ownmemoryschema:fetch last fetched from OwnMemory for a URL
// (plus short-lived entries from the middleware's one-off live-fallback for
// a URL nobody has fetched yet). See Classes/Service/SchemaOrgClient.php.
// 'groups' must be set explicitly - without it, the cache still defaults to
// group "all" once created, but `cache:flush` builds its group list from the
// configured 'groups' keys *before* any cache is created, so an omitted key
// here means `cache:flush` (and the Caches backend module) silently skip it.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['ownmemoryschema'] ??= [
    'frontend' => \TYPO3\CMS\Core\Cache\Frontend\VariableFrontend::class,
    'backend' => \TYPO3\CMS\Core\Cache\Backend\SimpleFileBackend::class,
    'options' => [],
    'groups' => ['system'],
];
