<?php

declare(strict_types=1);

namespace Fim\OwnmemorySchema\Command;

use Fim\OwnmemorySchema\Service\SchemaOrgClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Domain\Repository\PageRepository;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Fetches OwnMemory-generated Schema.org JSON-LD for every page/language of
 * every site and stores it via SchemaOrgClient, so SchemaOrgInjector never
 * has to call OwnMemory during a real page view. Meant to run on a TYPO3
 * Scheduler task (e.g. every 30-60 minutes, matching OwnMemory's own
 * roughly hourly re-crawl interval) - schedule it in the Scheduler backend
 * module ("Execute console commands" task), not via a separate system cron.
 */
#[AsCommand(
    name: 'ownmemoryschema:fetch',
    description: 'Fetches OwnMemory-generated Schema.org JSON-LD for every page and stores it locally, so the frontend never has to call OwnMemory during a real page view.',
)]
final class FetchSchemaCommand extends Command
{
    public function __construct(
        private readonly SchemaOrgClient $client,
        private readonly SiteFinder $siteFinder,
        private readonly ConnectionPool $connectionPool,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->client->isEnabled()) {
            $io->note('ownmemoryschema is disabled (set OWNMEMORYSCHEMA_ENABLED=1 and OWNMEMORYSCHEMA_API_TOKEN in .env) - nothing to do.');
            return Command::SUCCESS;
        }

        $fetched = 0;
        $skipped = 0;

        foreach ($this->siteFinder->getAllSites() as $site) {
            $productionBase = new Uri($site->getConfiguration()['base'] ?? (string)$site->getBase());

            // collectPageIds() only ever queries `pid = $pageId`, so it never
            // returns the root page itself (the homepage) - only its
            // children. Without this, the homepage would never be
            // cron-prefetched at all.
            $pageIds = [$site->getRootPageId(), ...$this->collectPageIds($site->getRootPageId())];

            foreach ($pageIds as $pageId) {
                foreach ($site->getAllLanguages() as $language) {
                    try {
                        // Site::getBase()/the router resolve `baseVariants` against the
                        // *current* applicationContext - which differs between a CLI/cron
                        // run and a backend-triggered scheduler run (DDEV sets
                        // TYPO3_CONTEXT=Development only for the web/FPM pool). OwnMemory
                        // only ever tracks the real production host, so the host here must
                        // always be the raw, unresolved `base:` from config.yaml, never
                        // whichever variant happens to apply to this process.
                        $generatedUri = $site->getRouter()->generateUri($pageId, ['_language' => $language], '', RouterInterface::ABSOLUTE_URL);
                        $url = (string)$generatedUri
                            ->withScheme($productionBase->getScheme())
                            ->withHost($productionBase->getHost())
                            ->withPort($productionBase->getPort());
                    } catch (\Throwable $exception) {
                        $io->writeln(sprintf('  skip page %d (%s): %s', $pageId, $language->getTwoLetterIsoCode(), $exception->getMessage()), OutputInterface::VERBOSITY_VERBOSE);
                        $skipped++;
                        continue;
                    }

                    $json = $this->client->fetchLive($url, 10.0);
                    if ($json !== null) {
                        $this->client->storeSuccess($url, $json, SchemaOrgClient::CRON_LIFETIME);
                        $fetched++;
                        $io->writeln('  ok: ' . $url, OutputInterface::VERBOSITY_VERBOSE);
                    } else {
                        $skipped++;
                        $io->writeln('  no data: ' . $url, OutputInterface::VERBOSITY_VERBOSE);
                    }
                }
            }
        }

        $io->success(sprintf('ownmemoryschema:fetch done - %d page/language URLs stored, %d skipped (no data yet or not reachable).', $fetched, $skipped));
        return Command::SUCCESS;
    }

    /**
     * @return int[] uids of all non-hidden, standard (doktype 1) default-language
     *   pages under $pageId. Sysfolders are traversed into but not fetched
     *   themselves; page languages are handled separately via
     *   Site::getAllLanguages(), not via translated page rows here.
     */
    private function collectPageIds(int $pageId): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll()->add(new DeletedRestriction())->add(new HiddenRestriction());

        $rows = $queryBuilder
            ->select('uid', 'doktype')
            ->from('pages')
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)),
                $queryBuilder->expr()->eq('sys_language_uid', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->orderBy('sorting')
            ->executeQuery()
            ->fetchAllAssociative();

        $pageIds = [];
        foreach ($rows as $row) {
            $doktype = (int)$row['doktype'];
            $uid = (int)$row['uid'];

            if ($doktype === PageRepository::DOKTYPE_SYSFOLDER) {
                array_push($pageIds, ...$this->collectPageIds($uid));
                continue;
            }
            if ($doktype !== PageRepository::DOKTYPE_DEFAULT) {
                continue;
            }

            $pageIds[] = $uid;
            array_push($pageIds, ...$this->collectPageIds($uid));
        }

        return $pageIds;
    }
}
