<?php

declare(strict_types=1);

namespace Fim\OwnmemorySchema\Middleware;

use Fim\OwnmemorySchema\Service\SchemaOrgClient;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Frontend\Page\PageInformation;

/**
 * Embeds OwnMemory-generated Schema.org JSON-LD into the page, read from
 * SchemaOrgClient's local store. Modeled on the udg_ai_structureddata
 * extension's StructuredDataInjector (same injection/Content-Length
 * handling), but sourced from a remote API instead of a local DB table.
 */
readonly class SchemaOrgInjector implements MiddlewareInterface
{
    public function __construct(
        private SchemaOrgClient $client,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        if (!$this->client->isEnabled()) {
            return $response;
        }

        if (!str_contains($response->getHeaderLine('Content-Type'), 'text/html') || $response->getStatusCode() !== 200) {
            return $response;
        }

        $pageUrl = $this->resolveProductionUrl($request);
        if ($pageUrl === null) {
            return $response;
        }

        $json = $this->client->hasCacheEntry($pageUrl)
            ? $this->client->getCached($pageUrl)
            : $this->fetchAndRememberOnce($pageUrl);

        if ($json === null) {
            return $response;
        }

        return $this->injectIntoBody($response, $json);
    }

    /**
     * Builds the exact same URL FetchSchemaCommand would generate for this
     * page/language, from the page id and language TYPO3 already resolved
     * for this request - not from the request's raw path. That's what makes
     * this reliably match the cron-populated cache entry: no path-string
     * guessing about what the "canonical" form of a given URL looks like
     * (e.g. the homepage's request path is bare "/", but its real, routed
     * URL - the one OwnMemory actually tracks - is ".../index.html").
     *
     * The host must be the site's real production host - no matter which
     * host this request actually came in on (local dev domain, staging, a
     * customer's preview domain, ...). Site::getBase() resolves
     * `baseVariants` against the current applicationContext, which varies by
     * environment, so the raw, unresolved `base:` from config.yaml is used
     * instead (same reasoning as FetchSchemaCommand).
     */
    private function resolveProductionUrl(ServerRequestInterface $request): ?string
    {
        $site = $request->getAttribute('site');
        $pageInformation = $request->getAttribute('frontend.page.information');
        $language = $request->getAttribute('language');
        if (!$site instanceof Site || !$pageInformation instanceof PageInformation || !$language instanceof SiteLanguage) {
            return null;
        }

        $generatedUri = $site->getRouter()->generateUri($pageInformation->getId(), ['_language' => $language], '', RouterInterface::ABSOLUTE_URL);
        $productionBase = new Uri($site->getConfiguration()['base'] ?? (string)$site->getBase());

        return (string)$generatedUri
            ->withScheme($productionBase->getScheme())
            ->withHost($productionBase->getHost())
            ->withPort($productionBase->getPort());
    }

    /**
     * The one exception to "the frontend never calls OwnMemory directly":
     * a URL with no cache entry at all yet (neither a successful fetch nor
     * a negative result) is fetched live, once, with a short timeout, and
     * remembered either way so this doesn't repeat on the next page view.
     */
    private function fetchAndRememberOnce(string $pageUrl): ?string
    {
        $json = $this->client->fetchLive($pageUrl);
        if ($json !== null) {
            $this->client->storeSuccess($pageUrl, $json, SchemaOrgClient::FALLBACK_LIFETIME);
        } else {
            $this->client->storeNegative($pageUrl);
        }
        return $json;
    }

    private function injectIntoBody(ResponseInterface $response, string $json): ResponseInterface
    {
        $body = (string)$response->getBody();

        // Valid JSON escapes, so the data is unchanged for consumers - just
        // prevents the sequences from prematurely closing the <script> tag
        // or triggering HTML comment parsing inside it.
        $safeJson = strtr($json, [
            '</' => '<\/',
            '<!--' => '\u003c!--',
        ]);
        $scriptTag = PHP_EOL . '<script type="application/ld+json" id="ownmemory-schema-jsonld">' . $safeJson . '</script>' . PHP_EOL;

        $body = str_contains($body, '</head>')
            ? str_replace('</head>', $scriptTag . '</head>', $body)
            : $body . $scriptTag;

        // Content-Length is now stale (body grew) - drop it so the browser
        // doesn't truncate the response at the old length.
        $headers = [];
        foreach ($response->getHeaders() as $name => $value) {
            if (strcasecmp($name, 'Content-Length') !== 0) {
                $headers[$name] = $value;
            }
        }

        return new HtmlResponse($body, $response->getStatusCode(), $headers);
    }
}
