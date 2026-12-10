<?php
/**
 * Definition-based submission request boundary: admits one request, builds
 * the use case input, and keeps the public form's last outcome.
 *
 * Rendering, upload parsing, adapter selection and the effectful submit are
 * owned by Portal_Submission_Presenter, Portal_Submission_Uploads,
 * Portal_Submission_Composition and Portal_Submission_Service.
 *
 * @package DragonGate
 */

foreach ( array(
	'class-portal-submission-public-errors.php',
	'class-portal-submission-presenter.php',
	'class-portal-submission-uploads.php',
	'class-portal-submission-service.php',
	'class-portal-submission-composition.php',
) as $portal_submission_sibling ) {
	$portal_submission_path = __DIR__ . '/' . $portal_submission_sibling;
	if ( is_readable( $portal_submission_path ) ) {
		require_once $portal_submission_path;
	}
}

if ( ! class_exists( 'Portal_Submission_Pipeline' ) ) {

	class Portal_Submission_Pipeline {

		/** Single-step definition form nonce (Phase 3). */
		const NONCE_ACTION = 'dg_definition_submit';
		const NONCE_FIELD  = 'dg_definition_submit';

		/** @var array|null Last success payload for re-render. */
		private static $last_success = null;

		/** @var Portal_Submission_Service */
		private $service;

		/** @var array|object|null Injected open/preview probe. */
		private $open_state;

		/**
		 * @param object            $sheets     Sheet port (append_row).
		 * @param object            $drive      Drive port (store_file).
		 * @param Portal_Mailer     $mailer     Mailer.
		 * @param Portal_Files|null $files      Filesystem for reading upload paths.
		 * @param array|object|null $open_state Injected open/preview probe.
		 * @param object|null       $transport  Injected anonymize transport.
		 */
		public function __construct( $sheets, $drive, Portal_Mailer $mailer, $files = null, $open_state = null, $transport = null ) {
			$this->service    = new Portal_Submission_Service( $sheets, $drive, $mailer, $files, $transport );
			$this->open_state = $open_state;
		}

		/**
		 * @param array|object|null $open_state Injected open/preview probe.
		 * @return self
		 */
		public function with_open_state( $open_state ) {
			$this->open_state = $open_state;
			return $this;
		}

		/**
		 * @param object|null $transport Injected anonymize transport.
		 * @return self
		 */
		public function with_transport( $transport ) {
			$this->service->with_transport( $transport );
			return $this;
		}

		/**
		 * @param Portal_Submit_Log|null $log Operator dest log.
		 * @return self
		 */
		public function with_log( $log ) {
			$this->service->with_log( $log );
			return $this;
		}

		/**
		 * Admit one submission request and execute it.
		 *
		 * @param string|int          $portal_id  Portal id (opaque; used in artifact paths).
		 * @param array               $definition Validated definition document.
		 * @param array<string,mixed> $values     Form values (sub_* keys).
		 * @param array<string,mixed> $files      Map fieldId => { name, contents|path }.
		 * @return array|WP_Error Result payload on success.
		 */
		public function process( $portal_id, array $definition, array $values, array $files = array() ) {
			$portal_id = (string) $portal_id;
			$site      = class_exists( 'Portal_Site_Defaults' )
				? Portal_Site_Defaults::read_site()
				: array();
			$validated = Portal_Submission_Validator::validate( $definition, $values, $files, $site );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			if ( class_exists( 'Portal_Spam_Gate' ) ) {
				$captcha = Portal_Spam_Gate::admit( $definition, $values, null, $portal_id );
				if ( is_wp_error( $captcha ) ) {
					return $captcha;
				}
			}

			$blocked = self::admission_error( $portal_id, $this->open_state );
			if ( is_wp_error( $blocked ) ) {
				return $blocked;
			}

			return $this->service->submit(
				array(
					'portalId'         => $portal_id,
					'definition'       => $definition,
					'validated'        => $validated,
					'submissionId'     => self::resolve_submission_id( $values ),
					'notificationDate' => self::notification_date( $portal_id ),
				)
			);
		}

		/**
		 * @return array|null
		 */
		public static function last_errors() {
			return Portal_Submission_Public_Errors::last();
		}

		/**
		 * @return array|null
		 */
		public static function last_success() {
			return self::$last_success;
		}

		/**
		 * Record a human public-form error; log the technical exception.
		 *
		 * @param Exception|string $exception Caught failure.
		 * @return void
		 */
		public static function record_public_failure( $exception ) {
			Portal_Submission_Public_Errors::record( $exception );
		}

		/**
		 * Record the public-form error for a portal with no definition.
		 *
		 * @return void
		 */
		public static function record_not_configured() {
			Portal_Submission_Public_Errors::record_not_configured();
		}

		/**
		 * Flip the public form onto the existing tokenized error surface.
		 *
		 * @return void
		 */
		public static function mark_public_errors() {
			if ( ! defined( 'DG_DEFINITION_SUBMIT_ERRORS' ) ) {
				define( 'DG_DEFINITION_SUBMIT_ERRORS', true );
			}
		}

		/**
		 * Attach the success surface only when the submission completed.
		 *
		 * @param bool   $completed         Whether processing finished.
		 * @param string $receipt_link      Receipt URL.
		 * @param string $notification_date Human-readable date.
		 * @return string 'success' or 'error'
		 */
		public static function finish_public_submit( $completed, $receipt_link = '', $notification_date = '' ) {
			if ( ! $completed ) {
				return 'error';
			}
			if ( ! defined( 'DG_RECEIPT_LINK' ) ) {
				define( 'DG_RECEIPT_LINK', (string) $receipt_link );
			}
			if ( ! defined( 'DG_APPLICATION_NOTIFICATION_DATE' ) ) {
				define( 'DG_APPLICATION_NOTIFICATION_DATE', (string) $notification_date );
			}
			if ( function_exists( 'add_filter' ) ) {
				add_filter( 'the_content', 'dg_post_submitted_content_filter', 10, 1 );
			}
			return 'success';
		}

		/**
		 * @param array $result Pipeline result.
		 * @return string
		 */
		public static function render_success( array $result ) {
			return Portal_Submission_Presenter::success( $result );
		}

		/**
		 * @param array $errors Error list.
		 * @return string
		 */
		public static function render_errors( array $errors ) {
			return Portal_Submission_Presenter::failure( $errors );
		}

		/**
		 * Process a definition single-step form POST (values + $_FILES).
		 *
		 * @param int                 $portal_id Portal post ID.
		 * @param array<string,mixed> $post      $_POST-like map.
		 * @param array<string,mixed> $files     $_FILES-like map.
		 * @return array{ok:bool,errors?:array,result?:array}
		 */
		public static function process_request( $portal_id, array $post, array $files ) {
			Portal_Submission_Public_Errors::clear();
			self::$last_success = null;

			$portal_id  = (int) $portal_id;
			$definition = Portal_Definition::load_for_post( $portal_id );
			if ( null === $definition ) {
				self::record_not_configured();
				return array(
					'ok'     => false,
					'errors' => self::last_errors(),
				);
			}

			$file_meta = Portal_Submission_Uploads::normalize( $files );
			$file_meta = Portal_Submission_Uploads::with_staged_tokens( $post, $file_meta );
			$pipeline  = Portal_Submission_Composition::for_environment( $definition );
			$result    = $pipeline->process( $portal_id, $definition, $post, $file_meta );

			if ( is_wp_error( $result ) ) {
				return array(
					'ok'     => false,
					'errors' => self::errors_from_wp_error( $result ),
				);
			}

			Portal_Submission_Uploads::forget_staged_tokens( $file_meta );

			if ( empty( $result['receipt_url'] ) && class_exists( 'Portal_Receipt' ) ) {
				$app_id = isset( $result['row']['applicationId'] ) ? (string) $result['row']['applicationId'] : '';
				if ( '' !== $app_id ) {
					$result['receipt_url'] = Portal_Receipt::url( $portal_id, $app_id );
				}
			}
			self::$last_success = $result;
			return array(
				'ok'     => true,
				'result' => $result,
			);
		}

		/**
		 * Process a portal post when a definition is present (WP runtime helper).
		 *
		 * Loads `_portal_definition` and runs the pipeline with file or Google
		 * adapters selected from test mode.
		 *
		 * @param int                 $post_id Portal post ID.
		 * @param array<string,mixed> $values  Form values (sub_* keys).
		 * @param array<string,mixed> $files   Map fieldId => file meta.
		 * @param array               $options Optional file_store / open_state.
		 * @return array|WP_Error
		 */
		public static function process_for_post( $post_id, array $values, array $files = array(), array $options = array() ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 ) {
				return new WP_Error( 'dg_submission_portal', 'Invalid portal id.' );
			}
			if ( ! class_exists( 'Portal_Definition' ) ) {
				return new WP_Error( 'dg_submission_definition', 'Definition module not loaded.' );
			}
			$definition = Portal_Definition::load_for_post( $post_id );
			if ( null === $definition ) {
				return new WP_Error( 'dg_submission_no_definition', 'Portal has no valid definition.' );
			}
			if ( class_exists( 'Portal_Access' ) ) {
				$access             = isset( $definition['access'] ) && is_array( $definition['access'] )
					? $definition['access']
					: array();
				$definition_options = isset( $definition['options'] ) && is_array( $definition['options'] )
					? $definition['options']
					: array();
				$decision           = Portal_Access::decide( $access, $definition_options, Portal_Access::current_applicant() );
				if ( empty( $decision['allowed'] ) ) {
					return new WP_Error(
						'dg_submission_forbidden',
						Portal_Access::message_for( $access, isset( $decision['reason'] ) ? $decision['reason'] : 'profile' )
					);
				}
			}
			$file_store = isset( $options['file_store'] ) ? $options['file_store'] : null;
			$open_state = isset( $options['open_state'] ) ? $options['open_state'] : null;
			$pipeline   = Portal_Submission_Composition::for_environment( $definition, null, null, $file_store, $open_state );
			if ( isset( $options['log'] ) && class_exists( 'Portal_Submit_Log' ) && $options['log'] instanceof Portal_Submit_Log ) {
				$pipeline->with_log( $options['log'] );
			}
			return $pipeline->process( $post_id, $definition, $values, $files );
		}

		/**
		 * Reject preview / closed before the first write. Skip when WP is absent
		 * and no open-state was injected (CLI harness).
		 *
		 * @param string|int        $portal_id  Portal id.
		 * @param array|object|null $open_state Injected open/preview probe.
		 * @return WP_Error|null
		 */
		private static function admission_error( $portal_id, $open_state ) {
			$view_as = class_exists( 'Portal_View_As' ) && Portal_View_As::is_active( $portal_id );
			if ( is_array( $open_state ) ) {
				return Portal_Submit_Admission::decide(
					! empty( $open_state['preview'] ),
					! empty( $open_state['open'] ),
					$view_as
				);
			}
			if ( is_object( $open_state ) ) {
				$preview = method_exists( $open_state, 'is_preview_request' )
					? (bool) $open_state->is_preview_request( $portal_id )
					: false;
				$open    = method_exists( $open_state, 'is_open' )
					? (bool) $open_state->is_open( $portal_id )
					: true;
				return Portal_Submit_Admission::decide( $preview, $open, $view_as );
			}
			if ( ! function_exists( 'get_post' ) || ! class_exists( 'Portal_Open_State' ) ) {
				return $view_as
					? Portal_Submit_Admission::decide( false, true, true )
					: null;
			}
			$id = (int) $portal_id;
			if ( $id <= 0 ) {
				return null;
			}
			return Portal_Submit_Admission::decide(
				Portal_Open_State::is_preview_request( $id ),
				Portal_Open_State::is_open( $id ),
				$view_as
			);
		}

		/**
		 * Reuse a file-handler app id when the request already has one.
		 *
		 * @param array $values Form values.
		 * @return string
		 */
		private static function resolve_submission_id( array $values ) {
			foreach ( array( 'APPID', 'appId', 'app_id' ) as $key ) {
				if ( ! empty( $values[ $key ] ) && is_scalar( $values[ $key ] ) ) {
					return (string) $values[ $key ];
				}
			}
			return uniqid( 'dg_', true );
		}

		/**
		 * Human notification clause from portal meta.
		 *
		 * @param string|int $portal_id Portal id.
		 * @return string
		 */
		private static function notification_date( $portal_id ) {
			if ( ! class_exists( 'Portal_Notification_When' ) ) {
				return '';
			}
			return Portal_Notification_When::phrase( $portal_id );
		}

		/**
		 * Map a pipeline WP_Error onto the public error list.
		 *
		 * @param WP_Error $err Error.
		 * @return array<int,array{code:string,field_id:string,message:string}>
		 */
		private static function errors_from_wp_error( $err ) {
			$errors = array();
			$data   = $err->get_error_data();
			if ( is_array( $data ) && isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
				foreach ( $data['fields'] as $field_id => $message ) {
					$code = 'required';
					$msg  = (string) $message;
					if ( false !== stripos( $msg, 'valid PDF' ) || false !== stripos( $msg, 'valid MP3' ) || false !== stripos( $msg, 'must be a valid' ) ) {
						$code = 'mime';
					}
					$errors[] = array(
						'code'     => $code,
						'field_id' => (string) $field_id,
						'message'  => $msg,
					);
				}
			}
			if ( empty( $errors ) ) {
				$errors[] = array(
					'code'     => $err->get_error_code(),
					'field_id' => '',
					'message'  => $err->get_error_message(),
				);
			}
			return $errors;
		}
	}
}
