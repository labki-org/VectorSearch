# VectorSearch for MediaWiki

VectorSearch is a standalone extension that stores embeddings in MediaWiki's MariaDB database. It provides asynchronous indexing, an Action API, a browser search form, and a semantic map.

## Installation

Use MediaWiki 1.46 and MariaDB 11.8.10 or later. The release was tested on stock MediaWiki 1.46.2 with MariaDB 11.8.10. On MariaDB 10.11, leave VectorSearch disabled. Place this repository in the wiki's `extensions/VectorSearch` directory. Add this to `LocalSettings.php`:

```php
wfLoadExtension( 'VectorSearch' );
$wgVectorSearchEnabled = true;
```

Run `php maintenance/run.php update` to create the extension tables. Loading the extension alone leaves storage disabled by default. Turning off `$wgVectorSearchEnabled` skips the extension schema hook and preserves its tables.

## Upgrading

Replace the extension checkout with the release, run `php maintenance/run.php update` from the MediaWiki install directory, and restart the job runner. Existing chunks stay searchable when the embedding endpoint, model, and extraction policy are unchanged. Upgrading from an earlier development version with structured indexing enabled changes the extraction policy. Run reconciliation with `--all --queue` to rebuild those chunks under the new policy. Upgrading from 0.1.0 to 0.1.1 needs no schema change or rebuild. Restart the job runner so it can run the new `vectorSearchReconcile` jobs. Upgrading from 0.1.1 to 0.1.2 needs no schema change, rebuild, or job runner restart; it fixes `Special:VectorSearch`, whose script did not load. Upgrading from 0.1.2 to 0.2.0 needs no schema change, rebuild, or job runner restart; it adds the semantic map at `Special:VectorSearch/Map`, linked from each `Special:VectorSearch` result. Upgrading from 0.2.0 to 0.3.0 needs no schema change. Wikis with structured indexing enabled get a new extraction policy, which indexes table rows and subobject entries as their own chunks, and must rebuild with `--all --queue`. Until the rebuild finishes, search and the map show only pages already re-embedded. Wikis using the default policy need no rebuild. Upgrading from 0.3.0 to 0.4.0 needs no schema change, rebuild, or job runner restart. Search and the map no longer require a logged-in account, so any group with the `vectorsearch` right can use them; check which groups hold it before upgrading. See [Rights](#rights) to open them to anonymous visitors. Upgrading from 0.4.0 to 0.4.1 needs no schema change, rebuild, or job runner restart; the map stays cached for a day instead of about a minute when it takes more than seven seconds to build, and builds faster. Upgrading from 0.4.1 to 0.5.0 needs no schema change, rebuild, or job runner restart; it adds a 3D view of the map, and the map's cached layouts are rebuilt once because each page now carries a third starting coordinate. Upgrading from 0.6.0 to 0.7.0 needs no schema change or rebuild. Restart the job runner so it runs the new `vectorSearchMapBuild` jobs, which build and store the semantic map; the first map request after the upgrade builds it once (or, above `$wgVectorSearchMapMaxPages`, queues it). Clients of `action=vectorsearchmap` must read each page's neighbours from the `neighbors` and `distances` lists, which replace `[index, distance]` pairs. On wikis with Semantic MediaWiki, the map lists a selected page's typed relations.

## Background indexing

The embedding adapter supports OpenAI-compatible HTTPS endpoints that return 768-dimensional float vectors. Set `$wgVectorSearchNamespaces` to a list of approved namespace IDs to enable indexing. The default is an empty list. Set `$wgVectorSearchEmbeddingEndpoint` to the operator-approved endpoint, `$wgVectorSearchEmbeddingModel` to the model name (default `text-embedding-3-small`), and `$wgVectorSearchEmbeddingApiKey` from a deployment secret. Only approve namespaces whose eligible source can be sent to the selected provider. Run the MediaWiki job worker to process changes. Restart old workers when changing the provider so a single configuration owns publication.

Set `$wgVectorSearchIndexStructuredValues = true;` to index literal named template arguments with their field names. For example, `|review_status=Proposed` becomes `review status: Proposed` and `[[Status::Proposed]]` becomes `Status: Proposed`. This is off by default. Parser functions remain excluded, and extraction uses raw source without template expansion. The opt-in also indexes what a reader sees in tables. Each table row becomes its own chunk, labelled with the column headers and caption, for example `Kind: Task; Use: Work to do`. Hidden rows and cells, nested tables and templates in cells are left out. Each `{{Name/subobject|...}}` call, as SemanticSchemas generates for repeated entries, also becomes its own chunk under the section path plus `Name`. These record chunks follow the page's prose, so a page with many rows or entries cannot use up the chunk limit before its prose, and the page's lead chunk stays about the page itself. Enable it only if these values can be sent to the embedding provider and included in search excerpts. After changing the setting, restart workers and use reconciliation to rebuild the index. Search uses chunks from the active policy as they become available.

## Backfill and repair

Run `php maintenance/run.php "$PWD/extensions/VectorSearch/maintenance/ReconcileIndex.php"` to inspect the first batch of index state. Add `--queue` to enqueue work for missing, stale, or excluded entries. The command prints counts and a `nextAfter` page ID. Pass it as `--after` to resume at that cursor. Use `--limit` (1–1,000) to set the maximum number of page IDs per batch.

Add `--all` to scan through the last batch in one invocation and print a single summary with totals and a null cursor. Schedule the following command from the MediaWiki install directory via cron or a systemd timer, alongside the regular MediaWiki job runner.

```sh
php maintenance/run.php "$PWD/extensions/VectorSearch/maintenance/ReconcileIndex.php" --all --queue
```

Reconciliation enqueues missing and stale work, including work left behind by abandoned jobs. The job runner handles embedding, cleanup, and the queue's retry timing.

The extension also reconciles automatically. Edits to indexed pages and searches start a pass at most once every `$wgVectorSearchReconcileInterval` seconds (default 900). The pass runs as `vectorSearchReconcile` jobs in bounded batches, so the regular job runner recovers missed or abandoned index work without a separate schedule. Set the interval to `0` to disable it and rely on the maintenance command.

## Search

Open `Special:VectorSearch` for the wiki search form, or send the Action API request below.

Send a POST to `api.php` with `action=vectorsearch`, `query`, and `format=json`. Optional parameters are `namespace`, `limit` (1–50, default 10), and `mode` (`page` or `chunk`). Results contain the current page and revision IDs, the current revision's ISO 8601 `timestamp` in UTC, title, section, excerpt, and cosine distance. Lower distances indicate closer matches. Page mode returns the best visible chunk for each page. Results can be shorter than requested when candidate pages are stale or unreadable.

To search from a stored section instead of new text, set `explore=1` and give the section's `pageid`, `revid`, and `chunk` in place of `query`. Searches with `explore=1` return each result's `chunk` ordinal for this purpose. The response adds an `anchor` with the starting section and leaves its page out of the results. This makes no request to the embedding provider. A section from an outdated revision, or from a page the caller cannot read, returns the `vectorsearch-anchor` error.

The response also includes `indexLag.pending` and `indexLag.isLowerBound`. This is a wiki-wide aggregate across all configured namespaces, regardless of the request's namespace filter, and contains no page details. It inspects up to 1,000 candidate pages in descending current revision order. When `isLowerBound` is true, additional pages may be pending, even if the reported count is zero.

## Semantic map

`Special:VectorSearch/Map` draws every current indexed page the viewer can read as a dot, placed near the pages whose content it most resembles. Select a page to highlight its nearest pages, search to see where the results fall, or select a category in the legend. The page picker lets you select any mapped page by title using the keyboard. Dot area grows with the number of pages that count a page among their five closest, so the pages a topic gathers around stand out. Line width grows with similarity. Once wiki links load, solid lines join pages that link to each other and dashed lines join similar pages that do not; the side panel says the same for each nearest page. Each page uses its first configured category, or its most common category if none are configured for that page. Categories take the next of five colours, then the next of four shapes, then a hollow fill once the solid markers run out, which identifies forty categories. The five colours are validated to stay distinguishable for common colour-vision deficiencies in light and dark themes; categories beyond forty share a neutral grey. List categories in `$wgVectorSearchMapCategories` to give them markers first and keep those markers stable as page counts change. Each search result on `Special:VectorSearch` links to the map, starting from that result's section.

On wikis with Semantic MediaWiki, selecting a page also lists its typed relations in both directions, for example the pages it reviews and the pages that review it, grouped by property. Related pages on the map are highlighted and joined to the selected page by dotted lines; related pages that are not indexed are listed with a link. The relations come from Semantic MediaWiki's `smwbrowse` API when the page is selected, so they are always current and need no extra storage.

The **3D** button lays the map out in three dimensions; `?view=3d` opens it that way. Drag to turn the map, shift-drag to move it, and scroll to zoom. The map turns once on its own when it opens, so the depth shows, then stops so labels can return; it does not turn when the browser asks for reduced motion. It turns around the selected pages, or the whole map when nothing is selected, and farther pages fade. In three dimensions the layout has more room to keep linked pages together, but a single still view is no clearer than the flat map, so turn it to read it.

The map works like this. A page's vector is the normalized mean of its chunk embeddings. Each page is joined to its five most similar pages. The layout starts from the first two principal components of the page vectors (three in 3D), which keep the global arrangement, then runs a fixed force simulation along those links in the browser. The same pages always give the same map. Highlights use the true cosine distances, not closeness on screen, because any layout distorts distance.

The map reads `action=vectorsearchmap` (GET, same rights and rate limit as search). It returns the pages, each with its namespace and DB key, with their starting position on the first three principal components (`x`, `y`, `z`) and their ten nearest pages: `neighbors` lists them as indexes into `pages`, nearest first, and `distances` gives their cosine distances in the same order. Nearest pages are exact: MariaDB compares every pair of page vectors. The principal axes come from at most 500 pages spread evenly through the wiki, and every page is projected onto them, so that step costs the same on any wiki.

The job queue builds the map of every indexed page and stores it in the main object stash. A viewer who can read every page on it gets the stored map without waiting. When the index has changed since the map was built, the viewer still gets the stored map and a `vectorSearchMapBuild` job is queued; one waiting job covers any number of changes. A new or edited page therefore appears once the job runner has run that job. On 10,000 synthetic pages, finding neighbours took 67 s and positions 3 s, and the stored map was served in about 0.3 s within PHP's default 128 MB. The browser lays out 10,000 pages in about 4 s in 2D and 10 s in 3D, using a Barnes–Hut approximation for the forces between distant pages.

Two kinds of map are built during the request, up to `$wgVectorSearchMapMaxPages` pages (default 500). The first is a wiki's first map, which is then stored; above the limit the first map is queued instead, the request returns `vectorsearch-map-building`, and the map page waits for it. The second is for a viewer who cannot read every indexed page: it is built from the pages they can read alone, so other pages cannot affect it, and it is cached by that exact set of pages and revisions. Above the limit those viewers get the `vectorsearch-map-size` error.

## Rights

The caller needs the wiki `read` and `vectorsearch` rights. The extension grants `vectorsearch` to sysops by default. A bot password needs the `vectorsearch` grant in addition to its account having the right. Use separate accounts and bot credentials when revision authorship and independent revocation matter. Configure a MediaWiki rate limit before granting it to other users, for example `$wgRateLimits['vectorsearch']['user'] = [ 30, 60 ];`. Queries are sent to the configured embedding provider. Disable debug SQL and HTTP request logging when using private content.

On a public wiki, grant the right to anonymous visitors to open search and the map to everyone, and limit them per IP and per subnet:

```php
$wgGroupPermissions['*']['vectorsearch'] = true;
$wgRateLimits['vectorsearch']['ip'] = [ 30, 60 ];
$wgRateLimits['vectorsearch']['subnet'] = [ 120, 60 ];
```

Every search, map and related-section result is checked against the caller's current `read` permission for that page, so namespaces closed with Lockdown or similar extensions stay hidden from visitors who cannot read them. Asking for the neighbours of a page the caller cannot read fails the same way as asking for a missing page. The `indexLag` count covers all configured namespaces and reveals no titles. Index only namespaces whose source may be sent to the embedding provider; a page's own read rights are not checked before its source is embedded.

See [testing](tests/README.md) for local checks, the MediaWiki/MariaDB integration suite, and the disposable storage spike.

### Searching schema definitions

Sites using SemanticSchemas can include `NS_CATEGORY` in `$wgVectorSearchNamespaces` and enable structured values. Category descriptions, declared property names and parent category links then share a searchable passage. A definition with no instances or recognition examples is eligible. Submit a page-mode vector search with `namespace=14` to search categories alone. Edits enter the normal indexing queue.

After upgrading to 0.6.0 with structured values enabled, run `ReconcileIndex.php --all --queue` and drain the job queue to rebuild the structured index.
