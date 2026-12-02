<?php

use MediaWiki\Maintenance\Maintenance;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Wikimedia\Rdbms\IDatabase;

require_once '/var/www/html/maintenance/Maintenance.php';

final class VectorSearchSpikeBenchmark extends Maintenance {
	private const DIMENSIONS = 768;
	private const CLUSTERS = 64;
	private const NEIGHBORS = 10;
	private const QUERIES = 30;
	private const BATCH_SIZE = 200;

	public function execute(): void {
		$db = $this->getPrimaryDB();
		$db->query( 'SET SESSION max_statement_time = 15', __METHOD__ );
		$server = $db->query( 'SELECT VERSION() AS version, @@mhnsw_ef_search AS ef', __METHOD__ )->fetchObject();
		$this->output( "MariaDB $server->version; PHP " . PHP_VERSION . "; ef_search=$server->ef\n" );
		$table = $db->tableName( 'vectorsearch_spike' );
		$centers = [];
		for ( $cluster = 0; $cluster < self::CLUSTERS; $cluster++ ) {
			$centers[] = $this->vector( $cluster, array_fill( 0, self::DIMENSIONS, 0 ), 20 );
		}
		$queries = [];
		for ( $query = 0; $query <= self::QUERIES; $query++ ) {
			$queries[] = $this->vectorLiteral( $db, $this->vector( 60000 + $query, $centers[$query], 15 ) );
		}

		$previousSize = 0;
		foreach ( [ 1000, 10000, 50000 ] as $size ) {
			$start = hrtime( true );
			$this->seed( $db, $table, $previousSize + 1, $size, $centers );
			$this->output( sprintf( "\n%d rows, incremental insert %.2f s\n", $size, ( hrtime( true ) - $start ) / 1e9 ) );
			foreach ( [ 'all' => '', '19% namespace' => 'WHERE namespace_id = 1', '1% namespace' => 'WHERE namespace_id = 2' ] as $label => $filter ) {
				$this->measure( $db, $table, $queries, $label, $filter );
			}
			$previousSize = $size;
		}
	}

	private function seed( IDatabase $db, string $table, int $first, int $last, array $centers ): void {
		for ( $batch = $first; $batch <= $last; $batch += self::BATCH_SIZE ) {
			$rows = [];
			$end = min( $last, $batch + self::BATCH_SIZE - 1 );
			for ( $id = $batch; $id <= $end; $id++ ) {
				$vector = $this->vectorLiteral( $db, $this->vector( $id, $centers[$id % self::CLUSTERS], 15 ) );
				$namespace = match ( true ) {
					$id % 100 === 0 => 2,
					$id % 5 === 0 => 1,
					default => 0,
				};
				$rows[] = "($id, $namespace, $vector)";
			}
			$db->query( "INSERT INTO $table (id, namespace_id, embedding) VALUES " . implode( ', ', $rows ), __METHOD__ );
		}
	}

	private function measure( IDatabase $db, string $table, array $queries, string $label, string $filter ): void {
		$exactTimes = $candidateTimes = [];
		$recall = 0;
		foreach ( $queries as $index => $query ) {
			$order = "$filter ORDER BY VEC_DISTANCE_COSINE(embedding, $query) LIMIT " . self::NEIGHBORS;
			$exact = "SELECT id FROM $table IGNORE INDEX (cosine_index) $order";
			$candidate = "SELECT id FROM $table $order";
			[ $exactIds, $exactMs ] = $this->runQuery( $db, $exact );
			[ $candidateIds, $candidateMs ] = $this->runQuery( $db, $candidate );
			if ( count( $exactIds ) !== self::NEIGHBORS ) {
				$this->fatalError( "Expected ten exact results for $label" );
			}
			if ( $index === 0 ) {
				$exactPlan = $db->query( "EXPLAIN $exact", __METHOD__ )->fetchObject();
				$candidatePlan = $db->query( "EXPLAIN $candidate", __METHOD__ )->fetchObject();
				$this->output( sprintf(
					"  %s query plan: exact=%s/%s, index eligible=%s/%s\n",
					$label, $exactPlan->type, $exactPlan->key ?? 'none',
					$candidatePlan->type, $candidatePlan->key ?? 'none'
				) );
				continue;
			}
			$exactTimes[] = $exactMs;
			$candidateTimes[] = $candidateMs;
			$recall += count( array_intersect( $exactIds, $candidateIds ) ) / self::NEIGHBORS;
		}
		$this->output( sprintf(
			"    p95 exact %.2f ms, index eligible %.2f ms, recall@10 %.1f%%\n",
			$this->p95( $exactTimes ), $this->p95( $candidateTimes ), 100 * $recall / self::QUERIES
		) );
	}

	private function runQuery( IDatabase $db, string $sql ): array {
		$start = hrtime( true );
		$ids = [];
		foreach ( $db->query( $sql, __METHOD__ ) as $row ) {
			$ids[] = (int)$row->id;
		}
		return [ $ids, ( hrtime( true ) - $start ) / 1e6 ];
	}

	private function p95( array $samples ): float {
		sort( $samples, SORT_NUMERIC );
		return $samples[(int)ceil( count( $samples ) * 0.95 ) - 1];
	}

	private function vector( int $seed, array $center, int $spread ): array {
		$random = new Randomizer( new Mt19937( $seed ) );
		foreach ( $center as &$value ) {
			$value += $random->getInt( -$spread, $spread );
		}
		return $center;
	}

	private function vectorLiteral( IDatabase $db, array $components ): string {
		return 'VEC_FromText(' . $db->addQuotes( json_encode( $components, JSON_THROW_ON_ERROR ) ) . ')';
	}
}

$maintClass = VectorSearchSpikeBenchmark::class;
require_once RUN_MAINTENANCE_IF_MAIN;
