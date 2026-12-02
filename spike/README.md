# MariaDB vector feasibility spike

Run `bash spike/run.sh` from the repository with Docker Compose. The script uses stock MediaWiki 1.46.2 and MariaDB 11.8.10 pinned by image digest. It creates an isolated Compose project with no published ports, a database with a 768 MiB container memory limit, and synthetic data. It deletes its temporary containers and volumes on exit. The fixture credentials have meaning only on the disposable network.

The test installs MediaWiki with a nonempty table prefix. It registers an updater-only extension, inserts four known vectors, and checks round trips, cosine distances, and ranking within a namespace through MediaWiki's database layer. It reruns the updater after seeding and checks that the data survives. It prints the optimizer's selected keys for three query forms. Finally it restores a logical dump of the vector table into the same disposable database and repeats the checks. This does not test a full wiki backup or production data.

## First lab run

On Linux ARM64 under local Docker, MediaWiki 1.46.2 with PHP 8.3.37 and MariaDB 11.8.10 passed both sets of checks. The unfiltered index-eligible query used `cosine_index`. Suppressing that index produced a table scan, and the selective namespace fixture used `by_namespace`. The first run used a three-row fixture. The current four-row test adds a second result in the filtered namespace. The VPS PHP version is 8.3.36, and the Labki image has its own dependency stack.

## Synthetic retrieval benchmark

Run `bash spike/run.sh --benchmark` separately from the correctness suite. The benchmark inserts a deterministic 768-dimensional corpus in 64 clusters, measures 30 synthetic queries (after one warm-up) at 1,000, 10,000, and 50,000 rows, and reports p95 and recall@10 against exact search. Each query is run without a namespace filter, with a 19% namespace filter, and with a 1% namespace filter. Query time includes the MediaWiki database call and reading the result IDs. It excludes embeddings, permissions, excerpt loading, and result rendering.

The exact query ignores the vector index. The index-eligible query allows the optimizer to choose between the vector index, the namespace index, and a scan. Use the printed `EXPLAIN` keys to identify which path was used. The database is limited to one CPU and 768 MiB with a 128 MiB InnoDB buffer pool. The benchmark caps each SQL statement at 15 seconds and reports the database container's cumulative memory peak when cgroup v2 exposes it.

One ARM64 Docker run used MariaDB 11.8.10 and its default `mhnsw_ef_search=20`. The database container peaked at 329 MiB including ingest and query execution.

| Rows | Namespace selectivity | Exact p95 | Index-eligible p95 | Index-eligible key | Recall@10 |
| ---: | --- | ---: | ---: | --- | ---: |
| 1,000 | All | 21.10 ms | 0.56 ms | `cosine_index` | 100.0% |
| 1,000 | 19% | 4.53 ms | 0.68 ms | `cosine_index` | 83.7% |
| 1,000 | 1% | 0.51 ms | 0.51 ms | `by_namespace` | 100.0% |
| 10,000 | All | 204.89 ms | 0.89 ms | `cosine_index` | 40.3% |
| 10,000 | 19% | 40.93 ms | 0.75 ms | `cosine_index` | 45.0% |
| 10,000 | 1% | 2.17 ms | 2.22 ms | `by_namespace` | 100.0% |
| 50,000 | All | 1,617.02 ms | 33.91 ms | `cosine_index` | 42.0% |
| 50,000 | 19% | 927.65 ms | 21.77 ms | `cosine_index` | 44.3% |
| 50,000 | 1% | 10.44 ms | 10.37 ms | `by_namespace` | 100.0% |

At 1% selectivity both query forms used the same namespace index. These measurements describe a synthetic, single-client workload and one index configuration.

Keep exact search as the initial target. Measure representative embeddings and visibility after new commits in concurrent sessions before enabling ANN. [MariaDB issue on selective filters](https://jira.mariadb.org/browse/MDEV-42358) · [MariaDB issue on ANN visibility](https://jira.mariadb.org/browse/MDEV-41321)
