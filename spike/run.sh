#!/usr/bin/env bash
set -euo pipefail

if (($# > 1)) || [[ ${1:-} != "" && $1 != "--benchmark" ]]; then
    echo "Usage: bash spike/run.sh [--benchmark]" >&2
    exit 2
fi

spike_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
project="vectorsearch-spike-$(date +%s)-$$"
compose=(docker compose -p "$project" -f "$spike_dir/compose.yaml")
cleanup() {
    local status=$?
    if ((status != 0)); then
        "${compose[@]}" logs --no-color --tail 50 || true
    fi
    "${compose[@]}" down --volumes
    return "$status"
}
trap cleanup EXIT

"${compose[@]}" up --detach --wait
wiki() {
    "${compose[@]}" exec -T wiki "$@"
}
db() {
    "${compose[@]}" exec -T db env MYSQL_PWD=disposable-spike "$@"
}

wiki php maintenance/run.php install --dbserver=db --dbtype=mysql \
    --dbname=vectorsearch_spike --dbuser=spike --dbpass=disposable-spike \
    --dbprefix=wvs_ --server=http://wiki --scriptpath='' \
    --pass=disposable-admin 'VectorSearch Spike' Admin
wiki sh -c 'printf "\nwfLoadExtension( '\''VectorSearchSpike'\'', '\''/spike/extension.json'\'' );\n" >> LocalSettings.php'
wiki php maintenance/run.php update --quick
if [[ ${1:-} == "--benchmark" ]]; then
    wiki php maintenance/run.php /spike/Benchmark.php
    "${compose[@]}" exec -T db sh -c '
        if [ -r /sys/fs/cgroup/memory.peak ]; then
            printf "Database container memory peak (bytes): "
            cat /sys/fs/cgroup/memory.peak
        else
            echo "Database container memory peak unavailable"
        fi
    '
    exit 0
fi

wiki php maintenance/run.php /spike/Probe.php --seed
wiki php maintenance/run.php update --quick
wiki php maintenance/run.php /spike/Probe.php

# Preserve the original until the restored copy passes all checks.
db mariadb-dump -uspike vectorsearch_spike wvs_vectorsearch_spike |
    "${compose[@]}" exec -T wiki sh -c 'cat > /tmp/vectorsearch-spike.sql'
db mariadb -uspike vectorsearch_spike -e \
    'RENAME TABLE wvs_vectorsearch_spike TO wvs_vectorsearch_spike_before_restore'
wiki cat /tmp/vectorsearch-spike.sql | db mariadb -uspike vectorsearch_spike
wiki php maintenance/run.php /spike/Probe.php
