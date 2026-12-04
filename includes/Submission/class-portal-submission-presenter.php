<?php
/**
 * Public submit surfaces: the success receipt block and the failure list.
 *
 * Escaping and markup live here; the request boundary owns when to render.
 *
 * @package DragonGate
 */

if ( ! class_exists( 'Portal_Submission_Presenter' ) ) {

	class Portal_Submission_Presenter {

		const SUCCESS_EYEBROW   = 'Submitted';
		const SUCCESS_HEADING   = 'Your packet is in.';
		const SUCCESS_BODY      = 'A receipt is on its way. Keep the application ID for your records.';
		const RECEIPT_LINK_TEXT = 'View your receipt';

		/**
		 * Success block for a submitted packet.
		 *
		 * @param array $result Pipeline result.
		 * @return string
		 */
		public static function success( array $result ) {
			$url    = isset( $result['receipt_url'] ) ? (string) $result['receipt_url'] : '#';
			$app_id = self::application_id( $result );

			return sprintf(
				'<div class="dg-submit-success" data-dg-submit-status="success" data-dg-app-id="%1$s"><p class="dg-public-eyebrow">%2$s</p><h2>%3$s</h2><p>%4$s</p><p class="dg-app-id">%5$s</p><p><a class="dg-public-submit" href="%6$s" data-dg-receipt-link>%7$s</a></p></div>',
				esc_attr( $app_id ),
				esc_html( self::SUCCESS_EYEBROW ),
				esc_html( self::SUCCESS_HEADING ),
				esc_html( self::SUCCESS_BODY ),
				esc_html( $app_id ),
				esc_url( $url ),
				esc_html( self::RECEIPT_LINK_TEXT )
			);
		}

		/**
		 * Failure block for the public form.
		 *
		 * @param array $errors Error list.
		 * @return string
		 */
		public static function failure( array $errors ) {
			$items = '';
			foreach ( $errors as $err ) {
				$code     = isset( $err['code'] ) ? (string) $err['code'] : '';
				$field_id = isset( $err['field_id'] ) ? (string) $err['field_id'] : '';
				$message  = isset( $err['message'] ) ? (string) $err['message'] : 'Submission error.';
				$items   .= sprintf(
					'<li data-dg-error-code="%1$s" data-dg-field-id="%2$s">%3$s</li>',
					esc_attr( $code ),
					esc_attr( $field_id ),
					esc_html( $message )
				);
			}
			return sprintf(
				'<div class="dg-submit-errors" data-dg-submit-status="error" role="alert"><ul>%s</ul></div>',
				$items
			);
		}

		/**
		 * Real submission id from the pipeline result — never the portal post id.
		 *
		 * @param array $result Pipeline result.
		 * @return string
		 */
		private static function application_id( array $result ) {
			if ( ! empty( $result['row']['applicationId'] ) ) {
				return (string) $result['row']['applicationId'];
			}
			return isset( $result['applicationId'] ) ? (string) $result['applicationId'] : '';
		}
	}
}
