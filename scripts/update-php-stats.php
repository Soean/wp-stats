<?php
/**
 * Append the current month's PHP version stats to php.html.
 *
 * Pulls the same data that https://wordpress.org/about/stats/ renders, from
 * its underlying API, and appends a row to the `rawData` table in
 * php.html — unless a row for the current month is already present.
 */

const STATS_URL = 'https://api.wordpress.org/stats/php/1.1/';
const PHP_HTML = __DIR__ . '/../php.html';

const RAW_DATA_PATTERN = '/'
	. '(?P<header>[ \t]*\/\/\tDate[^\n]*\n)'
	. '[ \t]*const rawData = `\n'
	. '(?P<rows>.*?)'
	. '\n(?P<indent>[ \t]*)`;'
	. '/s';

function version_keys_from_header( string $header_line ): array {
	// e.g. "\t\t//\tDate      \t7.4  \t8.0  \t...\t8.6\n"
	$columns = array_slice( explode( "\t", trim( $header_line ) ), 2 );
	return array_map( 'trim', $columns );
}

function emit_output( bool $changed, string $month = '' ): void {
	$output_path = getenv( 'GITHUB_OUTPUT' );
	if ( ! $output_path ) {
		return;
	}
	file_put_contents(
		$output_path,
		'changed=' . ( $changed ? 'true' : 'false' ) . "\nmonth={$month}\n",
		FILE_APPEND
	);
}

function main(): void {
	$html = file_get_contents( PHP_HTML );

	if ( ! preg_match( RAW_DATA_PATTERN, $html, $match, PREG_OFFSET_CAPTURE ) ) {
		fwrite( STDERR, "Could not locate the rawData table in php.html\n" );
		exit( 1 );
	}

	$version_keys = version_keys_from_header( $match['header'][0] );

	$rows = array_values( array_filter(
		explode( "\n", $match['rows'][0] ),
		fn( $line ) => trim( $line ) !== ''
	) );

	$last_row = end( $rows );
	$row_indent = substr( $last_row, 0, strlen( $last_row ) - strlen( ltrim( $last_row, "\t" ) ) );

	$target_date = gmdate( 'Y-m-01' );

	foreach ( $rows as $row ) {
		if ( str_starts_with( trim( $row ), $target_date ) ) {
			echo "Row for {$target_date} already present, nothing to do.\n";
			emit_output( false );
			return;
		}
	}

	$response = file_get_contents( STATS_URL, false, stream_context_create( [
		'http' => [ 'timeout' => 30 ],
	] ) );
	if ( $response === false ) {
		fwrite( STDERR, 'Failed to fetch ' . STATS_URL . "\n" );
		exit( 1 );
	}
	if ( ! json_validate( $response ) ) {
		fwrite( STDERR, "API response from " . STATS_URL . " is not valid JSON:\n{$response}\n" );
		exit( 1 );
	}
	$stats = json_decode( $response, true );

	$values = [];
	foreach ( $version_keys as $key ) {
		$values[] = isset( $stats[ $key ] ) ? round( (float) $stats[ $key ], 2 ) : null;
	}

	// Trim trailing versions the API hasn't reported yet (e.g. a version
	// that's not released as stable yet), matching the existing convention
	// of optional trailing columns (see 8.5/8.6 in the current data).
	while ( $values && end( $values ) === null ) {
		array_pop( $values );
	}

	if ( in_array( null, $values, true ) ) {
		fwrite( STDERR, 'Unexpected gap in API data for versions ' . implode( ', ', $version_keys ) . "\n" );
		exit( 1 );
	}

	$formatted = array_map( fn( $v ) => number_format( $v, 2 ), $values );
	$new_row = $row_indent . $target_date . "\t" . implode( "\t", $formatted );
	$new_rows_block = $match['rows'][0] . "\n" . $new_row;

	$rows_start = $match['rows'][1];
	$rows_end = $rows_start + strlen( $match['rows'][0] );
	$updated_html = substr( $html, 0, $rows_start ) . $new_rows_block . substr( $html, $rows_end );

	file_put_contents( PHP_HTML, $updated_html );

	$month_label = gmdate( 'F Y' );
	echo "Added row for {$target_date}: " . trim( $new_row ) . "\n";
	emit_output( true, $month_label );
}

main();
