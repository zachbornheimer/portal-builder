<?php
/**
 * CLI scenario runner: runs one definition submit against mock Sheet / Drive / Mail
 * artifacts, printing one JSON result.
 *
 * Usage:
 *   php tests/support/php-submit-pipeline.php \
 *     <definition.json> <submission.json> [artifactDir] [portalId] [flags]
 *
 * submission.json shape:
 * {
 *   "portalId": "herbolzheimer",
 *   "values": { "sub_name": "...", "sub_work_title": "..." },
 *   "files": {
 *     "score": { "name": "sample-score.pdf", "path": "tests/fixtures/files/sample-score.pdf" }
 *   }
 * }
 *
 * Paths in files.*.path are resolved relative to the repo root when not absolute.
 * Flags: --append --via-for-post --live-google --drive-fail --mail-fail=throw|false
 *        --open-state=open|preview|closed --mapping=PATH --seed-headers=JSON
 *        --operator-email=ADDR --admin-email=ADDR --log-dir=DIR
 *
 * @package DragonGate
 */

$repo_root = dirname( __DIR__, 2 );

require_once __DIR__ . '/wp-facsimile.php';

require_once $repo_root . '/includes/class-portal-options.php';
require_once $repo_root . '/includes/Definition/class-portal-definition.php';
require_once $repo_root . '/includes/Definition/class-portal-site-defaults.php';
$legal_file = $repo_root . '/includes/Definition/class-portal-legal-disclaimers.php';
if ( is_readable( $legal_file ) ) {
	require_once $legal_file;
}
require_once $repo_root . '/includes/Submission/class-portal-files.php';
require_once $repo_root . '/includes/Submission/class-portal-test-mode.php';
require_once $repo_root . '/includes/Submission/class-portal-sheet-store.php';
require_once $repo_root . '/includes/Submission/class-portal-drive-store.php';
require_once $repo_root . '/includes/Submission/class-portal-mailer.php';
require_once $repo_root . '/includes/Submission/class-portal-receipt.php';
require_once $repo_root . '/includes/Submission/class-portal-submission-field-rules.php';
require_once $repo_root . '/includes/Submission/class-portal-submission-validator.php';
require_once $repo_root . '/includes/Submission/class-portal-submission-selections.php';
require_once $repo_root . '/includes/Submission/class-portal-submit-admission.php';
require_once $repo_root . '/includes/Submission/class-portal-submission-destinations.php';
require_once $repo_root . '/includes/Submission/class-portal-staged-file.php';
require_once $repo_root . '/includes/Submission/class-portal-submission-pipeline.php';
require_once $repo_root . '/includes/adapters/class-portal-google-store.php';
require_once $repo_root . '/includes/Submission/class-portal-submit-log.php';
require_once __DIR__ . '/submission-fixtures.php';

$scenario = submit_scenario( $argv, $repo_root );
wp_facsimile_options( $scenario['options'] );

$run = run_submission( $scenario );

exit( write_result( $run, $scenario ) );

/**
 * Parses argv into one validated scenario.
 *
 * @param array  $argv      Argv.
 * @param string $repo_root Plugin root.
 * @return array<string,mixed>
 */
function submit_scenario( array $argv, $repo_root ) {
	$def_path  = $argv[1] ?? '';
	$sub_path  = $argv[2] ?? '';
	$artifact  = $argv[3] ?? null;
	$portal_id = $argv[4] ?? null;

	if ( ! is_readable( $def_path ) ) {
		fwrite( STDERR, "unreadable definition: $def_path\n" );
		exit( 2 );
	}
	if ( ! is_readable( $sub_path ) ) {
		fwrite( STDERR, "unreadable submission: $sub_path\n" );
		exit( 2 );
	}

	$definition = Portal_Definition::from_json( file_get_contents( $def_path ) );
	if ( is_wp_error( $definition ) ) {
		fwrite( STDERR, $definition->get_error_code() . ': ' . $definition->get_error_message() . "\n" );
		exit( 1 );
	}

	$submission = json_decode( file_get_contents( $sub_path ), true );
	if ( ! is_array( $submission ) ) {
		fwrite( STDERR, "submission must be a JSON object\n" );
		exit( 2 );
	}

	if ( isset( $submission['legalDisclaimers'] ) && is_array( $submission['legalDisclaimers'] ) ) {
		$GLOBALS['dg_test_legal_disclaimers'] = $submission['legalDisclaimers'];
	}

	$mapping_path = harness_flag_value( $argv, '--mapping' );
	if ( is_string( $mapping_path ) && '' !== $mapping_path ) {
		if ( ! is_absolute_path( $mapping_path ) ) {
			$mapping_path = $repo_root . DIRECTORY_SEPARATOR . ltrim( $mapping_path, '/\\' );
		}
		if ( ! is_readable( $mapping_path ) ) {
			fwrite( STDERR, "unreadable mapping: $mapping_path\n" );
			exit( 2 );
		}
		$mapping_overlay = json_decode( file_get_contents( $mapping_path ), true );
		if ( ! is_array( $mapping_overlay ) ) {
			fwrite( STDERR, "mapping must be a JSON object\n" );
			exit( 2 );
		}
		$raw_def = json_decode( file_get_contents( $def_path ), true );
		if ( ! is_array( $raw_def ) ) {
			fwrite( STDERR, "definition must be a JSON object to overlay mapping\n" );
			exit( 2 );
		}
		$raw_def['mapping'] = $mapping_overlay;
		$definition         = Portal_Definition::validate( $raw_def );
		if ( is_wp_error( $definition ) ) {
			fwrite( STDERR, $definition->get_error_code() . ': ' . $definition->get_error_message() . "\n" );
			exit( 1 );
		}
	}

	if ( null === $artifact || '' === $artifact ) {
		$artifact = Portal_Test_Mode::artifact_dir( $repo_root );
	} elseif ( ! is_absolute_path( $artifact ) ) {
		$artifact = $repo_root . DIRECTORY_SEPARATOR . ltrim( $artifact, '/\\' );
	}

	if ( null === $portal_id || '' === $portal_id ) {
		$portal_id = isset( $submission['portalId'] ) ? (string) $submission['portalId'] : 'cli-submit';
	}

	$log_dir = harness_flag_value( $argv, '--log-dir' );
	if ( ! is_string( $log_dir ) || '' === $log_dir ) {
		$log_dir = $artifact . DIRECTORY_SEPARATOR . 'dg-logs';
	} elseif ( ! is_absolute_path( $log_dir ) ) {
		$log_dir = $repo_root . DIRECTORY_SEPARATOR . ltrim( $log_dir, '/\\' );
	}

	$open_state_flag = harness_flag_value( $argv, '--open-state' );
	$mail_fail       = harness_flag_value( $argv, '--mail-fail' );
	$operator_email  = harness_flag_value( $argv, '--operator-email' );
	$admin_email     = harness_flag_value( $argv, '--admin-email' );

	return array(
		'definition'  => $definition,
		'portalId'    => (string) $portal_id,
		'artifactDir' => (string) $artifact,
		'logDir'      => (string) $log_dir,
		'values'      => isset( $submission['values'] ) && is_array( $submission['values'] ) ? $submission['values'] : array(),
		'files'       => harness_resolve_files( isset( $submission['files'] ) && is_array( $submission['files'] ) ? $submission['files'] : array(), $repo_root ),
		'append'      => in_array( '--append', $argv, true ),
		'viaForPost'  => in_array( '--via-for-post', $argv, true ),
		'liveGoogle'  => in_array( '--live-google', $argv, true ),
		'driveFail'   => in_array( '--drive-fail', $argv, true ),
		'openState'   => harness_open_state( $open_state_flag ),
		'seedHeaders' => harness_decode_headers( harness_flag_value( $argv, '--seed-headers' ) ),
		'mailFail'    => is_string( $mail_fail ) && '' !== $mail_fail ? $mail_fail : '',
		'options'     => array(
			'pb_operator_notify_email' => is_string( $operator_email ) ? $operator_email : '',
			'admin_email'              => is_string( $admin_email ) ? $admin_email : '',
		),
	);
}

/**
 * Resolve relative file paths against the repo root and fill missing names.
 *
 * @param array  $files     Submission files map.
 * @param string $repo_root Plugin root.
 * @return array<string,array>
 */
function harness_resolve_files( array $files, $repo_root ) {
	$resolved = array();
	foreach ( $files as $field_id => $meta ) {
		if ( ! is_array( $meta ) ) {
			continue;
		}
		if ( isset( $meta['path'] ) && is_string( $meta['path'] ) && ! is_absolute_path( $meta['path'] ) ) {
			$meta['path'] = $repo_root . DIRECTORY_SEPARATOR . ltrim( $meta['path'], '/\\' );
		}
		if ( empty( $meta['name'] ) && isset( $meta['path'] ) ) {
			$meta['name'] = basename( $meta['path'] );
		}
		$resolved[ $field_id ] = $meta;
	}
	return $resolved;
}

/**
 * Deterministic clock, distinct per portal so parallel scenarios never write
 * the same mail capture filename.
 *
 * @param string $portal_id Portal id.
 * @return callable
 */
function harness_clock( $portal_id ) {
	$base = 1700000000000 + ( crc32( (string) $portal_id ) % 100000000 );
	return static function () use ( $base ) {
		return $base;
	};
}

/**
 * Runs the scenario's single pipeline invocation.
 *
 * @param array<string,mixed> $scenario Scenario.
 * @return array{result:mixed,fileStore:object|null}
 */
function run_submission( array $scenario ) {
	$files_facade = new Portal_Files();
	$fixed_ms     = harness_clock( $scenario['portalId'] );

	if ( $scenario['viaForPost'] ) {
		return run_for_post( $scenario, $files_facade );
	}
	if ( $scenario['liveGoogle'] ) {
		return run_live( $scenario, $files_facade, $fixed_ms );
	}
	return run_artifacts( $scenario, $files_facade, $fixed_ms );
}

/**
 * WP runtime path: definition resolved from post meta, adapters from test mode.
 *
 * @param array<string,mixed> $scenario      Scenario.
 * @param Portal_Files        $files_facade  Files facade.
 * @return mixed
 */
function run_for_post( array $scenario, $files_facade ) {
	$GLOBALS['dg_facsimile_post_meta']['_portal_definition'] = wp_json_encode( $scenario['definition'] );

	$post_id = (int) $scenario['portalId'];
	if ( $post_id <= 0 ) {
		$post_id = 42;
	}
	$opts = array();
	if ( $scenario['liveGoogle'] ) {
		$opts['file_store'] = new Portal_Fake_File_Store( $scenario['seedHeaders'] );
	}
	if ( null !== $scenario['openState'] ) {
		$opts['open_state'] = $scenario['openState'];
	}
	$opts['log'] = new Portal_Submit_Log( $scenario['logDir'], $files_facade );

	return array(
		'result'    => Portal_Submission_Pipeline::process_for_post( $post_id, $scenario['values'], $scenario['files'], $opts ),
		'fileStore' => isset( $opts['file_store'] ) ? $opts['file_store'] : null,
	);
}

/**
 * Live Google ports with an injected fake FileStore.
 *
 * @param array<string,mixed> $scenario     Scenario.
 * @param Portal_Files        $files_facade Files facade.
 * @param callable            $fixed_ms     Clock.
 * @return mixed
 */
function run_live( array $scenario, $files_facade, $fixed_ms ) {
	$fake_store = new Portal_Fake_File_Store( $scenario['seedHeaders'] );
	$pipeline   = Portal_Submission_Composition::for_live(
		$scenario['definition'],
		$files_facade,
		$fixed_ms,
		$fake_store,
		$scenario['openState']
	);
	$pipeline->with_log( new Portal_Submit_Log( $scenario['logDir'], $files_facade ) );
	return array(
		'result'    => $pipeline->process( $scenario['portalId'], $scenario['definition'], $scenario['values'], $scenario['files'] ),
		'fileStore' => $fake_store,
	);
}

/**
 * Artifact stores, optionally with a failing Drive port or mailer.
 *
 * @param array<string,mixed> $scenario     Scenario.
 * @param Portal_Files        $files_facade Files facade.
 * @param callable            $fixed_ms     Clock.
 * @return mixed
 */
function run_artifacts( array $scenario, $files_facade, $fixed_ms ) {
	$sheets = new Portal_Sheet_Store( $scenario['artifactDir'], $files_facade );
	$drive  = new Portal_Drive_Store( $scenario['artifactDir'], $files_facade );
	if ( ! $scenario['append'] ) {
		$sheets->clear_portal( $scenario['portalId'] );
		$drive->clear_portal( $scenario['portalId'] );
		( new Portal_Submit_Log( $scenario['logDir'], $files_facade ) )->clear_portal( $scenario['portalId'] );
		harness_clear_mail( $scenario['artifactDir'], $scenario['portalId'], $files_facade );
	}
	if ( $scenario['driveFail'] ) {
		$drive = new Portal_Harness_Drive();
	}

	if ( '' === $scenario['mailFail'] && ! $scenario['driveFail'] ) {
		$pipeline = Portal_Submission_Composition::for_artifacts( $scenario['artifactDir'], $files_facade, $fixed_ms );
	} else {
		$mailer   = '' !== $scenario['mailFail']
			? new Portal_Harness_Mailer( $scenario['artifactDir'], $files_facade, $fixed_ms, $scenario['mailFail'] )
			: new Portal_Mailer( $scenario['artifactDir'], $files_facade, $fixed_ms );
		$pipeline = new Portal_Submission_Pipeline( $sheets, $drive, $mailer, $files_facade );
	}
	$pipeline->with_log( new Portal_Submit_Log( $scenario['logDir'], $files_facade ) );
	if ( null !== $scenario['openState'] ) {
		$pipeline->with_open_state( $scenario['openState'] );
	}
	return array(
		'result'    => $pipeline->process( $scenario['portalId'], $scenario['definition'], $scenario['values'], $scenario['files'] ),
		'fileStore' => null,
	);
}

/**
 * Removes this portal's prior mail captures so a run is hermetic.
 *
 * @param string       $artifact_dir Artifact root.
 * @param string       $portal_id    Portal id.
 * @param Portal_Files $files        Files facade.
 * @return void
 */
function harness_clear_mail( $artifact_dir, $portal_id, $files ) {
	$dir = $files->join( $artifact_dir, Portal_Mailer::ARTIFACT_DIR_NAME );
	if ( ! $files->is_dir( $dir ) ) {
		return;
	}
	foreach ( $files->list_names( $dir ) as $name ) {
		$path = $files->join( $dir, (string) $name );
		if ( ! $files->is_file( $path ) ) {
			continue;
		}
		$message = json_decode( $files->read_text( $path ), true );
		if ( is_array( $message ) && (string) ( $message['portalId'] ?? '' ) === (string) $portal_id ) {
			$files->remove( $path );
		}
	}
}
/**
 * Prints the JSON result (or the domain error) and returns the exit code.
 *
 * @param mixed               $result   Pipeline result.
 * @param array<string,mixed> $scenario Scenario.
 * @return int
 */
function write_result( $run, array $scenario ) {
	$result     = $run['result'];
	$file_store = $run['fileStore'];
	$files      = new Portal_Files();
	$view       = harness_log_view( $scenario['portalId'], $scenario['logDir'], $files );

	if ( is_wp_error( $result ) ) {
		$payload = array(
			'ok'      => false,
			'code'    => $result->get_error_code(),
			'message' => $result->get_error_message(),
			'data'    => $result->get_error_data(),
		);
		$payload = array_merge( $payload, $view );
		if ( $file_store instanceof Portal_Fake_File_Store ) {
			$payload['googleStore'] = $file_store->record();
		}
		fwrite( STDERR, json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
		return 1;
	}

	$result['artifactDir'] = $scenario['artifactDir'];
	if ( $file_store instanceof Portal_Fake_File_Store ) {
		$result['googleStore'] = $file_store->record();
	}
	$result = array_merge( $result, $view );
	echo json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
	return 0;
}

/**
 * Last-N operator log rows plus the public error HTML for the payload.
 *
 * @param string       $portal_id Portal id.
 * @param string       $log_dir   Log directory.
 * @param Portal_Files $files     Files facade.
 * @return array<string,mixed>
 */
function harness_log_view( $portal_id, $log_dir, $files ) {
	$log    = new Portal_Submit_Log( $log_dir, $files );
	$rows   = $log->last( $portal_id, 20 );
	$view   = array(
		'logRows'    => $rows,
		'adminRows'  => $rows,
		'adminHtml'  => $log->render_admin( $portal_id ),
		'publicHtml' => '',
		'lastErrors' => null,
		'logPath'    => $log->path_for( $portal_id ),
	);
	$errors = Portal_Submission_Pipeline::last_errors();
	if ( is_array( $errors ) ) {
		$view['lastErrors'] = $errors;
		$view['publicHtml'] = Portal_Submission_Pipeline::render_errors( $errors );
	}
	return $view;
}

/**
 * @param string $path Path.
 * @return bool
 */
function is_absolute_path( $path ) {
	if ( '' === $path ) {
		return false;
	}
	if ( '/' === $path[0] || '\\' === $path[0] ) {
		return true;
	}
	return (bool) preg_match( '/^[A-Za-z]:[\\\\\/]/', $path );
}

/**
 * @param array  $argv Argv.
 * @param string $name Flag name including leading dashes.
 * @return string|null
 */
function harness_flag_value( array $argv, $name ) {
	$prefix = $name . '=';
	foreach ( $argv as $arg ) {
		if ( 0 === strpos( (string) $arg, $prefix ) ) {
			return substr( (string) $arg, strlen( $prefix ) );
		}
	}
	return null;
}

/**
 * @param string|null $flag closed|preview|open.
 * @return array{preview:bool,open:bool}|null
 */
function harness_open_state( $flag ) {
	if ( ! is_string( $flag ) || '' === $flag ) {
		return null;
	}
	if ( 'preview' === $flag ) {
		return array(
			'preview' => true,
			'open'    => true,
		);
	}
	if ( 'closed' === $flag ) {
		return array(
			'preview' => false,
			'open'    => false,
		);
	}
	return array(
		'preview' => false,
		'open'    => true,
	);
}

/**
 * @param string|null $raw JSON array of header strings.
 * @return array
 */
function harness_decode_headers( $raw ) {
	if ( ! is_string( $raw ) || '' === $raw ) {
		return array();
	}
	$decoded = json_decode( $raw, true );
	if ( ! is_array( $decoded ) ) {
		return array();
	}
	return array_values( $decoded );
}
