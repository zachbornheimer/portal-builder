<?php
/**
 * Submission composition root: builds the request boundary with the adapters
 * the environment selects, and nothing else.
 *
 * @package DragonGate
 */

if ( ! class_exists( 'Portal_Submission_Composition' ) ) {

	class Portal_Submission_Composition {

		/**
		 * Build a submission pipeline wired to the given artifact directory (test mode).
		 *
		 * @param string            $artifact_dir Absolute artifact root.
		 * @param Portal_Files|null $files        Injectable FS.
		 * @param callable|null     $now_ms       Injectable clock for mail names.
		 * @return Portal_Submission_Pipeline
		 */
		public static function for_artifacts( $artifact_dir, $files = null, $now_ms = null ) {
			$files    = $files instanceof Portal_Files ? $files : new Portal_Files();
			$sheets   = new Portal_Sheet_Store( $artifact_dir, $files );
			$drive    = new Portal_Drive_Store( $artifact_dir, $files );
			$mailer   = new Portal_Mailer( $artifact_dir, $files, $now_ms );
			$pipeline = new Portal_Submission_Pipeline( $sheets, $drive, $mailer, $files );
			return self::attach_default_log( $pipeline, $files, $artifact_dir );
		}

		/**
		 * File adapters when test mode is on; Google adapters otherwise.
		 *
		 * @param array             $definition Validated definition.
		 * @param Portal_Files|null $files      Injectable FS.
		 * @param callable|null     $now_ms     Injectable clock.
		 * @param object|null       $file_store Injected FileStore (tests).
		 * @param array|object|null $open_state Injected open/preview probe.
		 * @return Portal_Submission_Pipeline
		 */
		public static function for_environment( array $definition, $files = null, $now_ms = null, $file_store = null, $open_state = null ) {
			if ( Portal_Test_Mode::is_enabled() ) {
				$pipeline = self::for_artifacts( Portal_Test_Mode::artifact_dir(), $files, $now_ms );
				if ( null !== $open_state ) {
					$pipeline->with_open_state( $open_state );
				}
				return $pipeline;
			}
			return self::for_live( $definition, $files, $now_ms, $file_store, $open_state );
		}

		/**
		 * Google Sheet/Drive ports; mail stays the file capture adapter.
		 *
		 * @param array             $definition Validated definition.
		 * @param Portal_Files|null $files      Injectable FS.
		 * @param callable|null     $now_ms     Injectable clock.
		 * @param object|null       $file_store Injected FileStore (tests).
		 * @param array|object|null $open_state Injected open/preview probe.
		 * @return Portal_Submission_Pipeline
		 */
		public static function for_live( array $definition, $files = null, $now_ms = null, $file_store = null, $open_state = null ) {
			$files = $files instanceof Portal_Files ? $files : new Portal_Files();
			if ( null === $file_store ) {
				$file_store = Portal_Google_Store::file_store_from_options();
			}
			$google   = new Portal_Google_Store( $file_store, $definition, $files );
			$mailer   = new Portal_Mailer( Portal_Test_Mode::artifact_dir(), $files, $now_ms );
			$pipeline = new Portal_Submission_Pipeline( $google, $google, $mailer, $files, $open_state );
			return self::attach_default_log( $pipeline, $files, null );
		}

		/**
		 * Attach the default JSONL log (artifact dg-logs or uploads/dg-logs).
		 *
		 * @param Portal_Submission_Pipeline $pipeline     Submission pipeline.
		 * @param Portal_Files               $files        FS facade.
		 * @param string|null                $artifact_dir Artifact root in test mode.
		 * @return Portal_Submission_Pipeline
		 */
		private static function attach_default_log( $pipeline, $files, $artifact_dir ) {
			if ( ! class_exists( 'Portal_Submit_Log' ) ) {
				return $pipeline;
			}
			if ( is_string( $artifact_dir ) && '' !== $artifact_dir ) {
				$log = new Portal_Submit_Log(
					$files->join( $artifact_dir, Portal_Submit_Log::DIR_NAME ),
					$files
				);
			} else {
				$log = Portal_Submit_Log::for_uploads( $files );
			}
			return $pipeline->with_log( $log );
		}
	}
}
