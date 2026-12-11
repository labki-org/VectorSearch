<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch;

use InvalidArgumentException;

/**
 * Groups extracted prose by heading and splits each section into bounded chunks.
 */
final class WikitextChunker {
	public const DEFAULT_CHUNK_BYTES = 2048;
	public const DEFAULT_MAX_CHUNKS = 128;
	private const MAX_HEADING_BYTES = 128;

	public function __construct( private readonly WikitextExtractor $extractor = new WikitextExtractor() ) {
	}

	/**
	 * @return list<array{section: list<string>, text: string}>
	 */
	public function chunk(
		string $source,
		int $maxChunkBytes = self::DEFAULT_CHUNK_BYTES,
		int $maxChunks = self::DEFAULT_MAX_CHUNKS,
		bool $category = false
	): array {
		if ( $maxChunkBytes < 4 || $maxChunks < 1 ) {
			throw new InvalidArgumentException( 'Chunk limits must allow at least one UTF-8 code point and one chunk.' );
		}

		$prose = $this->extractor->extract( $source, $category );
		$markRecords = $this->extractor->marksRecords();
		$chunks = [];
		$headings = [];
		$lines = [];
		// Subobject entries, each with its section path, chunked after all prose so a page
		// with many entries cannot use up the chunk limit before its prose.
		$records = [];
		$record = null;

		foreach ( preg_split( '/\R/u', $prose ) as $line ) {
			if ( $markRecords && str_starts_with( $line, WikitextExtractor::RECORD_OPEN ) ) {
				$label = trim( substr( $line, strlen( WikitextExtractor::RECORD_OPEN ) ) );
				$record = [ 'section' => array_merge( array_values( $headings ), [ $label ] ), 'lines' => [] ];
				continue;
			}
			if ( $markRecords && $record !== null && str_starts_with( $line, WikitextExtractor::RECORD_CLOSE ) ) {
				$records[] = $record;
				$record = null;
				continue;
			}
			$line = trim( preg_replace( '/[\p{Z}\t]+/u', ' ', $line ) );
			if ( $record !== null ) {
				$record['lines'][] = $line;
				continue;
			}
			if ( !preg_match( '/^(={1,6})(?!=)\s*(.+?)\s*\1$/u', $line, $heading ) ) {
				// Records leave empty lines behind; keep one so paragraphs stay apart.
				if ( !( $markRecords && $line === '' && $lines !== [] && end( $lines ) === '' ) ) {
					$lines[] = preg_replace( '/^[*#:;]+\s*/u', '', $line );
				}
				continue;
			}

			$this->appendSection( $chunks, $headings, $lines, $maxChunkBytes, $maxChunks );
			if ( count( $chunks ) === $maxChunks ) {
				return $chunks;
			}
			$lines = [];

			$level = strlen( $heading[1] );
			$headings = array_filter(
				$headings,
				static fn ( int $parentLevel ): bool => $parentLevel < $level,
				ARRAY_FILTER_USE_KEY
			);
			$headingText = trim( $heading[2] );
			if ( $headingText !== '' ) {
				$end = $this->prefixLength( $headingText, self::MAX_HEADING_BYTES );
				$headings[$level] = substr( $headingText, 0, $end );
			}
		}

		$this->appendSection( $chunks, $headings, $lines, $maxChunkBytes, $maxChunks );
		foreach ( $records as $entry ) {
			$this->appendSection( $chunks, $entry['section'], $entry['lines'], $maxChunkBytes, $maxChunks );
		}
		return $chunks;
	}

	/**
	 * @param list<array{section: list<string>, text: string}> &$chunks
	 * @param array<int, string> $headings
	 * @param list<string> $lines
	 */
	private function appendSection(
		array &$chunks,
		array $headings,
		array $lines,
		int $maxChunkBytes,
		int $maxChunks
	): void {
		$text = trim( implode( "\n", $lines ) );
		while ( $text !== '' && count( $chunks ) < $maxChunks ) {
			$end = $this->prefixLength( $text, $maxChunkBytes );
			if ( $end < strlen( $text ) ) {
				$prefix = substr( $text, 0, $end );
				foreach ( [ "\n\n", "\n", ' ' ] as $break ) {
					$position = strrpos( $prefix, $break );
					if ( $position !== false && $position >= intdiv( $end, 2 ) ) {
						$end = $position;
						break;
					}
				}
			}
			$chunks[] = [
				'section' => array_values( $headings ),
				'text' => rtrim( substr( $text, 0, $end ) ),
			];
			$text = ltrim( substr( $text, $end ) );
		}
	}

	private function prefixLength( string $text, int $limit ): int {
		$length = strlen( $text );
		if ( $length <= $limit ) {
			return $length;
		}
		while ( ( ord( $text[$limit] ) & 0xC0 ) === 0x80 ) {
			$limit--;
		}
		return $limit;
	}
}
