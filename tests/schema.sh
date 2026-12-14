#!/usr/bin/env bash
set -euo pipefail

case "${1:-}" in
    supported)
        export VECTORSEARCH_TEST_DATABASE_IMAGE=mariadb:11.8.10@sha256:73c35e8483b56390cc98f8d6d9840244bd03c929aea7109490641b9389a18088
        ;;
    legacy)
        export VECTORSEARCH_TEST_DATABASE_IMAGE=mariadb:10.11.20@sha256:aed943ea1f5904cc600bc1459fb25fe09b1a4cf76b6c1ef9a65af57a8b9f1738
        ;;
    *)
        echo "Usage: bash tests/schema.sh supported|legacy" >&2
        exit 2
        ;;
esac

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
project="vectorsearch-schema-$(date +%s)-$$"
compose=(docker compose -p "$project" -f "$root/spike/compose.yaml" -f "$root/tests/compose.schema.yaml")
cleanup() {
    local status=$?
    if ((status != 0)); then
        "${compose[@]}" logs --no-color --tail 50 || true
    fi
    "${compose[@]}" down --volumes
    return "$status"
}
trap cleanup EXIT

"${compose[@]}" up --detach --wait --wait-timeout 120
wiki() {
    "${compose[@]}" exec -T wiki "$@"
}
maintenance() {
    wiki php maintenance/run.php "$@"
}
probe() {
    maintenance /vectorsearch/tests/SchemaProbe.php "$@"
}

maintenance install --dbserver=db --dbtype=mysql \
    --dbname=vectorsearch_spike --dbuser=spike --dbpass=disposable-spike \
    --dbprefix=schema_ --server=http://wiki --scriptpath='' \
    --pass=disposable-admin 'VectorSearch Schema Tests' Admin
wiki sh -c 'cat >> LocalSettings.php' <<'PHP'
wfLoadExtension( 'VectorSearch', '/vectorsearch/extension.json' );
PHP
maintenance update --quick
probe --absent
wiki sh -c 'cat >> LocalSettings.php' <<'PHP'
$wgVectorSearchEnabled = true;
$wgVectorSearchEmbeddingEndpoint = 'https://fixture.invalid/v1/embeddings';
$wgVectorSearchEmbeddingApiKey = 'fixture-only';
PHP

if [[ "$1" == supported ]]; then
    maintenance update --quick
    probe --seed
    maintenance update --quick
    probe
    maintenance /vectorsearch/tests/PageSourceProbe.php
    maintenance /vectorsearch/tests/StoreProbe.php
    wiki sh -c 'cat >> LocalSettings.php' <<'PHP'
$wgVectorSearchNamespaces = getenv( 'VECTORSEARCH_SKIP_FIXTURE_QUEUE' ) ? [] : [ NS_MAIN ];
$wgVectorSearchIndexStructuredValues = file_exists( '/tmp/vectorsearch-structured-policy' );
$wgVectorSearchMapMaxPages = file_exists( '/tmp/vectorsearch-map-limit' ) ? 1 : 500;
$wgJobRunRate = 0;
$wgHooks['MediaWikiServices'][] = static function ( \MediaWiki\MediaWikiServices $services ): void {
    $services->redefineService( 'VectorSearch.EmbeddingProvider', static function () {
        require_once '/vectorsearch/tests/FixtureEmbeddingProvider.php';
        return new VectorSearchFixtureEmbeddingProvider();
    } );
};
PHP
    maintenance /vectorsearch/tests/IndexJobProbe.php create
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 10
    maintenance /vectorsearch/tests/IndexJobProbe.php initial
    maintenance /vectorsearch/tests/IndexJobProbe.php edit
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 10
    maintenance /vectorsearch/tests/IndexJobProbe.php updated
    maintenance createAndPromote Reader disposable-reader
    wiki sh -c 'cat >> LocalSettings.php' <<'PHP'
$wgGroupPermissions['*']['read'] = false;
$wgGroupPermissions['vectorsearchtest']['vectorsearch'] = true;
$wgHooks['userCan'][] = static function ( $title, $user, $action, &$result ) {
    if ( $action === 'read' && $title->getDBkey() === 'VectorSearch_queue_fixture' &&
        ( $user->getName() === 'ScopedReader' || !$user->isRegistered() )
    ) {
        $result = false;
        return false;
    }
    return true;
};
// A public wiki: anonymous readers may search and see the map, with a per-IP rate limit.
if ( file_exists( '/tmp/vectorsearch-public' ) ) {
    $wgGroupPermissions['*']['read'] = true;
    $wgGroupPermissions['*']['vectorsearch'] = true;
    $wgRateLimits['vectorsearch']['ip'] = [ 4, 600 ];
}
PHP
    maintenance createAndPromote --custom-groups=vectorsearchtest ScopedReader disposable-scoped
    wiki sh -c 'apache2-foreground >/tmp/vectorsearch-http-server 2>&1 &'
    wiki sh -c 'for attempt in $(seq 1 15); do
        if curl --silent --fail http://127.0.0.1/api.php >/dev/null; then
            exit 0
        fi
        sleep 1
    done
    cat /tmp/vectorsearch-http-server
    exit 1'
    wiki php /vectorsearch/tests/http-search.php
    maintenance createBotPassword --appid BasicFixture --grants basic Admin bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb >/dev/null
    maintenance createBotPassword --appid VectorSearchFixture --grants basic,vectorsearch Admin eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee >/dev/null
    wiki php /vectorsearch/tests/http-search.php bot-grants
    maintenance invalidateBotPasswords --user Admin
    wiki php /vectorsearch/tests/http-search.php bot-revoked
    wiki env VECTORSEARCH_SKIP_FIXTURE_QUEUE=1 php maintenance/run.php /vectorsearch/tests/IndexJobProbe.php stale
    wiki php /vectorsearch/tests/http-search.php stale
    dry_run="$(maintenance /vectorsearch/maintenance/ReconcileIndex.php --limit=1)"
    printf '%s\n' "$dry_run" | grep -F '"scanned":1,"pending":1,"queued":0,"nextAfter":1'
    # One queued job per batch at most, so two jobs require following the cursor.
    backfill="$(maintenance /vectorsearch/maintenance/ReconcileIndex.php --all --queue --limit=1)"
    printf '%s\n' "$backfill" | grep -E '"queued":([2-9]|[1-9][0-9]+),"nextAfter":null'
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 30
    recovered="$(maintenance /vectorsearch/maintenance/ReconcileIndex.php)"
    printf '%s\n' "$recovered" | grep -F '"pending":0,"queued":0,"nextAfter":null'
    wiki php /vectorsearch/tests/http-search.php lag-current
    wiki touch /tmp/vectorsearch-structured-policy
    wiki php /vectorsearch/tests/http-search.php policy-change
    policy_reconcile="$(maintenance /vectorsearch/maintenance/ReconcileIndex.php --all --queue)"
    printf '%s\n' "$policy_reconcile" | grep -E '"pending":[1-9][0-9]*,"queued":[1-9][0-9]*,"nextAfter":null'
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 30
    policy_recovered="$(maintenance /vectorsearch/maintenance/ReconcileIndex.php --all)"
    printf '%s\n' "$policy_recovered" | grep -F '"pending":0,"queued":0,"nextAfter":null'
    wiki env VECTORSEARCH_SKIP_FIXTURE_QUEUE=1 php maintenance/run.php /vectorsearch/tests/IndexJobProbe.php edit
    wiki env VECTORSEARCH_SKIP_FIXTURE_QUEUE=1 php maintenance/run.php /vectorsearch/tests/IndexJobProbe.php untracked
    wiki php /vectorsearch/tests/http-search.php lag-pending
    maintenance /vectorsearch/maintenance/ReconcileIndex.php --all --queue
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 30
    wiki php /vectorsearch/tests/http-search.php lag-current
    wiki php /vectorsearch/tests/http-search.php explore-neighbors
    # Within the page limit, the first map is built in the request and stored.
    wiki php /vectorsearch/tests/http-search.php map
    maintenance showJobs --type vectorSearchMapBuild | grep -Fx 0
    wiki touch /tmp/vectorsearch-map-limit
    wiki php /vectorsearch/tests/http-search.php map-size
    # Above it, the first map is left to the job queue.
    maintenance sql --query "DELETE FROM schema_objectcache WHERE keyname LIKE '%vectorsearch-map%'"
    wiki php /vectorsearch/tests/http-search.php map-building
    maintenance runJobs --type vectorSearchMapBuild --maxjobs 1
    wiki php /vectorsearch/tests/http-search.php map-size
    wiki rm -f /tmp/vectorsearch-map-limit
    # Automatic reconciliation recovers a change whose index job was never queued.
    wiki env VECTORSEARCH_SKIP_FIXTURE_QUEUE=1 php maintenance/run.php /vectorsearch/tests/IndexJobProbe.php stale
    unqueued="$(maintenance /vectorsearch/maintenance/ReconcileIndex.php --all)"
    printf '%s\n' "$unqueued" | grep -E '"pending":[1-9][0-9]*,"queued":0,'
    maintenance /vectorsearch/tests/ReconcileJobProbe.php throttle
    maintenance runJobs --type vectorSearchReconcile --maxjobs 10
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 30
    automatic="$(maintenance /vectorsearch/maintenance/ReconcileIndex.php --all)"
    printf '%s\n' "$automatic" | grep -F '"pending":0,"queued":0,"nextAfter":null'
    maintenance /vectorsearch/tests/ReconcileJobProbe.php edit-trigger
    maintenance runJobs --type vectorSearchReconcile --maxjobs 10
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 30
    wiki php /vectorsearch/tests/http-search.php lag-current
    maintenance /vectorsearch/tests/ResourceModuleProbe.php
    maintenance /vectorsearch/tests/IndexJobProbe.php lag-cap
    wiki php /vectorsearch/tests/http-search.php lag-cap
    # A stored map is served while the index is ahead of it, and one rebuild is queued.
    maintenance runJobs --type vectorSearchMapBuild --maxjobs 5
    maintenance /vectorsearch/tests/IndexJobProbe.php edit
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 10
    # An index job just after a build queues no rebuild, so a bulk reindex does not
    # rebuild after every page. A view of the map that is behind queues one; more add none.
    maintenance showJobs --type vectorSearchMapBuild | grep -Fx 0
    wiki php /vectorsearch/tests/http-search.php map-stale
    wiki php /vectorsearch/tests/http-search.php map-stale
    maintenance showJobs --type vectorSearchMapBuild | grep -Fx 1
    maintenance runJobs --type vectorSearchMapBuild --maxjobs 1
    maintenance showJobs --type vectorSearchMapBuild | grep -Fx 0
    # A page deleted after the build leaves the stored map at once.
    wiki sh -c 'printf "%s\n" "Single fixture page" | php maintenance/run.php edit --summary fixture "VectorSearch doomed fixture"'
    maintenance runJobs --type vectorSearchIndexPage --maxjobs 10
    wiki php /vectorsearch/tests/http-search.php map-stale
    maintenance runJobs --type vectorSearchMapBuild --maxjobs 1
    wiki php /vectorsearch/tests/http-search.php map-doomed
    wiki sh -c 'printf "%s\n" "VectorSearch doomed fixture" | php maintenance/run.php deleteBatch'
    wiki php /vectorsearch/tests/http-search.php map-deleted
    wiki touch /tmp/vectorsearch-public
    wiki php /vectorsearch/tests/http-search.php public
else
    if result="$(maintenance update --quick 2>&1)"; then
        echo "The updater unexpectedly enabled VectorSearch on MariaDB 10.11." >&2
        exit 1
    fi
    printf '%s\n' "$result" | grep -F 'VectorSearch requires MariaDB 11.8.10 or later.'
    probe --absent
    wiki sh -c 'cat >> LocalSettings.php' <<'PHP'
$wgVectorSearchEnabled = false;
PHP
    maintenance update --quick
    probe --absent
fi
