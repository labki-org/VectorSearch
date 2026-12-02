# MariaDB vector feasibility spike

Run `bash spike/run.sh` from the repository with Docker Compose. The script uses stock MediaWiki 1.46.2 and MariaDB 11.8.10 pinned by image digest. It creates an isolated Compose project with no published ports, a database with a 768 MiB container memory limit, and synthetic data. It deletes its temporary containers and volumes on exit. The fixture credentials have meaning only on the disposable network.

The test installs MediaWiki with a nonempty table prefix. It registers an updater-only extension, inserts four known vectors, and checks round trips, cosine distances, and ranking within a namespace through MediaWiki's database layer. It reruns the updater after seeding and checks that the data survives. It prints the optimizer's selected keys for three query forms. Finally it restores a logical dump of the vector table into the same disposable database and repeats the checks. This does not test a full wiki backup or production data.

## First lab run

On Linux ARM64 under local Docker, MediaWiki 1.46.2 with PHP 8.3.37 and MariaDB 11.8.10 passed both sets of checks. The unfiltered index-eligible query used `cosine_index`. Suppressing that index produced a table scan, and the selective namespace fixture used `by_namespace`. The first run used a three-row fixture. The current four-row test adds a second result in the filtered namespace. The VPS PHP version is 8.3.36, and the Labki image has its own dependency stack.

Keep exact search as the initial target. Compare exact and ANN at 1k, 10k, and 50k chunks before enabling ANN, including selective filters, memory use, and new commits in concurrent sessions. [MariaDB issue on selective filters](https://jira.mariadb.org/browse/MDEV-42358) · [MariaDB issue on ANN visibility](https://jira.mariadb.org/browse/MDEV-41321)
