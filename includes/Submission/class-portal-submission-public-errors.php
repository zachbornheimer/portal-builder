<?php
/**
 * The public form's one human failure sentence, plus the technical detail kept
 * in the error log. Holds the last recorded error for re-render.
 *
 * @package DragonGate
 */

if ( ! class_exists( 'Portal_Submission_Public_Errors' ) ) {

	class Portal_Submission_Public_Errors {

		const COPY = 'Something went wrong while submitting your application. Please try again. If the problem continues, contact the host.';
		const CODE = 'submit';

		const NOT_CONFIGURED_COPY = 'This portal is not configured.';
		const NOT_CONFIGURED_CODE = 'definition';

		/** @var array|null Last public error list for re-render. */
		private static $last = null;

		/**
		 * Record a human public-form error; log the technical exception.
		 *
		 * @param Exception|string $exception Caught failure.
		 * @return void
		 */
		public static function record( $exception ) {
			$detail = $exception instanceof Exception ? $exception->getMessage() : (string) $exception;
			error_log( 'Portal Submission Error: ' . $detail );
			self::$last = array(
				array(
					'code'     => self::CODE,
					'field_id' => '',
					'message'  => self::COPY,
				),
			);
		}

		/**
		 * Record the public-form error for a portal with no definition.
		 *
		 * @return void
		 */
		public static function record_not_configured() {
			self::$last = array(
				array(
					'code'     => self::NOT_CONFIGURED_CODE,
					'field_id' => '',
					'message'  => self::NOT_CONFIGURED_COPY,
				),
			);
		}

		/**
		 * @return array|null
		 */
		public static function last() {
			return self::$last;
		}

		/**
		 * @return void
		 */
		public static function clear() {
			self::$last = null;
		}
	}
}
