<?php
/**
 * The submission use case: validate one definition submit, store its files and
 * sheet row, issue its receipt, mail it, and report the outcome.
 *
 * Ports are injected; presentation, request parsing, and adapter selection are
 * owned elsewhere.
 *
 * @package DragonGate
 */

if ( ! class_exists( 'Portal_Anonymize_Decision' ) ) {
	$decision = __DIR__ . '/class-portal-anonymize-decision.php';
	if ( is_readable( $decision ) ) {
		require_once $decision;
	}
}

if ( ! class_exists( 'Portal_Notification_When' ) ) {
	$when = __DIR__ . '/class-portal-notification-when.php';
	if ( is_readable( $when ) ) {
		require_once $when;
	}
}

if ( ! class_exists( 'Portal_Submission_Service' ) ) {

	class Portal_Submission_Service {

		const STATUS_SYNCED        = 'synced';
		const DATE_RECEIVED_FORMAT = 'M d, Y';

		/** @var object Sheet port (append_row). */
		private $sheets;

		/** @var object Drive port (store_file). */
		private $drive;

		/** @var Portal_Mailer */
		private $mailer;

		/** @var Portal_Files */
		private $files;

		/** @var object|null Transport with send(array $request). */

		/** @var object|null Transport with send(array $request). */
		private $transport;

		/** @var Portal_Submit_Log|null Operator dest log. */
		private $log;

		/**
		 * @param object            $sheets     Sheet port (append_row).
		 * @param object            $drive      Drive port (store_file).
		 * @param Portal_Mailer     $mailer     Mailer.
		 * @param Portal_Files|null $files      Filesystem for reading upload paths.
		 * @param Portal_Files|null $files      Filesystem for reading upload paths.
		 * @param object|null       $transport  Injected anonymize transport.
		 * @param object|null       $transport  Injected anonymize transport.
		 */
		public function __construct( $sheets, $drive, Portal_Mailer $mailer, $files = null, $transport = null ) {
			$this->sheets    = $sheets;
			$this->drive     = $drive;
			$this->mailer    = $mailer;
			$this->files     = $files instanceof Portal_Files ? $files : new Portal_Files();
			$this->transport = $transport;
		}

		/**
		 * @param object|null $transport Injected anonymize transport.
		 * @return self
		 */
		public function with_transport( $transport ) {
			$this->transport = $transport;
			return $this;
		}

		/**
		 * @param Portal_Submit_Log|null $log Operator dest log.
		 * @return self
		 */
		public function with_log( $log ) {
			$this->log = $log instanceof Portal_Submit_Log ? $log : null;
			return $this;
		}

		/**
		 * Execute one admitted submission and return its receipt facts.
		 *
		 * @param array<string,mixed> $input Validated input from the request boundary.
		 * @return array|WP_Error Result payload on success.
		 */
		public function submit( array $input ) {
			$portal_id         = (string) $input['portalId'];
			$definition        = $input['definition'];
			$validated         = $input['validated'];
			$submission_id     = (string) $input['submissionId'];
			$notification_date = (string) $input['notificationDate'];

			if ( is_object( $this->drive ) && method_exists( $this->drive, 'set_submission_id' ) ) {
				$this->drive->set_submission_id( $submission_id );
			}
			if ( is_object( $this->sheets ) && method_exists( $this->sheets, 'set_submission_id' ) ) {
				$this->sheets->set_submission_id( $submission_id );
			}

			$dests = class_exists( 'Portal_Submit_Log' )
				? Portal_Submit_Log::empty_dests()
				: array(
					'sheet'     => 'skip',
					'drive'     => 'skip',
					'anonymize' => 'skip',
					'mail'      => 'skip',
				);
			$to    = self::applicant_email( $validated );
			$email = $to ? $to : '';
			$test  = self::is_test( $definition );

			try {
				$stored = $this->store_uploads( $portal_id, $definition, $validated, $submission_id, $dests, $email );
			} catch ( Exception $e ) {
				$dests['drive'] = 'fail';
				return $this->fail_after_dests( $portal_id, $submission_id, $dests, 'drive_fail', $e, $email, $test );
			}
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
			$drive_paths = $stored['drivePaths'];
			$file_meta   = $stored['fileMeta'];

			$row                  = $this->build_sheet_row( $portal_id, $definition, $validated, $drive_paths );
			$row['applicationId'] = $submission_id;
			if ( is_object( $this->drive ) && method_exists( $this->drive, 'ensure_application_folder' ) ) {
				$this->drive->ensure_application_folder( $portal_id );
			}
			if ( is_object( $this->drive ) && method_exists( $this->drive, 'folder_url' ) ) {
				$folder_url = (string) $this->drive->folder_url();
				if ( '' !== $folder_url ) {
					$row['files'] = $folder_url;
				}
			}

			$receipt_url = '';
			try {
				$sheet = $this->append_sheet( $portal_id, $submission_id, $row, $email, $receipt_url, $notification_date );
			} catch ( Exception $e ) {
				$dests['sheet'] = 'fail';
				return $this->fail_after_dests( $portal_id, $submission_id, $dests, 'sheet_fail', $e, $email, $test );
			}
			$dests['sheet'] = 'ok';

			try {
				$mail_path          = $this->send_receipt_mail( $to, $portal_id, $sheet['title'], $sheet['tokens'], $validated['values'], $file_meta );
				$operator_mail_path = $this->send_operator_mail( $portal_id, $sheet['title'], $sheet['tokens'] );
				$dests['mail']      = ( '' !== $mail_path || '' !== $operator_mail_path ) ? 'ok' : 'fail';
			} catch ( Exception $e ) {
				$dests['mail'] = 'fail';
				return $this->fail_after_dests( $portal_id, $submission_id, $dests, 'mail_fail', $e, $email, $test );
			}

			$this->write_operator_log( $portal_id, $submission_id, $dests, 'ok', $email, $test );
			$this->write_packet( $portal_id, $submission_id, $email, $dests );

			return array(
				'ok'               => true,
				'status'           => self::STATUS_SYNCED,
				'portalId'         => $portal_id,
				'test'             => $test,
				'sheetPath'        => $sheet['sheetPath'],
				'drivePaths'       => $drive_paths,
				'mailPath'         => $mail_path,
				'operatorMailPath' => $operator_mail_path,
				'receipt_url'      => $receipt_url,
				'row'              => $row,
				'values'           => $validated['values'],
				'files'            => $file_meta,
				'applicant'        => $validated['applicant'],
			);
		}

		/**
		 * Store every validated upload, anonymized as its decision allows.
		 *
		 * @param string               $portal_id     Portal id.
		 * @param array                $definition    Definition.
		 * @param array                $validated     Validator output.
		 * @param string               $submission_id Application id.
		 * @param array<string,string> $dests         Dest results, updated in place.
		 * @param string               $email         Applicant email.
		 * @return array{drivePaths:array<string,string>,fileMeta:array<string,array>}|WP_Error
		 */
		private function store_uploads( $portal_id, array $definition, array $validated, $submission_id, array &$dests, $email ) {
			$drive_paths = array();
			$file_meta   = array();
			foreach ( $validated['files'] as $field_id => $meta ) {
				$buffer   = Portal_Submission_Uploads::read_buffer( $meta, $this->files );
				$filename = isset( $meta['name'] ) ? (string) $meta['name'] : ( $field_id . '.bin' );
				if ( class_exists( 'Portal_Staged_File' ) ) {
					$field    = Portal_Staged_File::find_field( $definition, (string) $field_id );
					$suffix   = is_array( $field ) && isset( $field['fileSuffix'] ) ? (string) $field['fileSuffix'] : '';
					$filename = Portal_Staged_File::numbered_dest_name(
						$filename,
						$suffix,
						$definition,
						(string) $field_id
					);
				}
				if ( null === $buffer ) {
					return new WP_Error(
						'dg_submission_file_read',
						sprintf( 'Could not read upload for field "%s".', $field_id )
					);
				}
				$decision           = $this->anonymize_judge_bytes( $definition, $buffer, $filename, $meta );
				$dests['anonymize'] = $decision->dest;
				if ( $decision->blocks_store() ) {
					return $this->fail_anonymize( $portal_id, $submission_id, $dests, $decision, $email );
				}
				$buffer                   = $decision->bytes;
				$path                     = $this->drive->store_file( $portal_id, $field_id, $buffer, $filename );
				$drive_paths[ $field_id ] = $path;
				$file_meta[ $field_id ]   = array(
					'fieldId'  => $field_id,
					'filename' => $filename,
					'path'     => $path,
					'bytes'    => strlen( $buffer ),
				);
			}
			if ( ! empty( $validated['files'] ) ) {
				$dests['drive'] = 'ok';
			}
			return array(
				'drivePaths' => $drive_paths,
				'fileMeta'   => $file_meta,
			);
		}

		/**
		 * Issue the receipt and publish its row to the Sheet.
		 *
		 * @param string $portal_id   Portal id.
		 * @param string $submission_id Application id.
		 * @param array  $row         Sheet row, updated in place with receipt fields.
		 * @param string $email       Applicant email.
		 * @param string $receipt_url Receipt URL, set here.
		 * @return array{sheetPath:string,title:string,tokens:array<string,string>}
		 */
		private function append_sheet( $portal_id, $submission_id, array &$row, $email, &$receipt_url, $notification_date ) {
			$title         = isset( $row['portalTitle'] ) ? (string) $row['portalTitle'] : 'Portal';
			$applicant     = isset( $row['sub_name'] ) ? (string) $row['sub_name'] : '';
			$date_received = gmdate( self::DATE_RECEIVED_FORMAT );
			$selection     = isset( $row['selection_path'] ) ? (string) $row['selection_path'] : '';
			$receipt_url   = class_exists( 'Portal_Receipt' )
				? Portal_Receipt::url( $portal_id, $submission_id )
				: '';

			$row['receiptUrl']   = $receipt_url;
			$row['email']        = $email;
			$row['dateReceived'] = $date_received;

			if ( class_exists( 'Portal_Receipt' ) ) {
				Portal_Receipt::store(
					$submission_id,
					array(
						'applicationId' => $submission_id,
						'portalId'      => $portal_id,
						'portalTitle'   => $title,
						'applicantName' => $applicant,
						'email'         => $row['email'],
						'receiptUrl'    => $receipt_url,
						'selection'     => $selection,
						'submittedAt'   => $date_received,
						'dateReceived'  => $date_received,
					)
				);
				$receipt_url       = Portal_Receipt::url( $portal_id, $submission_id );
				$row['receiptUrl'] = $receipt_url;
			}

			$sheet_path = $this->sheets->append_row( $portal_id, $row );

			return array(
				'sheetPath' => $sheet_path,
				'title'     => $title,
				'tokens'    => array(
					'application_id'    => $submission_id,
					'applicant_name'    => $applicant,
					'applicant_email'   => $email,
					'portal_title'      => $title,
					'receipt_url'       => $receipt_url,
					'selection'         => $selection,
					'submitted_at'      => $date_received,
					'notification_date' => $notification_date,
				),
			);
		}

		/**
		 * @param array $definition Validated definition.
		 * @return bool
		 */
		private static function is_test( array $definition ) {
			return class_exists( 'Portal_Definition' ) && Portal_Definition::test_mode_on( $definition );
		}

		/**
		 * Flatten validated data into a sheet row (field ids as keys).
		 *
		 * @param string               $portal_id    Portal id.
		 * @param array                $definition   Definition.
		 * @param array                $validated    Validator output.
		 * @param array<string,string> $drive_paths Field id => stored path.
		 * @return array<string,mixed>
		 */
		private function build_sheet_row( $portal_id, array $definition, array $validated, array $drive_paths ) {
			$row = array(
				'portalId'  => $portal_id,
				'createdAt' => gmdate( 'c' ),
				'status'    => self::STATUS_SYNCED,
			);

			foreach ( $validated['applicant'] as $key => $val ) {
				$row[ $key ] = $val;
			}

			foreach ( $validated['values'] as $field_id => $val ) {
				if ( is_array( $val ) ) {
					// Applicant pack already expanded via applicant keys.
					continue;
				}
				$row[ $field_id ] = $val;
				// Compatibility alias for migration (PORTAL-MODEL §5).
				$row[ Portal_Submission_Field_Rules::NAME_PREFIX . $field_id ] = $val;
			}

			foreach ( $drive_paths as $field_id => $path ) {
				$row[ $field_id . '_path' ] = $path;
				$row[ $field_id . '_link' ] = $path;
			}

			foreach ( Portal_Submission_Selections::columns( $definition, $validated['values'] ) as $key => $val ) {
				$row[ $key ] = $val;
			}

			if ( isset( $definition['title'] ) ) {
				$row['portalTitle'] = (string) $definition['title'];
			}

			return $row;
		}

		/**
		/**
		 * Strip identity from judge-facing bytes. Decision says whether to store.
		 *
		 * @param array  $definition Definition document.
		 * @param string $buffer     Original upload bytes.
		 * @param string $filename   Original filename.
		 * @param array  $meta       File meta.
		 * @return Portal_Anonymize_Decision
		 */
		private function anonymize_judge_bytes( array $definition, $buffer, $filename, array $meta ) {
			if ( ! empty( $meta['already_anonymized'] ) ) {
				return Portal_Anonymize_Decision::replace( $buffer );
			}
			if ( ! empty( $meta['staged'] ) ) {
				return Portal_Anonymize_Decision::skip( $buffer );
			}
			$options = class_exists( 'Portal_Site_Defaults' )
				? Portal_Site_Defaults::resolve_for_site( $definition )
				: ( isset( $definition['options'] ) && is_array( $definition['options'] )
					? $definition['options']
					: array() );
			if ( ! class_exists( 'Portal_Anonymizer' ) ) {
				if ( empty( $options['anonymize'] ) ) {
					return Portal_Anonymize_Decision::skip( $buffer );
				}
				if ( ! empty( $options['anonymizeFailClosed'] ) ) {
					return Portal_Anonymize_Decision::refuse( Portal_Anonymize_Decision::MSG_UNUSABLE );
				}
				return Portal_Anonymize_Decision::keep( $buffer );
			}
			$owner = new Portal_Anonymizer( $options, $this->transport );
			return $owner->decide( $buffer, $filename, isset( $meta['type'] ) ? (string) $meta['type'] : null );
		}

		/**
		 * Missing config is a validation error; fail-closed refuse is a dest failure.
		 *
		 * @param string                    $portal_id  Portal id.
		 * @param string                    $app_id     Application id.
		 * @param array<string,string>      $dests      Dest results.
		 * @param Portal_Anonymize_Decision $decision   Anonymize decision.
		 * @param string                    $email      Applicant email.
		 * @return WP_Error
		 */
		private function fail_anonymize( $portal_id, $app_id, array $dests, $decision, $email ) {
			$code = '' !== $decision->code ? $decision->code : Portal_Anonymize_Decision::CODE_REFUSED;
			$this->write_operator_log( $portal_id, $app_id, $dests, $code, $email );
			if ( Portal_Anonymize_Decision::ACTION_BLOCK === $decision->action ) {
				return new WP_Error( 'dg_submission_invalid', $decision->message );
			}
			Portal_Submission_Public_Errors::record( new Exception( $decision->message ) );
			return new WP_Error( 'dg_submission_dest', Portal_Submission_Public_Errors::COPY );
		}

		/**
		 * Fail-open receipt mail. Sheet/drive already written.
		 *
		 * @param string|null          $to       Recipient.
		 * @param string               $portal_id Portal id.
		 * @param string               $title    Portal title.
		 * @param array<string,string> $tokens  Closed token set.
		 * @param array                $values   Validated values.
		 * @param array                $files    File meta.
		 * @return string Capture path.
		 */
		private function send_receipt_mail( $to, $portal_id, $title, array $tokens, array $values, array $files ) {
			$message = array(
				'to'       => $to ? $to : Portal_Mailer::UNKNOWN_RECIPIENT,
				'portalId' => $portal_id,
				'title'    => $title,
				'tokens'   => $tokens,
				'values'   => $values,
				'files'    => $files,
			);
			return $this->mailer->deliver_or_capture( $message, false );
		}

		/**
		 * Fail-open operator notify after dest writes.
		 *
		 * @param string               $portal_id Portal id.
		 * @param string               $title     Portal title.
		 * @param array<string,string> $tokens    Closed token set.
		 * @return string Capture path or empty.
		 */
		private function send_operator_mail( $portal_id, $title, array $tokens ) {
			$message = array(
				'to'       => Portal_Mailer::operator_recipient(),
				'kind'     => Portal_Mailer::KIND_OPERATOR,
				'portalId' => $portal_id,
				'title'    => $title,
				'tokens'   => $tokens,
			);
			return $this->mailer->deliver_or_capture( $message, true );
		}

		/**
		 * Applicant email from the pack, or any email-named field.
		 *
		 * @param array $validated Validator output.
		 * @return string|null
		 */
		private static function applicant_email( array $validated ) {
			if ( ! empty( $validated['applicant']['sub_email'] ) && is_string( $validated['applicant']['sub_email'] ) ) {
				return $validated['applicant']['sub_email'];
			}
			foreach ( $validated['values'] as $fid => $val ) {
				if ( is_string( $val ) && false !== strpos( $fid, 'email' ) ) {
					return $val;
				}
			}
			return null;
		}

		/**
		 * @return Portal_Submit_Log|null
		 */
		private function submit_log() {
			if ( $this->log instanceof Portal_Submit_Log ) {
				return $this->log;
			}
			if ( ! class_exists( 'Portal_Submit_Log' ) ) {
				return null;
			}
			$this->log = Portal_Submit_Log::for_uploads( $this->files );
			return $this->log;
		}

		/**
		 * @param string               $portal_id Portal id.
		 * @param string               $app_id    Application id.
		 * @param array<string,string> $dests     Dest results.
		 * @param string               $code      Error code.
		 * @param string               $email     Applicant email (hashed only).
		 * @param bool                 $test      Per-portal testMode submit.
		 * @return void
		 */
		private function write_operator_log( $portal_id, $app_id, array $dests, $code, $email, $test = false ) {
			$log = $this->submit_log();
			if ( null === $log ) {
				return;
			}
			$log->record( $portal_id, $app_id, $dests, $code, $email, $test );
		}

		/**
		 * Persist a packet so staff and the applicant can find this submit later.
		 *
		 * @param string               $portal_id Portal id.
		 * @param string               $app_id    Application id.
		 * @param string               $email     Applicant email.
		 * @param array<string,string> $dests     Dest results.
		 * @return void
		 */
		private function write_packet( $portal_id, $app_id, $email, array $dests ) {
			if ( ! class_exists( 'Portal_Packet_Store' ) ) {
				return;
			}
			$hash  = class_exists( 'Portal_Submit_Log' )
				? Portal_Submit_Log::hash_email( $email )
				: '';
			$store = Portal_Packet_Store::for_uploads( $this->files );
			$store->record(
				$portal_id,
				array(
					'applicationId' => (string) $app_id,
					'portalId'      => (string) $portal_id,
					'emailHash'     => $hash,
					'dests'         => $dests,
					'status'        => class_exists( 'Portal_Packet_Policy' )
						? Portal_Packet_Policy::STATUS_CURRENT
						: 'current',
				)
			);
		}

		/**
		 * Record dest outcomes, keep one human sentence on the public form.
		 *
		 * @param string               $portal_id  Portal id.
		 * @param string               $app_id     Application id.
		 * @param array<string,string> $dests      Dest results.
		 * @param string               $code       Error code.
		 * @param Exception            $exception  Dest failure.
		 * @param string               $email      Applicant email.
		 * @param bool                 $test       Per-portal testMode submit.
		 * @return WP_Error
		 */
		private function fail_after_dests( $portal_id, $app_id, array $dests, $code, $exception, $email, $test = false ) {
			$this->write_operator_log( $portal_id, $app_id, $dests, $code, $email, $test );
			Portal_Submission_Public_Errors::record( $exception );
			return new WP_Error( 'dg_submission_dest', Portal_Submission_Public_Errors::COPY );
		}
	}
}
