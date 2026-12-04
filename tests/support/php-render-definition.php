<?php
/**
 * CLI harness: render a definition JSON file without bootstrapping WordPress.
 * Polyfills escape helpers used by the renderer.
 */

// phpcs:disable
class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
}
function is_wp_error( $t ) {
	return $t instanceof WP_Error;
}
function wp_json_encode( $d ) {
	return json_encode( $d );
}
function esc_html( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
function wp_kses_post( $s ) {
	// Allow a small safe subset for static_html / disclaimer tests.
	return strip_tags( (string) $s, '<p><br><em><strong><a><span><ul><ol><li>' );
}

$repo_root = dirname( __DIR__, 2 );
require_once $repo_root . '/includes/Definition/class-portal-definition.php';
require_once $repo_root . '/includes/Definition/class-portal-site-defaults.php';
require_once $repo_root . '/includes/Definition/class-portal-definition-renderer.php';
$legal_file = $repo_root . '/includes/Definition/class-portal-legal-disclaimers.php';
if ( is_readable( $legal_file ) ) {
	require_once $legal_file;
}

$path = $argv[1] ?? '';
$inventory = '--control-names' === ( $argv[2] ?? '' );
if ( ! is_readable( $path ) ) {
	fwrite( STDERR, "unreadable $path\n" );
	exit( 2 );
}
$raw     = file_get_contents( $path );
$payload = json_decode( $raw, true );
if (
	! $inventory && is_array( $payload )
	&& isset( $payload['definition'] )
	&& is_array( $payload['definition'] )
	&& array_key_exists( 'legalDisclaimers', $payload )
) {
	if ( is_array( $payload['legalDisclaimers'] ) ) {
		$GLOBALS['dg_test_legal_disclaimers'] = $payload['legalDisclaimers'];
	}
	$raw = wp_json_encode( $payload['definition'] );
}
$result = Portal_Definition::from_json( $raw );
if ( is_wp_error( $result ) ) {
	fwrite( STDERR, $result->code . ': ' . $result->message . "\n" );
	exit( 1 );
}

$html = Portal_Definition_Renderer::render( $result );
if ( '' === $html ) {
	fwrite( STDERR, "empty render\n" );
	exit( 1 );
}

$out = array(
	'ok'   => true,
	'html' => $html,
	'checks' => array(
		'data_dg_render'     => false !== strpos( $html, 'data-dg-render="definition"' ),
		'title_of_work'      => false !== strpos( $html, 'Title of Work' ),
		'full_score'         => false !== strpos( $html, 'Full Score' ),
		'recording'          => false !== strpos( $html, 'Recording' ),
		'applicant_pack'     => false !== strpos( $html, 'data-dg-field-type="applicant_pack"' ),
		'work_title_name'    => false !== strpos( $html, 'name="sub_work_title"' ),
		'score_accept'       => false !== strpos( $html, 'application/pdf' ),
		'file_card'          => false !== strpos( $html, 'dg-file' ),
		'score_name'         => false !== strpos( $html, 'name="sub_score"' ),
		'file_open'          => false !== strpos( $html, 'data-dg-file-open' ),
		'file_open_idle'     => false !== strpos( $html, 'Open to confirm' ),
		'file_open_opened'   => false !== strpos( $html, 'data-label-opened' ),
		'file_remove'        => false !== strpos( $html, 'Remove upload' ),
		'no_file_confirm_cb' => false === strpos( $html, 'dg-file-confirm-input' ),
		'file_original'      => false !== strpos( $html, 'data-dg-file-original' ),
		'file_progress'      => false !== strpos( $html, 'data-dg-file-progress' ),
		'file_status'        => false !== strpos( $html, 'data-dg-file-status' ),
		'file_staged_input'  => false !== strpos( $html, 'data-dg-file-staged' ),
		'score_staged_name'  => false !== strpos( $html, 'name="sub_score_staged"' ),
	),
);
if ( $inventory ) {
	if ( ! class_exists( 'DOMDocument' ) ) {
		fwrite( STDERR, "control inventory requires PHP DOM; install the PHP XML/DOM extension\n" );
		exit( 1 );
	}
	// Parse elements, never text, comments, template source, or branch visibility.
	$document = new DOMDocument();
	$previous_errors = libxml_use_internal_errors( true );
	$loaded = $document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous_errors );
	if ( ! $loaded ) {
		fwrite( STDERR, "could not parse rendered HTML\n" );
		exit( 1 );
	}
	$xpath = new DOMXPath( $document );
	$names = array();
	foreach ( $xpath->query( '//input[@name] | //select[@name] | //textarea[@name]' ) as $control ) {
		$names[] = $control->getAttribute( 'name' );
	}
	$out['controlNames'] = array_values( array_unique( $names ) );
}
echo json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
exit( 0 );
