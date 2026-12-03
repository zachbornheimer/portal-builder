<?php
/** WP-CLI eval-file entry: source bytes and backup path arrive only over stdin. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 ); }
require_once dirname( __DIR__ ) . '/includes/Submission/class-portal-receipt-import.php';
$input = json_decode( stream_get_contents( STDIN ), true, 32, JSON_THROW_ON_ERROR );
if ( ! is_array( $input ) || ! isset( $input['csv'], $input['backupDirectory'] ) || ! is_string( $input['csv'] ) || ! is_string( $input['backupDirectory'] ) ) {
	throw new InvalidArgumentException( 'Receipt import requires original CSV bytes and a private backup directory.' );
}
$result = Portal_Receipt_Import::apply( $input['csv'], $input['backupDirectory'] );
echo json_encode( $result, JSON_THROW_ON_ERROR ) . "\n";
