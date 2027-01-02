<?php
/**
 * CLI harness: blind bio routing through the live Google write path.
 *
 * Usage: php tests/support/php-blind-bio.php <definition.json> submit|retry|save
 */

// phpcs:disable
function wp_json_encode( $d ) {
	return json_encode( $d );
}
class WP_Error {}
function is_wp_error( $t ) {
	return $t instanceof WP_Error;
}

$root = dirname( __DIR__, 2 );
require_once $root . '/includes/class-portal-options.php';
require_once $root . '/includes/Definition/class-portal-definition.php';
require_once $root . '/includes/Definition/class-portal-site-defaults.php';
require_once $root . '/includes/Submission/class-portal-files.php';
require_once $root . '/includes/Submission/class-portal-submission-field-rules.php';
require_once $root . '/includes/Submission/class-portal-submission-destinations.php';
require_once $root . '/includes/Submission/class-portal-packet-policy.php';
require_once $root . '/includes/Submission/class-portal-packet-store.php';
require_once $root . '/includes/adapters/class-portal-google-store.php';

class Blind_Fake_Store {
	public $drive = array();
	public $rows  = array();
	private $parent = '';
	private $sheet  = '';
	public function drive_parent( $id ) { $this->parent = $id; }
	public function create_drive_subfolder( $name ) { return $this->parent . '/' . $name; }
	public function store_drive_bytes( $name ) {
		$this->drive[] = array( $this->parent, $name );
		return 'file-' . count( $this->drive );
	}
	public function gsheet( $id ) { $this->sheet = $id; }
	public function gsheet_row() {}
	public function add_row( ...$cells ) { $this->rows[] = array( $this->sheet, $cells ); }
}

$definition = json_decode( file_get_contents( $argv[1] ), true );
$mode       = $argv[2];

if ( 'save' === $mode ) {
	echo json_encode( Portal_Definition::validate( $definition )['mapping']['fieldDest'] );
	exit;
}

$fake  = new Blind_Fake_Store();
$store = new Portal_Google_Store( $fake, $definition );
$store->set_submission_id( 'app-1' );
$out = array( 'error' => null );

if ( 'retry' === $mode ) {
	$dir     = sys_get_temp_dir() . '/dg-blind-' . getmypid();
	$packets = new Portal_Packet_Store( $dir, null, $store );
	$packets->record( '7', array( 'applicationId' => 'app-1' ) );
	$packet       = $packets->replace_file( '7', 'app-1', 'bio', 'bytes', 'bio.pdf' );
	$out['error'] = isset( $packet['replacementError'] ) ? $packet['replacementError']['message'] : null;
	array_map( 'unlink', array_merge( glob( $dir . '/*' ), glob( $dir . '/.??*' ) ) );
	rmdir( $dir );
} else {
	try {
		$score = $store->store_file( '7', 'score', 'bytes', 'score.pdf' );
		$bio   = $store->store_file( '7', 'bio', 'bytes', 'bio.pdf' );
		$store->ensure_application_folder( '7' );
		$store->append_row(
			'7',
			array(
				'score_path' => $score,
				'bio_path'   => $bio,
				'files'      => $store->folder_url(),
			)
		);
	} catch ( Exception $e ) {
		$out['error'] = $e->getMessage();
	}
}

echo json_encode( $out + array( 'drive' => $fake->drive, 'rows' => $fake->rows ) );
