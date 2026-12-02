# VectorSearch for MediaWiki

VectorSearch is a standalone extension that stores embeddings in MediaWiki's MariaDB database. The current development version provides the schema; indexing and search interfaces are under development.

## Development installation

Use MediaWiki 1.46 and MariaDB 11.8.10 or later. Place this repository in the wiki's `extensions/VectorSearch` directory. Add this to `LocalSettings.php`:

```php
wfLoadExtension( 'VectorSearch' );
$wgVectorSearchEnabled = true;
```

Run `php maintenance/run.php update` to create the extension tables. Loading the extension alone leaves storage disabled by default. Turning off `$wgVectorSearchEnabled` skips the extension schema hook and preserves its tables.

See [testing](tests/README.md) for local checks, the MediaWiki/MariaDB integration suite, and the disposable storage spike.
