# Testing VectorSearch

Run `bash tests/fast.sh` with Bash and PHP to check the spike source and manifest locally. Run [the storage spike](../spike/README.md) with Docker Compose to verify behavior against stock MediaWiki and MariaDB. CI runs both jobs on every pull request.

Add a regression test with each behavior change, using the smallest layer that observes the contract.

| Layer | Coverage as the implementation grows |
| --- | --- |
| Unit | Test extraction, chunking, hashes, provider-response validation, retry decisions, and result grouping with pure PHP, fixtures, and fakes. Keep these tests runnable without MediaWiki, a database, Docker, or a network connection. |
| Integration | Exercise real migrations and SQL, current-revision checks, hooks, queued jobs, and committed index updates against MediaWiki and MariaDB. Stub the embedding provider and use synthetic data. |
| End to end | Exercise a small set of authenticated Action API flows through an installed wiki. Cover permission and revision-visibility boundaries, stale results after changes, and recovery from a provider outage. |
| Benchmarks | Measure exact and approximate recall, latency, filtered queries, and resource use with a documented dataset. Keep timing thresholds outside the correctness suite. |

Syntax checks and the database spike are the current coverage. Add unit and API tests alongside the extension components they exercise. A Labki pilot should also smoke-test both existing-site configurations and the new private instance before a release is promoted.
