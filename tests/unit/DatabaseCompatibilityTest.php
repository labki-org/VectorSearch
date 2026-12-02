<?php

use MediaWiki\Extension\VectorSearch\DatabaseCompatibility;

require_once __DIR__ . '/../../includes/DatabaseCompatibility.php';

$cases = [
	[ 'mysql', '11.8.10-MariaDB-ubu2404', true ],
	[ 'mysql', '5.5.5-11.8.10-MariaDB', true ],
	[ 'mysql', '12.3.4-MariaDB', true ],
	[ 'mysql', '11.8.9-MariaDB', false ],
	[ 'mysql', '10.11.20-MariaDB', false ],
	[ 'mysql', '8.4.7-MySQL', false ],
	[ 'mysql', '11.8.10-other', false ],
	[ 'mysql', '', false ],
	[ 'sqlite', '11.8.10-MariaDB', false ],
];

foreach ( $cases as [ $driver, $version, $expected ] ) {
	if ( DatabaseCompatibility::supports( $driver, $version ) !== $expected ) {
		fwrite( STDERR, "Unexpected compatibility for $driver $version\n" );
		exit( 1 );
	}
}
echo "Database compatibility checks passed.\n";
