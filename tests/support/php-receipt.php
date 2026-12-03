<?php
/**
 * CLI harness: receipt URL/HMAC + mailer interpolation (no WordPress).
 *
 *   php tests/support/php-receipt.php url <portalId> <appId>
 *   php tests/support/php-receipt.php load <appId> <token>
 *   php tests/support/php-receipt.php render <appId> <token> [name] [email]
 *   php tests/support/php-receipt.php interpolate <template.json> <tokens.json>
 *   php tests/support/php-receipt.php send <message.json> <artifactDir>
 */

// phpcs:disable
class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_data() {
		return $this->data;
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
function esc_url( $s ) {
	return (string) $s;
}
function esc_html__( $s, $domain = '' ) {
	unset( $domain );
	return esc_html( $s );
}
function sanitize_text_field( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function wp_unslash( $s ) {
	return is_string( $s ) ? stripslashes( $s ) : $s;
}
function get_the_title( $post_id ) {
	unset( $post_id );
	return '2027 Call for Scores and Papers';
}
function get_permalink( $post_id ) {
	return 'http://localhost:10033/portal/' . (int) $post_id;
}
function home_url( $path = '/' ) {
	return 'http://localhost:10033' . $path;
}
function add_query_arg( $args, $url ) {
	$sep = false === strpos( $url, '?' ) ? '?' : '&';
	return $url . $sep . http_build_query( $args );
}
function add_action() {}
function add_filter() {}
function plugins_url( $path = '', $plugin = '' ) {
	unset( $plugin );
	return 'http://localhost:10033/wp-content/plugins/portal-builder/' . ltrim( (string) $path, '/' );
}

$GLOBALS['dg_option_store'] = array();

/**
 * @param string $key     Option name.
 * @param mixed  $default Default when unset.
 * @return mixed
 */
function get_option( $key, $default = false ) {
	$store = $GLOBALS['dg_option_store'];
	if ( is_array( $store ) && array_key_exists( $key, $store ) ) {
		return $store[ $key ];
	}
	return $default;
}

function add_option( $key, $value, $deprecated = '', $autoload = null ) {
	unset( $deprecated, $autoload );
	if ( ! empty( $GLOBALS['dg_option_write_fail'] ) || array_key_exists( $key, $GLOBALS['dg_option_store'] ) ) {
		return false;
	}
	if ( ! empty( $GLOBALS['dg_concurrent_receipt'] ) ) {
		$value = $GLOBALS['dg_concurrent_receipt'];
	}
	if ( 0 === strpos( $key, 'dg_receipt_details_' ) && ! empty( $GLOBALS['dg_details_race'] ) ) {
		$canonical_key = Portal_Receipt::OPTION_PREFIX . 'dg_details';
		if ( 'revoke' === $GLOBALS['dg_details_race'] ) {
			$GLOBALS['dg_option_store'][ $canonical_key ]['token'] = '';
		} else {
			$GLOBALS['dg_option_store'][ $canonical_key ]['applicantName'] = 'Different person';
		}
	}
	$GLOBALS['dg_option_store'][ $key ] = $value;
	return true;
}
$repo_root = dirname( __DIR__, 2 );

require_once $repo_root . '/includes/class-portal-options.php';
require_once $repo_root . '/includes/Submission/class-portal-files.php';
require_once $repo_root . '/includes/Submission/class-portal-test-mode.php';
require_once $repo_root . '/includes/Submission/class-portal-mailer.php';
$receipt_file = $repo_root . '/includes/Submission/class-portal-receipt.php';
if ( ! is_readable( $receipt_file ) ) {
	fwrite( STDERR, "missing Portal_Receipt\n" );
	exit( 1 );
}
require_once $receipt_file;
require_once $repo_root . '/includes/Definition/class-portal-public-render.php';

$op = isset( $argv[1] ) ? (string) $argv[1] : '';

try {
	$result = run_receipt_op( $op, array_slice( $argv, 2 ) );
} catch ( Exception $e ) {
	fwrite( STDERR, $e->getMessage() . "\n" );
	exit( 1 );
}

echo json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
exit( 0 );

/**
 * @param string $op   url|load|render|interpolate|send.
 * @param array  $args Remaining argv.
 * @return mixed
 */
function run_receipt_op( $op, array $args ) {
	if ( 'render-record' === $op ) {
		$record = load_json_object( $args[0], 'saved receipt' );
		$GLOBALS['dg_option_store'][ Portal_Receipt::OPTION_PREFIX . $record['appId'] ] = $record;
		if ( isset( $args[1] ) && 'repeat' === $args[1] ) {
			Portal_Receipt::store( $record['appId'], array( 'portalId' => $record['portalId'], 'applicantName' => 'Changed identity', 'snapshot' => array( 'invalid' => true ) ) );
		}
		Portal_Receipt::use_secret( 'fresh-process-different-key' );
		$_GET = array( 'app' => $record['appId'], 't' => $record['token'] );
		return array( 'record' => Portal_Receipt::load( $record['appId'], $record['token'], $record['portalId'] ),
			'html' => Portal_Public_Render::render_receipt_view( $record['portalId'] ) );
	}
	if ( 'details' === $op ) {
		$input = load_json_object( $args[0], 'details scenario' );
		$app_id = 'dg_details';
		store_sample_receipt( $app_id );
		$key = Portal_Receipt::OPTION_PREFIX . $app_id;
		$canonical = $GLOBALS['dg_option_store'][ $key ];
		$token = Portal_Receipt::token( $app_id );
		$url = Portal_Receipt::url( 25657, $app_id );
		if ( isset( $input['native'] ) ) {
			$GLOBALS['dg_option_store'][ $key ]['snapshot'] = $input['native'];
			$canonical = $GLOBALS['dg_option_store'][ $key ];
		}
		$before = $GLOBALS['dg_option_store'];
		$attempts = array();
		foreach ( $input['attempts'] ?? array() as $attempt ) {
			if ( ! empty( $attempt['race'] ) ) {
				$GLOBALS['dg_details_race'] = $attempt['race'];
			}
			$attempts[] = Portal_Receipt::enrich( $attempt['appId'] ?? $app_id, $attempt['token'] ?? $token, $attempt['portalId'] ?? 25657, $attempt['snapshot'] );
		}
		if ( isset( $input['restore'] ) ) {
			$GLOBALS['dg_option_store'] = $input['restore'];
		}
		if ( ! empty( $input['revoke'] ) ) {
			$GLOBALS['dg_option_store'][ $key ]['token'] = '';
		}
		Portal_Receipt::use_secret( 'rotated-after-details' );
		$_GET = array( 'app' => $app_id, 't' => $token );
		return array( 'attempts' => $attempts, 'record' => Portal_Receipt::load( $app_id, $token, 25657 ),
			'html' => Portal_Public_Render::render_receipt_view( $input['renderPortal'] ?? 25657 ),
			'canonical_unchanged' => $canonical === $GLOBALS['dg_option_store'][ $key ],
			'url_unchanged' => $url === Portal_Receipt::url( 25657, $app_id ),
			'options' => $GLOBALS['dg_option_store'], 'writes' => $before !== $GLOBALS['dg_option_store'] );
	}
	if ( 'concurrent-issuance' === $op ) {
		$app_id = 'dg_concurrent';
		$GLOBALS['dg_concurrent_receipt'] = array( 'appId' => $app_id, 'token' => 'winning-bearer' );
		$stored = Portal_Receipt::store( $app_id, array( 'applicantName' => 'Losing writer' ) );
		parse_str( parse_url( Portal_Receipt::url( 25657, $app_id ), PHP_URL_QUERY ), $query );
		return array(
			'winning_bearer_preserved' => $stored['token'] === 'winning-bearer',
			'url_uses_winning_bearer' => $query['t'] === 'winning-bearer',
			'winning_bearer_authorized' => null !== Portal_Receipt::load( $app_id, 'winning-bearer' ),
		);
	}
	if ( 'restore-record' === $op ) {
		$record = load_json_object( $args[0], 'saved receipt' );
		$GLOBALS['dg_option_store'][ Portal_Receipt::OPTION_PREFIX . $record['appId'] ] = $record;
		Portal_Receipt::use_secret( 'new-process-rotated-key' );
		return array( 'authorized' => null !== Portal_Receipt::load( $record['appId'], $record['token'] ) );
	}
	if ( 'lifetime' === $op ) {
		$app_id = 'dg_persistent_receipt';
		$key = Portal_Receipt::OPTION_PREFIX . $app_id;
		Portal_Receipt::use_secret( 'original-receipt-key' );
		store_sample_receipt( $app_id );
		$original = Portal_Receipt::token( $app_id );
		$old_url = Portal_Receipt::url( 25657, $app_id );
		Portal_Receipt::use_secret( 'rotated-wordpress-auth-salt' );
		if ( isset( $args[1] ) && 'same-key' === $args[1] ) {
			Portal_Receipt::use_secret( 'original-receipt-key' );
		}
		$scenario = isset( $args[0] ) ? $args[0] : 'rotate';
		if ( 'repeat-store' === $scenario ) {
			store_sample_receipt( $app_id );
		} elseif ( 'delete' === $scenario ) {
			unset( $GLOBALS['dg_option_store'][ $key ] );
		} elseif ( 'revoke' === $scenario ) {
			$GLOBALS['dg_option_store'][ $key ]['token'] = '';
		} elseif ( 'replace' === $scenario ) {
			$GLOBALS['dg_option_store'][ $key ]['token'] = 'deliberately-replaced-token';
		} elseif ( 'missing-token' === $scenario ) {
			unset( $GLOBALS['dg_option_store'][ $key ]['token'] );
		} elseif ( 'wrong-app' === $scenario ) {
			$GLOBALS['dg_option_store'][ $key ]['appId'] = 'another-application';
		}
		$presented = 'cross-app' === $scenario ? 'another-application' : $app_id;
		$token = 'tamper' === $scenario ? str_repeat( '0', 64 ) : $original;
		$_GET = array( 'app' => $presented, 't' => $token );
		return array(
			'saved_record' => $GLOBALS['dg_option_store'][ $key ] ?? null,
			'authorized' => is_array( Portal_Receipt::load( $presented, $token ) ),
			'html' => Portal_Public_Render::render_receipt_view( 25657 ),
			'url_unchanged' => $old_url === Portal_Receipt::url( 25657, $app_id ),
			'token_unchanged' => $original === Portal_Receipt::token( $app_id ),
		);
	}
	if ( 'persistence-failure' === $op ) {
		$GLOBALS['dg_option_write_fail'] = true;
		try {
			store_sample_receipt( 'dg_failed_write' );
		} catch ( RuntimeException $e ) {
			return array( 'rejected' => true, 'message' => $e->getMessage() );
		}
		return array( 'rejected' => false );
	}
	if ( 'url' === $op ) {
		if ( ! class_exists( 'Portal_Receipt' ) || ! method_exists( 'Portal_Receipt', 'url' ) ) {
			throw new Exception( 'missing Portal_Receipt::url' );
		}
		$portal_id = isset( $args[0] ) ? $args[0] : '25657';
		$app_id    = isset( $args[1] ) ? $args[1] : 'dg_test_app';
		return array(
			'ok'  => true,
			'url' => Portal_Receipt::url( $portal_id, $app_id ),
		);
	}
	if ( 'load' === $op ) {
		if ( ! class_exists( 'Portal_Receipt' ) || ! method_exists( 'Portal_Receipt', 'load' ) ) {
			throw new Exception( 'missing Portal_Receipt::load' );
		}
		$app_id = isset( $args[0] ) ? (string) $args[0] : 'dg_test_app';
		$token  = isset( $args[1] ) ? (string) $args[1] : '';
		store_sample_receipt( $app_id );
		if ( 'good' === $token ) {
			$token = Portal_Receipt::token( $app_id );
		}
		$record = Portal_Receipt::load( $app_id, $token );
		return array(
			'ok'     => is_array( $record ),
			'record' => $record,
		);
	}
	if ( 'render' === $op ) {
		if ( ! method_exists( 'Portal_Public_Render', 'render_receipt_view' ) ) {
			throw new Exception( 'missing render_receipt_view' );
		}
		$app_id = isset( $args[0] ) ? (string) $args[0] : 'dg_test_app';
		$token  = isset( $args[1] ) ? (string) $args[1] : '';
		$name   = isset( $args[2] ) ? (string) $args[2] : 'Alice Secret';
		$email  = isset( $args[3] ) ? (string) $args[3] : 'alice.secret@example.com';
		store_sample_receipt( $app_id, $name, $email );
		if ( 'good' === $token && class_exists( 'Portal_Receipt' ) && method_exists( 'Portal_Receipt', 'token' ) ) {
			$token = Portal_Receipt::token( $app_id );
		} elseif ( 'bad' === $token ) {
			$token = 'deadbeef';
		}
		$_GET = array(
			'dg-receipt' => '1',
			'app'        => $app_id,
			't'          => $token,
			'name'       => $name,
			'email'      => $email,
		);
		return array(
			'ok'   => true,
			'html' => Portal_Public_Render::render_receipt_view( 25657 ),
		);
	}
	if ( 'interpolate' === $op ) {
		if ( ! method_exists( 'Portal_Mailer', 'interpolate' ) ) {
			throw new Exception( 'missing Portal_Mailer::interpolate' );
		}
		$template = load_json_value( isset( $args[0] ) ? $args[0] : '', 'template' );
		$tokens   = load_json_object( isset( $args[1] ) ? $args[1] : '', 'tokens' );
		if ( is_array( $template ) && isset( $template['template'] ) ) {
			$template = $template['template'];
		}
		return array(
			'ok'     => true,
			'result' => Portal_Mailer::interpolate( (string) $template, $tokens ),
		);
	}
	if ( 'send' === $op ) {
		if ( ! method_exists( 'Portal_Mailer', 'send' ) ) {
			throw new Exception( 'missing Portal_Mailer::send' );
		}
		$message  = load_json_object( isset( $args[0] ) ? $args[0] : '', 'message' );
		$artifact = isset( $args[1] ) ? (string) $args[1] : '';
		if ( '' === $artifact ) {
			throw new Exception( 'artifact dir required' );
		}
		if ( isset( $message['options'] ) && is_array( $message['options'] ) ) {
			$GLOBALS['dg_option_store'] = $message['options'];
			unset( $message['options'] );
		}
		unset( $message['name'] );
		$mailer = new Portal_Mailer( $artifact );
		$path   = $mailer->send( $message );
		$body   = is_readable( $path ) ? file_get_contents( $path ) : '{}';
		$payload = json_decode( $body, true );
		return array(
			'ok'      => true,
			'path'    => $path,
			'payload' => is_array( $payload ) ? $payload : array(),
		);
	}
	throw new Exception( 'usage: url|load|render|interpolate|send' );
}

/**
 * @param string $app_id Application id.
 * @param string $name   Applicant name.
 * @param string $email  Applicant email.
 * @return void
 */
function store_sample_receipt( $app_id, $name = 'Alice Secret', $email = 'alice.secret@example.com' ) {
	if ( ! method_exists( 'Portal_Receipt', 'store' ) ) {
		throw new Exception( 'missing Portal_Receipt::store' );
	}
	Portal_Receipt::store(
		$app_id,
		array(
			'applicationId' => $app_id,
			'portalId'      => '25657',
			'portalTitle'   => '2027 Call for Scores and Papers',
			'applicantName' => $name,
			'email'         => $email,
			'selection'     => 'papers',
			'submittedAt'   => 'Aug 15, 2026',
		)
	);
}

/**
 * @param string $path  Path.
 * @param string $label Error label.
 * @return array
 */
function load_json_object( $path, $label ) {
	$data = load_json_file( $path, $label );
	if ( ! is_array( $data ) ) {
		throw new Exception( $label . ' must be a JSON object' );
	}
	return $data;
}

/**
 * @param string $path  Path.
 * @param string $label Error label.
 * @return mixed
 */
function load_json_value( $path, $label ) {
	return load_json_file( $path, $label );
}

/**
 * @param string $path  Path.
 * @param string $label Error label.
 * @return mixed
 */
function load_json_file( $path, $label ) {
	if ( ! is_readable( $path ) ) {
		throw new Exception( 'unreadable ' . $label . ': ' . $path );
	}
	$decoded = json_decode( file_get_contents( $path ), true );
	if ( JSON_ERROR_NONE !== json_last_error() ) {
		throw new Exception( $label . ' is not valid JSON' );
	}
	return $decoded;
}
