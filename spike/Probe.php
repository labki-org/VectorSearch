<?php

use MediaWiki\Maintenance\Maintenance;
use Wikimedia\Rdbms\IDatabase;

require_once '/var/www/html/maintenance/Maintenance.php';

final class VectorSearchSpikeProbe extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Check MariaDB VECTOR via MediaWiki and report query plans.' );
		$this->addOption( 'seed', 'Insert deterministic synthetic vectors' );
	}

	public function execute(): void {
		$db = $this->getPrimaryDB();
		$version = $db->query( 'SELECT VERSION() AS version', __METHOD__ )->fetchObject()->version;
		$this->output( "MariaDB $version; PHP " . PHP_VERSION . "\n" );
		$table = $db->tableName( 'vectorsearch_spike' );
		$reference = array_fill( 0, 768, 0.0 );
		$reference[0] = 1.0;
		$close = $reference;
		$close[1] = 0.5;
		$far = $reference;
		$far[0] = -1.0;
		$closer = $reference;
		$closer[1] = 0.25;
		$inputs = [ 1 => $reference, 2 => $close, 3 => $far, 4 => $closer ];
		$expected = [ 1 => 0.0, 2 => 1 - 1 / sqrt( 1.25 ), 3 => 2.0, 4 => 1 - 1 / sqrt( 1.0625 ) ];

		if ( $this->hasOption( 'seed' ) ) {
			foreach ( $inputs as $id => $input ) {
				$vector = $this->vectorLiteral( $db, $input );
				$namespace = $id % 2 === 0 ? 100 : 0;
				$db->query(
					"INSERT INTO $table (id, namespace_id, embedding) VALUES ($id, $namespace, $vector)",
					__METHOD__
				);
			}
		}

		$queryVector = $this->vectorLiteral( $db, $reference );
		$distance = "VEC_DISTANCE_COSINE(embedding, $queryVector)";
		$select = "SELECT id, VEC_ToText(embedding) AS stored, $distance AS distance FROM $table";
		$exact = "$select IGNORE INDEX (cosine_index) ORDER BY $distance LIMIT 5";
		$rows = iterator_to_array( $db->query( $exact, __METHOD__ ), false );
		if ( array_map( static fn ( $row ) => (int)$row->id, $rows ) !== [ 1, 4, 2, 3 ] ) {
			$this->fatalError( 'Unexpected exact ranking or row count' );
		}
		foreach ( $rows as $row ) {
			$id = (int)$row->id;
			$stored = json_decode( $row->stored, true, 512, JSON_THROW_ON_ERROR );
			if ( array_map( 'floatval', $stored ) !== $inputs[$id] ||
				!is_numeric( $row->distance ) || !is_finite( (float)$row->distance ) ||
				abs( (float)$row->distance - $expected[$id] ) > 0.00001
			) {
				$this->fatalError( "Wrong vector or distance for row $id" );
			}
		}

		$ann = "$select ORDER BY $distance LIMIT 1";
		$filtered = "$select WHERE namespace_id = 100 ORDER BY $distance LIMIT 2";
		foreach ( [ 'ANN' => [ $ann, [ 1 ] ], 'filtered' => [ $filtered, [ 4, 2 ] ] ] as $name => [ $sql, $ids ] ) {
			$result = $db->query( $sql, __METHOD__ );
			$actual = array_map( static fn ( $row ) => (int)$row->id, iterator_to_array( $result, false ) );
			if ( $actual !== $ids ) {
				$this->fatalError( "Unexpected $name ranking" );
			}
		}
		foreach ( [ 'exact' => $exact, 'ANN candidate' => $ann, 'filtered' => $filtered ] as $name => $sql ) {
			$plan = $db->query( "EXPLAIN $sql", __METHOD__ )->fetchObject();
			$this->output( "$name: access=$plan->type; key=" . ( $plan->key ?? 'none' ) . "\n" );
		}
		$this->output( "PASS: prefixed table, VECTOR(768) round trip, and cosine ranking\n" );
	}

	private function vectorLiteral( IDatabase $db, array $components ): string {
		// The spike takes only its own fixed synthetic numeric arrays.
		return 'VEC_FromText(' . $db->addQuotes( json_encode( $components, JSON_THROW_ON_ERROR ) ) . ')';
	}
}

$maintClass = VectorSearchSpikeProbe::class;
require_once RUN_MAINTENANCE_IF_MAIN;
