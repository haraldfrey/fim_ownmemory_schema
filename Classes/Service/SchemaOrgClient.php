<?php

declare(strict_types=1);

namespace Fim\OwnmemorySchema\Service;

use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Talks to OwnMemory's schemaorgplugin `get_schema` endpoint and manages the
 * local store SchemaOrgInjector reads from. The frontend only ever waits on
 * OwnMemory once, the first time a given URL is requested (see
 * SchemaOrgInjector::fetchAndRememberOnce()) - everything after that is kept
 * warm by the `ownmemoryschema:fetch` scheduler command (Classes/Command), so an
 * unreachable or slow OwnMemory never affects a real page view.
 */
readonly class SchemaOrgClient
{
    /** Lifetime for entries written by the ownmemoryschema:fetch scheduler command - generous so a missed/delayed cron run doesn't make entries disappear mid-gap. */
    public const int CRON_LIFETIME = 2 * 3600;

    /** Lifetime for a successful one-off live fallback fetch (a URL the cron hasn't reached yet). Short, so the regular cron-written value takes over soon. */
    public const int FALLBACK_LIFETIME = 900;

    /** Lifetime for a negative result (no schema.org data for this URL yet / request failed), so an untracked page doesn't trigger a live call on every single page view. */
    private const int NEGATIVE_LIFETIME = 300;

    private const string CACHE_IDENTIFIER_PREFIX = 'ownmemoryschema_';

    /**
     * Set once in the constructor: true if apiBaseUrl is configured but
     * doesn't start with "https://" - the bearer token would otherwise go
     * out in plaintext. Fails closed (isEnabled() becomes false) rather
     * than silently sending the token over an insecure connection.
     */
    private readonly bool $apiBaseUrlIsInsecure;

    public function __construct(
        private RequestFactoryInterface $requestFactory,
        private FrontendInterface $cache,
        private LoggerInterface $logger,
        private bool $enabled,
        private string $apiBaseUrl,
        private string $apiToken,
        private string $scope,
    ) {
        $this->apiBaseUrlIsInsecure = $apiBaseUrl !== '' && !str_starts_with($apiBaseUrl, 'https://');
        if ($this->apiBaseUrlIsInsecure) {
            $this->logger->error('ownmemory-schema: OWNMSCHEMA_API_BASE_URL must use https:// (the bearer token would otherwise be sent in plaintext) - disabling until fixed.');
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->apiToken !== '' && !$this->apiBaseUrlIsInsecure;
    }

    public function hasCacheEntry(string $pageUrl): bool
    {
        return $this->cache->has($this->cacheIdentifier($pageUrl));
    }

    /**
     * @return string|null the stored JSON-LD, or null if nothing is stored
     *   for this URL (never fetched) or a negative result was stored
     *   (fetched, but OwnMemory had no data / the request failed).
     */
    public function getCached(string $pageUrl): ?string
    {
        $entry = $this->cache->get($this->cacheIdentifier($pageUrl));
        return is_array($entry) ? ($entry['json'] ?? null) : null;
    }

    /**
     * Calls OwnMemory directly. Used by the scheduler command (generous
     * timeout, runs in the background) and, as a one-off exception, by the
     * middleware for a URL that has no cache entry at all yet (short
     * timeout, so an unreachable OwnMemory can only ever add a fraction of
     * a second to a single page load, never hang it).
     */
    public function fetchLive(string $pageUrl, float $timeout = 2.0): ?string
    {
        $requestUrl = sprintf(
            '%s/api/extensions/plugin/schemaorgplugin/get_schema?%s',
            rtrim($this->apiBaseUrl, '/'),
            http_build_query(['url' => $pageUrl, 'scope' => $this->scope]),
        );

        try {
            // http_errors disabled: a 401/500 is a normal, documented outcome
            // here (bad token / "no data for this URL yet"), not a transport
            // failure - we want the response, not an exception, for those.
            $response = $this->requestFactory->request($requestUrl, 'GET', [
                'headers' => ['Authorization' => 'Bearer ' . $this->apiToken],
                'timeout' => $timeout,
                'connect_timeout' => min($timeout, 2.0),
                'http_errors' => false,
            ]);
        } catch (\Throwable $exception) {
            // Only genuine transport failures land here now (connection
            // refused, DNS failure, timeout) - worth a warning.
            $this->logger->warning('ownmemory-schema: get_schema request failed for {url}: {message}', [
                'url' => $pageUrl,
                'message' => $exception->getMessage(),
            ]);
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            // Covers the documented "no schema.org data for this URL yet" 500
            // response and a bad/missing token (401) - both routine, not
            // worth logging as a warning.
            return null;
        }

        $body = (string)$response->getBody();
        if ($body === '' || json_decode($body) === null) {
            $this->logger->warning('ownmemory-schema: get_schema returned a non-JSON body for {url}', ['url' => $pageUrl]);
            return null;
        }

        return $body;
    }

    public function storeSuccess(string $pageUrl, string $json, int $lifetime): void
    {
        $this->cache->set($this->cacheIdentifier($pageUrl), ['json' => $json], [], $lifetime);
    }

    public function storeNegative(string $pageUrl): void
    {
        $this->cache->set($this->cacheIdentifier($pageUrl), ['json' => null], [], self::NEGATIVE_LIFETIME);
    }

    private function cacheIdentifier(string $pageUrl): string
    {
        return self::CACHE_IDENTIFIER_PREFIX . sha1($pageUrl);
    }
}
