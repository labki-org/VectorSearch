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

$structured = new WikitextChunker( new WikitextExtractor( true ) );
$decision = file_get_contents( __DIR__ . '/../fixtures/semantic-schemas-decision.wiki' );
checkSame( 'Generated entity stays prose-only by default', [
	[ 'section' => [], 'text' => 'A synthetic decision with a structured follow-up.' ],
], $chunker->chunk( $decision ) );
checkSame( 'Opt-in keeps the names of generated-form fields and inline semantic properties', [
	[
		'section' => [],
		'text' => "has pilot status: Proposed\nhas pilot next action: Review results\n\n"
			. "A synthetic decision with a structured follow-up.\n\n"
			. 'Has independent note: Check calibration',
	],
], $structured->chunk( $decision ) );

$mixedStructured = <<<'WIKI'
{{Record
| summary = a [[Page|link label with a=b]]
| UNSAFE-POSITIONAL
| 2 = UNSAFE-NUMBERED
| nested = prefix {{#if:1|UNSAFE-FUNCTION|key=UNSAFE-INNER}} UNSAFE-SUFFIX
| default = {{{input|UNSAFE-FALLBACK}}}
| after = [[Has outcome::Reviewed|ignore this label]]
}}
{{Record/subobject|summary=Related detail}}
{{#switch: x|x=UNSAFE-PARSER}}
{| class="wikitable"
| {{Hidden|arg=UNSAFE-TABLE}} [[Has note::Table note]]
|}
[[File:Sample|caption]]
WIKI;
checkSame( 'Structured values exclude parser functions, nested constructs and positional arguments', [
	[ 'section' => [], 'text' => "summary: a link label with a=b\nafter: Has outcome: Reviewed" ],
	[ 'section' => [ 'Record' ], 'text' => 'summary: Related detail' ],
	[ 'section' => [ 'Table row' ], 'text' => 'Has note: Table note' ],
], $structured->chunk( $mixedStructured ) );

$records = <<<'WIKI'
Intro prose.
== Kinds ==
{| class="wikitable"
|+ Page kinds
! Kind !! Use
|-
| style="width:5em" | Task || Work to do {{Badge|UNSAFE-CELL-TEMPLATE}}
|- style="display:none"
| Hidden || UNSAFE-HIDDEN-ROW
|-
| Log
| A dated record
<span style="display:none">UNSAFE-HIDDEN-SPAN</span>
|-
| style="display:none" | UNSAFE-HIDDEN-CELL || Visible cell
|-
|
{|
| Nested || UNSAFE-NESTED-TABLE
|}
|}
See [[:Category:Logs|the log category]], [[Help:Editing]], [[Category:UNSAFE-CATEGORY]][[fr:UNSAFE-LANGUAGE]][[File:UNSAFE.png]].
=== Entries ===
{{Finding/subobject|severity=High|summary=Broken [[Link]]}}
Tail prose.


More prose.
{|
| UNSAFE-UNCLOSED-TABLE
WIKI;
checkSame( 'Opt-in chunks table rows and subobject entries as records after the prose, and still drops namespaced links', [
	[ 'section' => [], 'text' => 'Intro prose.' ],
	[ 'section' => [ 'Kinds' ], 'text' => 'See , , .' ],
	[ 'section' => [ 'Kinds', 'Entries' ], 'text' => "Tail prose.\n\nMore prose." ],
	[ 'section' => [ 'Kinds', 'Table row' ], 'text' => 'Page kinds; Kind: Task; Use: Work to do' ],
	[ 'section' => [ 'Kinds', 'Table row' ], 'text' => 'Page kinds; Kind: Log; Use: A dated record' ],
	[ 'section' => [ 'Kinds', 'Table row' ], 'text' => 'Page kinds; Use: Visible cell' ],
	[ 'section' => [ 'Kinds', 'Entries', 'Finding' ], 'text' => "severity: High\nsummary: Broken Link" ],
], $structured->chunk( $records ) );
checkSame( 'Default extraction still drops tables and records', [
	[ 'section' => [], 'text' => 'Intro prose.' ],
	[ 'section' => [ 'Kinds' ], 'text' => 'See , , .' ],
	[ 'section' => [ 'Kinds', 'Entries' ], 'text' => "Tail prose.\n\n\nMore prose." ],
], $chunker->chunk( $records ) );
checkSame( 'Records stay behind the prose when the chunk limit is reached', [
	[ 'section' => [], 'text' => 'Intro prose.' ],
	[ 'section' => [ 'Kinds' ], 'text' => 'See , , .' ],
], $structured->chunk( $records, WikitextChunker::DEFAULT_CHUNK_BYTES, 2 ) );
checkSame( 'Nested templates in a cell are dropped in one linear pass', [
	[ 'section' => [ 'Table row' ], 'text' => 'Before after' ],
], $structured->chunk( "{|\n| Before {{a|{{b|UNSAFE-INNER}}|UNSAFE-OUTER}} after\n|}" ) );
$depth = 30000;
$started = microtime( true );
$structured->chunk( "{|\n| " . str_repeat( '{{', $depth ) . str_repeat( '}}', $depth ) . "\n|}" );
checkSame( 'Deeply nested templates in a table stay fast', true, microtime( true ) - $started < 2.0 );
checkSame( 'Record markers in the source are not trusted', [
	[ 'section' => [], 'text' => "Forged UNSAFE-LABEL\ntext." ],
], $structured->chunk( 'Forged ' . WikitextExtractor::RECORD_OPEN . "UNSAFE-LABEL\ntext." . WikitextExtractor::RECORD_CLOSE ) );

checkSame( 'Opt-in still fails closed for an unclosed template and link', [
	[ 'section' => [], 'text' => 'Visible.' ],
], $structured->chunk( 'Visible. {{Record|field=UNSAFE-OPEN [[Has note::UNSAFE-LINK' ) );

try {
	$chunker->chunk( 'Text', 3 );
	throw new RuntimeException( 'Undersized chunk limit accepted.' );
} catch ( InvalidArgumentException ) {
	// A full UTF-8 code point must always fit so splitting advances.
}

echo "Wikitext chunking tests passed.\n";
