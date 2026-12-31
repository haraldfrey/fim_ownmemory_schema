# fim/ownmemory-schema

TYPO3 v14 extension that embeds [OwnMemory](https://ownmemory.de)-generated Schema.org JSON-LD into a site's pages.

## Requirements

- A running OwnMemory instance - self-hosted software, download it at [ownmemory.de](https://ownmemory.de).
- The `schemaorgplugin` plugin installed on that OwnMemory instance - this extension is just a client for its `get_schema` endpoint and does nothing on its own without it.

- `Classes/Service/SchemaOrgClient.php` talks to OwnMemory's `schemaorgplugin` `get_schema` endpoint and manages a local, file-backed cache.
- `Classes/Middleware/SchemaOrgInjector.php` injects the cached JSON-LD into the page `<head>`. The frontend only ever calls OwnMemory directly once per URL (the first time it's requested, with a short timeout) - everything after that is served from cache.
- `Classes/Command/FetchSchemaCommand.php` (`ownmemoryschema:fetch`) proactively fetches every page/language of every site and keeps the cache warm, so a real page view never has to wait on OwnMemory. Schedule it via the TYPO3 Scheduler ("Execute console commands" task), e.g. every 30-60 minutes.

Shared across multiple sites - not specific to any one project. Each consuming site configures its own `OWNMSCHEMA_API_BASE_URL` (your OwnMemory instance's API base URL), `OWNMSCHEMA_SCOPE` (the identifier OwnMemory uses to tell sites apart) and API token via environment variables (see `Configuration/Services.yaml` for the full list: `OWNMSCHEMA_ENABLED`, `OWNMSCHEMA_API_BASE_URL`, `OWNMSCHEMA_API_TOKEN`, `OWNMSCHEMA_SCOPE`) - none of them have a default, so the extension stays disabled until all are set. These env var names deliberately kept their original `OWNMSCHEMA_*` prefix (not renamed to match this package's own `fim/ownmemory-schema`/`fim_ownmemory_schema` name), so existing deployments don't need their `.env` touched just because this extension moved into its own repo.

Pulled in via a Composer `vcs` repository (this repo lives in its own GitLab project, not as a path-repo inside any one consuming project):

```json
"repositories": [
    {"type": "vcs", "url": "<your internal GitLab/GitHub URL for this repo>"}
],
"require": {
    "fim/ownmemory-schema": "dev-main"
}
```
