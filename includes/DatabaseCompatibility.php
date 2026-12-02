<?php

namespace MediaWiki\Extension\VectorSearch;

final class DatabaseCompatibility {
	public const MINIMUM_MARIADB_VERSION = '11.8.10';

	public static function supports( string $driver, string $serverVersion ): bool {
		if ( $driver !== 'mysql' ) {
			return false;
		}
		if ( !preg_match( '/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)-MariaDB\b/i', $serverVersion, $matches ) ) {
			return false;
		}
		return version_compare( $matches[1], self::MINIMUM_MARIADB_VERSION, '>=' );
	}
}
