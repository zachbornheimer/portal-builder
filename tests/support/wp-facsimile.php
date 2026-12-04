<?php
/**
 * WordPress function facsimiles for CLI test support.
 *
 * One owner for the stand-ins the pipeline touches outside WordPress. Command
 * scripts require this file instead of redefining WordPress functions.
 *
 * @package DragonGate
 */

if ( ! class_exists( 'WP_Error' ) ) {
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
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $thing Candidate.
	 * @return bool
	 */
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * @param mixed $data Data.
	 * @return string|false
	 */
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * @param string $text Text.
	 * @return string
	 */
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	/**
	 * @param string $text Text.
	 * @return string
	 */
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * @param string $url URL.
	 * @return string
	 */
	function esc_url( $url ) {
		return (string) $url;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * @param string $key     Option name.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	function get_option( $key, $default = false ) {
		$options = isset( $GLOBALS['dg_facsimile_options'] ) && is_array( $GLOBALS['dg_facsimile_options'] )
			? $GLOBALS['dg_facsimile_options']
			: array();
		return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	/**
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param bool   $single  Whether to return a scalar.
	 * @return mixed
	 */
	function get_post_meta( $post_id, $key, $single = false ) {
		$meta = isset( $GLOBALS['dg_facsimile_post_meta'][ $key ] ) ? $GLOBALS['dg_facsimile_post_meta'][ $key ] : null;
		if ( null !== $meta ) {
			return $meta;
		}
		return $single ? '' : array();
	}
}
if ( ! function_exists( 'add_option' ) ) {
	/**
	 * @param string $key        Option name.
	 * @param mixed  $value      Value.
	 * @param string $deprecated Ignored.
	 * @param mixed  $autoload   Ignored.
	 * @return bool
	 */
	function add_option( $key, $value, $deprecated = '', $autoload = null ) {
		unset( $deprecated, $autoload );
		if ( isset( $GLOBALS['dg_facsimile_options'][ $key ] ) ) {
			return false;
		}
		$GLOBALS['dg_facsimile_options'][ $key ] = $value;
		return true;
	}
}

/**
 * Seeds the site options the facsimiles answer with.
 *
 * @param array<string,mixed> $options Option name => value.
 * @return void
 */
function wp_facsimile_options( array $options ) {
	$GLOBALS['dg_facsimile_options'] = $options;
}
