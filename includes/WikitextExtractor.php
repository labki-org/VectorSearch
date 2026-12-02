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

	public function __construct( private readonly bool $indexStructuredValues = false ) {
	}

	public function extract( string $source ): string {
		if ( strlen( $source ) > self::MAX_SOURCE_BYTES || preg_match( '//u', $source ) !== 1 ) {
			return '';
		}

		$source = $this->stripHtml( $source );
		$source = $this->stripContainers( $source );

		if ( preg_match( '/^\s*#redirect\s*\[\[/i', $source ) ) {
			return '';
		}

		$source = $this->extractInternalLinks( $source );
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

	private function stripContainers( string $source ): string {
		$closers = [ '{{{' => '}}}', '{{' => '}}', '{|' => '|}' ];
		$expected = [];
		$position = 0;
		$result = '';
		$templateStart = null;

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
				continue;
			}

			$closer = end( $expected );
			if ( $closer !== false && str_starts_with( $token, $closer ) ) {
				$position = $offset + strlen( $closer );
				array_pop( $expected );
				if ( $expected === [] && $templateStart !== null ) {
					$values = $this->extractTemplateValues( substr( $source, $templateStart, $offset - $templateStart ) );
					if ( $values !== [] ) {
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

	private function extractInternalLinks( string $source ): string {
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
				$result .= $this->indexStructuredValues &&
					preg_match( '~^([^:#\[\]{}<>]+)::\s*(\S.*)$~sD', $target, $property ) &&
					!str_contains( html_entity_decode( $property[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ':' )
					? str_replace( '_', ' ', trim( $property[1] ) ) . ': ' . $property[2]
					: ' ';
				continue;
			}

			$display = $label !== '' ? $label : str_replace( '_', ' ', explode( '#', $target, 2 )[0] );
			$result .= $display === '' ? ' ' : $display;
		}

		return $result . substr( $source, $position );
	}
}
