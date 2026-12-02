<?php

declare( strict_types = 1 );

use MediaWiki\Extension\VectorSearch\WikitextChunker;
use MediaWiki\Extension\VectorSearch\WikitextExtractor;

require_once dirname( __DIR__, 2 ) . '/includes/WikitextExtractor.php';
require_once dirname( __DIR__, 2 ) . '/includes/WikitextChunker.php';

function checkSame( string $scenario, mixed $expected, mixed $actual ): void {
	if ( $actual !== $expected ) {
		fwrite( STDERR, "$scenario\nExpected: " . var_export( $expected, true ) .
			"\nActual: " . var_export( $actual, true ) . "\n" );
		exit( 1 );
	}
}

$chunker = new WikitextChunker();

$withHeadings = <<<'WIKI'
Opening '''QC-118''' notes on [[Sample page|the sample]].
== Methods ==
* Kept <code>STD_200A</code> at 2.5&nbsp;V.
=== Measurements ===
[https://example.org/document Readings] confirmed the result.
== Discussion ==
See [[Earlier_work]].
WIKI;

checkSame( 'Visible prose and parent-child heading paths', [
	[ 'section' => [], 'text' => 'Opening QC-118 notes on the sample.' ],
	[ 'section' => [ 'Methods' ], 'text' => 'Kept STD_200A at 2.5 V.' ],
	[ 'section' => [ 'Methods', 'Measurements' ], 'text' => 'Readings confirmed the result.' ],
	[ 'section' => [ 'Discussion' ], 'text' => 'See Earlier work.' ],
], $chunker->chunk( $withHeadings ) );

$withMetadata = <<<'WIKI'
{{Infobox person
| id = PRIVATE-TEMPLATE-FIELD
| nested = {{id|PRIVATE-NESTED-FIELD}}
| value = {{{input|PRIVATE-DEFAULT}}}
| escaped = <nowiki>}}</nowiki> PRIVATE-AFTER-NOWIKI
}}
<!-- PRIVATE-COMMENT -->
{| class="wikitable"
| PRIVATE-TABLE-OPTION
|}
== Finding{{heading annotation|PRIVATE-HEADING}} ==
The signal identifier is SYS-102.
<ref name="a > b">PRIVATE-REFERENCE</ref>
<span style="display:none"><b>PRIVATE-HIDDEN-HTML</b></span>
[[Has internal id::PRIVATE-ANNOTATION]]
[[Category:PRIVATE-CATEGORY]]
[[File:PRIVATE-FILE|Caption [[Nested link|PRIVATE-LABEL]] PRIVATE-TAIL]]
[[File&#58;Image|PRIVATE-ENCODED-NAMESPACE]]
[https://example.org/PRIVATE-URL]
{<!-- splitting comment -->{template|PRIVATE-ADJACENT-BRACES}}
WIKI;

checkSame( 'Exclude source-only fields, including arguments inside headings and nested syntax', [
	[ 'section' => [ 'Finding' ], 'text' => 'The signal identifier is SYS-102.' ],
], $chunker->chunk( $withMetadata ) );

checkSame( 'Fail closed for an unclosed template', [ [ 'section' => [], 'text' => 'Visible.' ] ],
	$chunker->chunk( 'Visible. {{Template|PRIVATE-FIELD {{Nested|PRIVATE-DETAIL}} PRIVATE-TAIL' )
);
checkSame( 'Fail closed for an unclosed attributed HTML block', [ [ 'section' => [], 'text' => 'Visible.' ] ],
	$chunker->chunk( 'Visible. <span style="display:none">PRIVATE-TEXT' )
);
checkSame( 'Fail closed for an unclosed link with a private target', [ [ 'section' => [], 'text' => 'Visible.' ] ],
	$chunker->chunk( 'Visible. [[Category:PRIVATE-CATEGORY' )
);
checkSame( 'Redirects yield no chunks', [], $chunker->chunk( "<!-- comment -->\n#REDIRECT [[Target]]" ) );
checkSame( 'Template-only pages yield no chunks', [], $chunker->chunk( '{{Project|internalId=PRIVATE-VALUE}}' ) );
checkSame( 'Invalid UTF-8 yields no chunks', [], $chunker->chunk( "Malformed \xC0\xAF" ) );
checkSame( 'Oversized sources yield no chunks', [],
	$chunker->chunk( str_repeat( 'x', WikitextExtractor::MAX_SOURCE_BYTES + 1 ) )
);

checkSame( 'Paragraph boundary within a chunk budget', [
	[ 'section' => [], 'text' => 'alpha beta' ],
	[ 'section' => [], 'text' => 'gamma delta' ],
], $chunker->chunk( "alpha beta\n\ngamma delta", 15 ) );
checkSame( 'UTF-8 hard boundary and maximum chunk count', [
	[ 'section' => [], 'text' => '𠜎' ],
	[ 'section' => [], 'text' => '字' ],
], $chunker->chunk( '𠜎字𠜎', 4, 2 ) );
checkSame( 'Unbroken identifiers split without losing bytes', 'ABCDEFGHIJKL',
	implode( '', array_column( $chunker->chunk( 'ABCDEFGHIJKL', 5 ), 'text' ) )
);
checkSame( 'Heading metadata has an independent UTF-8 byte cap', [
	[ 'section' => [ str_repeat( '字', 42 ) ], 'text' => 'Prose.' ],
], $chunker->chunk( '== ' . str_repeat( '字', 100 ) . " ==\nProse." ) );

try {
	$chunker->chunk( 'Text', 3 );
	throw new RuntimeException( 'Undersized chunk limit accepted.' );
} catch ( InvalidArgumentException ) {
	// A full UTF-8 code point must always fit so splitting advances.
}

echo "Wikitext chunking tests passed.\n";
