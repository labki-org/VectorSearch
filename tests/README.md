# Testing VectorSearch

Run `bash tests/fast.sh` with Bash and PHP to run unit tests and validate the PHP, shell, and JSON source locally. Run [the storage spike](../spike/README.md) with Docker Compose to verify behavior against stock MediaWiki and MariaDB. CI runs both jobs on every pull request.

Add a regression test with each behavior change, using the smallest layer that observes the contract.

| Layer | Coverage as the implementation grows |
| --- | --- |
| Unit | Test extraction, chunking, hashes, provider-response validation, retry decisions, and result grouping with pure PHP, fixtures, and fakes. Keep these tests runnable without MediaWiki, a database, Docker, or a network connection. |
| Integration | Exercise real migrations and SQL, current-revision checks, hooks, queued jobs, and committed index updates against MediaWiki and MariaDB. Stub the embedding provider and use synthetic data. |
| End to end | Exercise a small set of authenticated Action API flows through an installed wiki. Cover permission and revision-visibility boundaries, stale results after changes, and recovery from a provider outage. |
| Benchmarks | Run the [synthetic retrieval benchmark](../spike/README.md#synthetic-retrieval-benchmark) to compare exact and approximate recall, latency, namespace filters, and database memory. Keep timing thresholds outside the correctness suite. |

Current coverage includes database compatibility unit tests, the storage spike, and the real extension schema, transaction rollback, current revision eligibility, queued indexing with a fake provider, and HTTP tests for authentication, the search right, namespace scope, grouping, provider failure, and stale excerpts. Run `bash tests/schema.sh supported` for activation and upgrade on MariaDB 11.8 and `bash tests/schema.sh legacy` for disabled and rejected activation on 10.11. Add unit and API tests alongside the extension components they exercise. A Labki pilot should also smoke-test both existing-site configurations and the new private instance before a release is promoted.

The structured extraction fixture is a synthetic decision created through a SemanticSchemas-generated Page Forms form and exported with the MediaWiki revision API. The form writes the named template arguments. Its free-text field contains the test property's inline Semantic MediaWiki annotation.
