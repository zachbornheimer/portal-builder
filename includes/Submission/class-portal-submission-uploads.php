<?php
/**
 * Upload normalization and staged-token handoff for one submission request.
 *
 * $_FILES and $_POST are request shapes; this owner translates them into the
 * field-id keyed file meta the submission use case consumes.
 *
 * @package DragonGate
 */

if ( ! class_exists( 'Portal_Submission_Uploads' ) ) {

	class Portal_Submission_Uploads {

		/**
		 * Map $_FILES entries onto field ids (strip sub_ prefix).
		 *
		 * @param array $files $_FILES.
		 * @return array<string,array>
		 */
		public static function normalize( array $files ) {
			$out = array();
			foreach ( $files as $name => $meta ) {
				if ( ! is_array( $meta ) ) {
					continue;
				}
				// Skip empty file inputs.
				if ( isset( $meta['error'] ) && defined( 'UPLOAD_ERR_NO_FILE' ) && (int) $meta['error'] === UPLOAD_ERR_NO_FILE ) {
					continue;
				}
				$field_id = (string) $name;
				if ( 0 === strpos( $field_id, Portal_Submission_Field_Rules::NAME_PREFIX ) ) {
					$field_id = substr( $field_id, strlen( Portal_Submission_Field_Rules::NAME_PREFIX ) );
				}
				$out[ $field_id ] = $meta;
			}
			return $out;
		}

		/**
		 * Prefer staged tokens from POST (sub_{field}_staged) over raw $_FILES.
		 *
		 * @param array                   $post    $_POST-like map.
		 * @param array                   $files   Normalized file meta.
		 * @param Portal_Staged_File|null $staging Injectable staging owner.
		 * @return array<string,array>
		 */
		public static function with_staged_tokens( array $post, array $files, $staging = null ) {
			if ( ! class_exists( 'Portal_Staged_File' ) ) {
				return $files;
			}
			$staging = $staging instanceof Portal_Staged_File ? $staging : new Portal_Staged_File();
			$prefix  = Portal_Submission_Field_Rules::NAME_PREFIX;
			$suffix  = '_staged';
			foreach ( $post as $key => $token ) {
				if ( ! is_string( $token ) || '' === $token ) {
					continue;
				}
				$key = (string) $key;
				if ( 0 !== strpos( $key, $prefix ) ) {
					continue;
				}
				$suffix_len = strlen( $suffix );
				if ( $suffix_len > strlen( $key ) || substr( $key, -$suffix_len ) !== $suffix ) {
					continue;
				}
				$field_id = substr( $key, strlen( $prefix ), -$suffix_len );
				if ( '' === $field_id ) {
					continue;
				}
				$meta = $staging->as_file_meta( $token );
				if ( is_array( $meta ) ) {
					$files[ $field_id ] = $meta;
				}
			}
			return $files;
		}

		/**
		 * Drop staged tokens after a successful submit.
		 *
		 * @param array                   $files   File meta.
		 * @param Portal_Staged_File|null $staging Staging owner.
		 * @return void
		 */
		public static function forget_staged_tokens( array $files, $staging = null ) {
			if ( ! class_exists( 'Portal_Staged_File' ) ) {
				return;
			}
			$staging = $staging instanceof Portal_Staged_File ? $staging : new Portal_Staged_File();
			foreach ( $files as $meta ) {
				if ( ! is_array( $meta ) || empty( $meta['staged_token'] ) ) {
					continue;
				}
				$staging->forget( (string) $meta['staged_token'] );
			}
		}

		/**
		 * Upload bytes from contents, path, or tmp_name.
		 *
		 * @param array        $meta  File meta.
		 * @param Portal_Files $files Filesystem facade.
		 * @return string|null Bytes or null on failure.
		 */
		public static function read_buffer( array $meta, $files ) {
			if ( isset( $meta['contents'] ) && is_string( $meta['contents'] ) ) {
				return $meta['contents'];
			}
			$path = null;
			if ( isset( $meta['path'] ) && is_string( $meta['path'] ) ) {
				$path = $meta['path'];
			} elseif ( isset( $meta['tmp_name'] ) && is_string( $meta['tmp_name'] ) ) {
				$path = $meta['tmp_name'];
			}
			if ( null === $path || ! $files->exists( $path ) ) {
				return null;
			}
			return $files->read_text( $path );
		}
	}
}
