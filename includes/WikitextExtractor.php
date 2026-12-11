<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\VectorSearch;

/**
 * Extracts a conservative subset of local wikitext without expanding it.
 */
final class WikitextExtractor {
	public const MAX_SOURCE_BYTES = 262144;

	private const TEXT_TAGS = [
		'b', 'big', 'blockquote', 'br', 'code', 'dd', 'del', 'div', 'dl', 'dt',
		'em', 'hr', 'i', 'ins', 'kbd', 'li', 'ol', 'p', 's', 'small', 'span',
		'strong', 'sub', 'sup', 'tt', 'u', 'ul',
	];
	private const BLOCK_TAGS = [ 'blockquote', 'br', 'div', 'hr', 'li', 'p' ];
	private const VOID_TAGS = [ 'br', 'hr', 'img', 'input', 'link', 'meta', 'wbr' ];

	/**
	 * Under the structured policy, each subobject entry and each wikitable row is emitted
	 * between a line holding RECORD_OPEN and its label and a line holding RECORD_CLOSE, so
	 * the chunker can give it a chunk of its own. Both characters are removed from the
	 * source first.
	 */
	public const RECORD_OPEN = "\u{1E}";
	public const RECORD_CLOSE = "\u{1F}";

	public function __construct( private readonly bool $indexStructuredValues = false ) {
	}

	public function marksRecords(): bool {
		return $this->indexStructuredValues;
	}

	public function extract( string $source, bool $category = false ): string {
		if ( strlen( $source ) > self::MAX_SOURCE_BYTES || preg_match( '//u', $source ) !== 1 ) {
			return '';
		}

		if ( $this->indexStructuredValues ) {
			$source = strtr( $source, [ self::RECORD_OPEN => '', self::RECORD_CLOSE => '' ] );
		}
		$source = $this->stripHtml( $source );
		$source = $this->stripContainers( $source, $category );

		if ( preg_match( '/^\s*#redirect\s*\[\[/i', $source ) ) {
			return '';
		}

		$source = $this->extractInternalLinks( $source, $category );
		$source = preg_replace_callback(
			'~\[(?:https?://|//)[^\s\]]+(?:[^\S\r\n]+([^\]\r\n]*))?\]|\[(?:https?://|//)[^\r\n]*~i',
			static fn ( array $match ): string => $match[1] ?? ' ',
			$source
		);
		$source = preg_replace( "/'{2,5}|__[A-Z][A-Z0-9_]*__/u", '', $source );
		return html_entity_decode( $source, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	private function stripHtml( string $source ): string {
		$result = '';
		$position = 0;
		$opaque = [];

		while ( preg_match( '~<!--|</?[A-Za-z][A-Za-z0-9:-]*(?=[\s/>]|$)~',
			$source, $match, PREG_OFFSET_CAPTURE, $position
		) ) {
			[ $marker, $offset ] = $match[0];
			if ( $opaque === [] ) {
				$result .= substr( $source, $position, $offset - $position );
			}

			if ( $marker === '<!--' ) {
				$end = strpos( $source, '-->', $offset + 4 );
				if ( $end === false ) {
					return $result;
				}
				$position = $end + 3;
				continue;
			}

			// Match an entire tag, including quoted attributes that contain '>'.
			if ( !preg_match( "~\G<(/?)([A-Za-z][A-Za-z0-9:-]*)((?:[^<>\"']|\"[^\"]*\"|'[^']*')*)>~",
				$source, $tag, 0, $offset
			) ) {
				return $result;
			}

			$position = $offset + strlen( $tag[0] );
			$name = strtolower( $tag[2] );
			$attributes = trim( $tag[3] );
			if ( $tag[1] === '/' ) {
				if ( end( $opaque ) === $name ) {
					array_pop( $opaque );
				} elseif ( $opaque === [] && in_array( $name, self::BLOCK_TAGS, true ) ) {
					$result .= "\n";
				}
				continue;
			}

			$isVoid = str_ends_with( $attributes, '/' ) || in_array( $name, self::VOID_TAGS, true );
			$isPlain = $attributes === '' && in_array( $name, self::TEXT_TAGS, true );
			if ( !$isVoid && ( $opaque !== [] || !$isPlain ) ) {
				if ( $opaque === [] ) {
					$result .= ' ';
				}
				$opaque[] = $name;
			} elseif ( $opaque === [] && in_array( $name, self::BLOCK_TAGS, true ) ) {
				$result .= "\n";
			}
		}

		if ( $opaque === [] ) {
			$result .= substr( $source, $position );
		}
		return $result;
	}

	private function stripContainers( string $source, bool $category ): string {
		$closers = [ '{{{' => '}}}', '{{' => '}}', '{|' => '|}' ];
		$expected = [];
		$position = 0;
		$result = '';
		$templateStart = null;
		$tableStart = null;

		while ( preg_match( '~\{\{\{|\{\{|\{\||\}\}\}?|\|\}~',
			$source, $match, PREG_OFFSET_CAPTURE, $position
		) ) {
			[ $token, $offset ] = $match[0];
			if ( isset( $closers[$token] ) ) {
				if ( $expected === [] ) {
					$result .= substr( $source, $position, $offset - $position ) . ' ';
				}
				$expected[] = $closers[$token];
				$position = $offset + strlen( $token );
				if ( count( $expected ) === 1 && $token === '{{' && $this->indexStructuredValues ) {
					$templateStart = $position;
				}
				if ( count( $expected ) === 1 && $token === '{|' && $this->indexStructuredValues ) {
					$tableStart = $position;
				}
				continue;
			}

			$closer = end( $expected );
			if ( $closer !== false && str_starts_with( $token, $closer ) ) {
				$position = $offset + strlen( $closer );
				array_pop( $expected );
				if ( $expected === [] && $tableStart !== null ) {
					// Each row is a record: one row answers a lookup better than a whole table does.
					foreach ( $this->tableRows( substr( $source, $tableStart, $offset - $tableStart ) ) as $row ) {
						$result .= "\n" . self::RECORD_OPEN . "Table row\n$row\n" . self::RECORD_CLOSE . "\n";
					}
					$tableStart = null;
				}
				if ( $expected === [] && $templateStart !== null ) {
					$body = substr( $source, $templateStart, $offset - $templateStart );
					$values = $this->extractTemplateValues( $body );
					$record = $this->recordLabel( $body );
					if ( $category && $record === 'Property field' ) {
						// Keep each declared field in the definition it describes.
						foreach ( $values as $value ) {
							if ( str_starts_with( $value, 'for property: ' ) ) {
								$result .= "\nField: " . substr( $value, 14 ) . "\n";
							}
						}
						$values = [];
					} elseif ( $category && strcasecmp( trim( explode( '|', $body, 2 )[0] ), 'Category' ) === 0 ) {
						$values = array_filter( $values, static fn ( string $v ): bool =>
							str_starts_with( $v, 'has description: ' ) || str_starts_with( $v, 'display label: ' )
						);
					}
					if ( $values !== [] && $record !== null ) {
						$result .= "\n" . self::RECORD_OPEN . $record . "\n" . implode( "\n", $values ) .
							"\n" . self::RECORD_CLOSE . "\n";
					} elseif ( $values !== [] ) {
						$result .= "\n" . implode( "\n", $values ) . "\n";
					}
					$templateStart = null;
				}
				continue;
			}
			if ( $expected === [] ) {
				$result .= substr( $source, $position, $offset + strlen( $token ) - $position );
			}
			$position = $offset + strlen( $token );
		}

		if ( $expected === [] ) {
			$result .= substr( $source, $position );
		}
		return $result;
	}

	/**
	 * A wikitable's rows as text. When the first row is all header cells, each later cell is
	 * labelled with its column ("Write it as: Decision"), and a caption leads every row, so
	 * each row reads on its own. Only literal cell text is kept: attributes, templates and
	 * nested tables are dropped, and so are rows and cells styled display:none.
	 *
	 * @return list<string>
	 */
	private function tableRows( string $body ): array {
		// Templates and parameters inside cells are never value-extracted; drop them whole.
		// One pass with a stack, so deep nesting stays linear; an unclosed {{ stays as text.
		$pieces = [];
		$opens = [];
		foreach ( preg_split( '~(\{\{|\}\})~', $body, -1, PREG_SPLIT_DELIM_CAPTURE ) as $piece ) {
			if ( $piece === '{{' ) {
				$opens[] = count( $pieces );
			} elseif ( $piece === '}}' && $opens !== [] ) {
				$start = array_pop( $opens );
				while ( count( $pieces ) > $start ) {
					array_pop( $pieces );
				}
				$pieces[] = ' ';
				continue;
			}
			$pieces[] = $piece;
		}
		$body = implode( '', $pieces );

		$rows = [];
		$row = [];
		$nested = 0;
		$hiddenRow = false;
		$caption = '';
		foreach ( array_slice( preg_split( '/\R/u', $body ), 1 ) as $raw ) {
			$line = trim( $raw );
			if ( str_starts_with( $line, '{|' ) ) {
				$nested++;
				continue;
			}
			if ( $nested > 0 ) {
				$nested -= str_starts_with( $line, '|}' ) ? 1 : 0;
				continue;
			}
			if ( str_starts_with( $line, '|-' ) ) {
				if ( $row !== [] && !$hiddenRow ) {
					$rows[] = $row;
				}
				$row = [];
				$hiddenRow = (bool)preg_match( '~display\s*:\s*none~i', $line );
			} elseif ( str_starts_with( $line, '|+' ) ) {
				$caption = $this->cellText( substr( $line, 2 ) ) ?? '';
			} elseif ( $line !== '' && ( $line[0] === '!' || $line[0] === '|' ) ) {
				$header = $line[0] === '!';
				foreach ( preg_split( $header ? '~!!|\|\|~' : '~\|\|~', substr( $line, 1 ) ) as $cell ) {
					$row[] = [ $header, $this->cellText( $cell ) ];
				}
			} elseif ( $line !== '' && $row !== [] && $row[count( $row ) - 1][1] !== null ) {
				// A cell's text continues on the next line.
				$row[count( $row ) - 1][1] = trim( $row[count( $row ) - 1][1] . ' ' . $line );
			}
		}
		if ( $row !== [] && !$hiddenRow ) {
			$rows[] = $row;
		}

		$labels = [];
		if ( $rows !== [] && array_filter( $rows[0], static fn ( array $cell ): bool => !$cell[0] ) === [] ) {
			$labels = array_map( static fn ( array $cell ): string => $cell[1] ?? '', array_shift( $rows ) );
		}
		$lines = [];
		foreach ( $rows as $cells ) {
			$parts = $caption !== '' ? [ $caption ] : [];
			foreach ( $cells as $i => [ , $text ] ) {
				if ( $text === null || $text === '' ) {
					continue;
				}
				$label = $labels[$i] ?? '';
				$parts[] = $label !== '' ? "$label: $text" : $text;
			}
			if ( count( $parts ) > ( $caption !== '' ? 1 : 0 ) ) {
				$lines[] = implode( '; ', $parts );
			}
		}
		return $lines;
	}

	/**
	 * A cell's literal text without its attributes, or null for a cell styled display:none.
	 * The first "|" outside a link separates attributes from content.
	 */
	private function cellText( string $cell ): ?string {
		$depth = 0;
		$length = strlen( $cell );
		for ( $i = 0; $i < $length; $i++ ) {
			if ( substr( $cell, $i, 2 ) === '[[' ) {
				$depth++;
				$i++;
			} elseif ( substr( $cell, $i, 2 ) === ']]' ) {
				$depth = max( 0, $depth - 1 );
				$i++;
			} elseif ( $cell[$i] === '|' && $depth === 0 ) {
				if ( preg_match( '~display\s*:\s*none~i', substr( $cell, 0, $i ) ) ) {
					return null;
				}
				$cell = substr( $cell, $i + 1 );
				break;
			}
		}
		return trim( preg_replace( '/\s+/u', ' ', $cell ) );
	}

	/**
	 * The record label for a subobject entry such as {{Finding/subobject|...}}, or null for
	 * any other template. Subobjects are separate entities stored on the page, so each one is
	 * embedded on its own instead of being averaged into the surrounding section.
	 */
	private function recordLabel( string $body ): ?string {
		$name = trim( explode( '|', $body, 2 )[0] );
		if ( !preg_match( '~^(?:Template:\s*)?([^\s#:{}\[\]<>|/][^#:{}\[\]<>|\r\n]*?)\s*/\s*subobject$~iuD', $name, $match ) ) {
			return null;
		}
		$label = str_replace( '_', ' ', trim( $match[1] ) );
		return strlen( $label ) <= 128 ? $label : null;
	}

	/** @return list<string> */
	private function extractTemplateValues( string $body ): array {
		$firstPipe = strpos( $body, '|' );
		if ( $firstPipe === false ||
			!preg_match( '~^(?:Template:\s*)?[^\s#:{}\[\]<>][^#:{}\[\]<>\r\n]*$~iuD',
				trim( substr( $body, 0, $firstPipe ) )
			)
		) {
			return [];
		}

		$values = [];
		$ends = [];
		$fieldStart = $position = $firstPipe + 1;
		$hasContainer = false;
		$openers = [ '{{{' => '}}}', '{{' => '}}', '{|' => '|}', '[[' => ']]' ];
		while ( preg_match( '~\{\{\{|\{\{|\{\||\}\}\}?|\|\}|\[\[|\[(?=(?:https?://|//))|\]\]?|\|~i',
			$body, $match, PREG_OFFSET_CAPTURE, $position
		) ) {
			[ $token, $offset ] = $match[0];
			$position = $offset + strlen( $token );
			$end = end( $ends );
			if ( $end !== false && str_starts_with( $token, $end ) ) {
				array_pop( $ends );
				$position = $offset + strlen( $end );
			} elseif ( isset( $openers[$token] ) ) {
				$ends[] = $openers[$token];
				// A value with nested templates, parameters or tables is not literal.
				$hasContainer = $hasContainer || $token[0] === '{';
			} elseif ( $token === '[' ) {
				$ends[] = ']';
			} elseif ( $token[0] === '|' && $ends === [] ) {
				if ( !$hasContainer ) {
					$this->appendNamedValue( $values, substr( $body, $fieldStart, $offset - $fieldStart ) );
				}
				$fieldStart = $offset + 1;
				$hasContainer = false;
			}
		}

		if ( $ends === [] && !$hasContainer ) {
			$this->appendNamedValue( $values, substr( $body, $fieldStart ) );
		}
		return $values;
	}

	/** @param list<string> &$values */
	private function appendNamedValue( array &$values, string $field ): void {
		if ( preg_match( '~^\s*([^=\[\]{}<>\r\n]+?)\s*=(.*)$~sD', $field, $parts ) &&
			( $name = trim( $parts[1] ) ) !== '' && !ctype_digit( $name ) &&
			( $value = trim( $parts[2] ) ) !== ''
		) {
			$values[] = str_replace( '_', ' ', $name ) . ': ' . $value;
		}
	}

	private function extractInternalLinks( string $source, bool $category ): string {
		$result = '';
		$position = 0;

		while ( ( $open = strpos( $source, '[[', $position ) ) !== false ) {
			$result .= substr( $source, $position, $open - $position );
			$start = $open + 2;
			$scan = $start;
			$depth = 1;
			$nested = false;

			while ( $depth > 0 && preg_match( '~\[\[|\]\]~', $source, $match, PREG_OFFSET_CAPTURE, $scan ) ) {
				[ $token, $offset ] = $match[0];
				$scan = $offset + 2;
				if ( $token === '[[' ) {
					$depth++;
					$nested = true;
				} else {
					$depth--;
				}
			}

			if ( $depth !== 0 ) {
				return $result;
			}
			$position = $scan;
			[ $target, $label ] = array_pad( explode( '|', substr( $source, $start, $scan - $start - 2 ), 2 ), 2, '' );
			$target = trim( $target );
			$decodedTarget = html_entity_decode( $target, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			if ( $nested || str_contains( $label, '|' ) ) {
				$result .= ' ';
				continue;
			}

			// Namespaced and semantic links are omitted unless the structured policy allows a property value.
			if ( str_contains( $decodedTarget, ':' ) ) {
				if ( $category && $this->indexStructuredValues &&
					preg_match( '~^Category:([^:#\[\]{}<>\r\n]+)$~iD', $target, $parent )
				) {
					$result .= 'Parent category: ' . str_replace( '_', ' ', trim( $parent[1] ) );
				} elseif ( $this->indexStructuredValues &&
					preg_match( '~^([^:#\[\]{}<>]+)::\s*(\S.*)$~sD', $target, $property ) &&
					!str_contains( html_entity_decode( $property[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ':' )
				) {
					$result .= str_replace( '_', ' ', trim( $property[1] ) ) . ': ' . $property[2];
				} else {
					$result .= ' ';
				}
				continue;
			}

			$display = $label !== '' ? $label : str_replace( '_', ' ', explode( '#', $target, 2 )[0] );
			$result .= $display === '' ? ' ' : $display;
		}

		return $result . substr( $source, $position );
	}
}
