<?php
/** Local CLI bridge from definition/form validation to destination serialization. */
// phpcs:disable
class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code = $code;
		$this->message = $message;
		$this->data = $data;
	}
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value ) { return json_encode( $value ); }
$root = dirname( __DIR__, 2 );
require_once $root . '/includes/Definition/class-portal-definition.php';
require_once $root . '/includes/Submission/class-portal-submission-field-rules.php';
require_once $root . '/includes/Submission/class-portal-submission-validator.php';
require_once $root . '/includes/Submission/class-portal-submission-destinations.php';
$definition = Portal_Definition::from_json( file_get_contents( $argv[1] ) );
if ( is_wp_error( $definition ) ) {
	fwrite( STDERR, $definition->message . "\n" );
	exit( 1 );
}
$payload = json_decode( file_get_contents( $argv[2] ), true );
$validated = Portal_Submission_Validator::validate( $definition, $payload['values'] ?? array(), $payload['files'] ?? array() );
if ( is_wp_error( $validated ) ) {
	fwrite( STDERR, wp_json_encode( $validated ) . "\n" );
	exit( 1 );
}
$row = array_merge( $validated['values'], $validated['applicant'], $payload['drivePaths'] ?? array() );
echo wp_json_encode( array(
	'validated' => $validated,
	'named' => Portal_Submission_Destinations::named_values_for_sheet( $definition, $row, 'Housekeeping' ),
) );
