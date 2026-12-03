<?php
/** Isolated original-export enrichment scenarios using the production receipt store. */
$GLOBALS['receipt_options'] = array();
$GLOBALS['fail_enrichment'] = false;
function get_option( $key, $default = false ) {
	return $GLOBALS['receipt_options'][ $key ] ?? $default; }
function add_option( $key, $value, $deprecated = '', $autoload = false ) {
	if ( isset( $GLOBALS['receipt_options'][ $key ] ) || ( $GLOBALS['fail_enrichment'] && 'dg_receipt_details_app-two' === $key ) ) {
		return false; }
	$GLOBALS['receipt_options'][ $key ] = $value;
	return true;
}
function delete_option( $key ) {
	unset( $GLOBALS['receipt_options'][ $key ] );
	return true; }
function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
require_once dirname( __DIR__, 2 ) . '/includes/Submission/class-portal-receipt.php';
require_once dirname( __DIR__, 2 ) . '/includes/Submission/class-portal-receipt-import.php';
$directory = $argv[1];
$scenario  = $argv[2];
$rows      = array();
foreach ( array( 'app-one', 'app-two' ) as $id ) {
	$token = Portal_Receipt::token( $id );
	$url   = 'https://isjac.org/?p=25657&dg-receipt=1&app=' . $id . '&t=' . $token;
	Portal_Receipt::store(
		$id,
		array(
			'applicationId' => $id,
			'portalId'      => 25657,
			'portalTitle'   => 'Symposium',
			'applicantName' => $id,
			'email'         => $id . '@example.org',
			'receiptUrl'    => $url,
			'dateReceived'  => 'Oct 13, 2026',
		)
	);
	$rows[] = array( $id, 'https://drive.google.com/file/d/bio', 'scores', '', 'A work, with commas', 'arrangement', '', 'https://drive.google.com/drive/folders/app', $id, $url, $id . '@example.org', 'Oct 13, 2026' );
}
if ( 'identity' === $scenario ) {
	$rows[1][0] = 'other applicant'; }
if ( 'token' === $scenario ) {
	$rows[1][9] .= 'tampered'; }
if ( 'duplicate' === $scenario ) {
	$rows[1] = $rows[0]; }
if ( 'url' === $scenario ) {
	$rows[1][1] = 'javascript:alert(1)'; }
if ( 'rollback' === $scenario ) {
	$GLOBALS['fail_enrichment'] = true; }
$stream = fopen( 'php://memory', 'r+' );
fputcsv( $stream, Portal_Receipt_Import::COLUMNS, ',', '"', '' );
foreach ( $rows as $row ) {
	fputcsv( $stream, $row, ',', '"', '' ); }
rewind( $stream );
$csv = stream_get_contents( $stream );
fclose( $stream );
$before = $GLOBALS['receipt_options'];
try {
	$result    = Portal_Receipt_Import::apply( $csv, $directory );
	$again     = Portal_Receipt_Import::apply( $csv, $directory );
	$plan      = Portal_Receipt_Import::plan( $csv );
	$first     = Portal_Receipt::load( 'app-one', $plan[0]['token'], 25657 );
	$canonical = true;
	foreach ( $before as $key => $value ) {
		$canonical = $canonical && $GLOBALS['receipt_options'][ $key ] === $value; }
	echo json_encode(
		array(
			'result'             => $result,
			'replayEnriched'     => $again['enriched'],
			'canonicalUnchanged' => $canonical,
			'partial'            => $first['snapshot']['partial'],
			'fields'             => $first['snapshot']['fields'],
			'backupMode'         => fileperms( $result['backup'] ) & 0777,
		)
	);
} catch ( Throwable $error ) {
	echo json_encode(
		array(
			'rejected'  => true,
			'unchanged' => $before === $GLOBALS['receipt_options'],
			'reason'    => $error->getMessage(),
		)
	);
}
