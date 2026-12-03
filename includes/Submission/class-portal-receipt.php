<?php
/**
 * Signed application receipt: persist, mint HMAC URL, load by token.
 *
 * @package DragonGate
 */

require_once __DIR__ . '/class-portal-receipt-snapshot.php';
if ( ! class_exists( 'Portal_Receipt' ) ) {

	/**
	 * Receipt records live in option dg_receipt_{appId} (autoload no).
	 */
	class Portal_Receipt {

		const OPTION_PREFIX  = 'dg_receipt_';
		const DETAILS_PREFIX = 'dg_receipt_details_';
		const QUERY_FLAG     = 'dg-receipt';
		const QUERY_APP      = 'app';
		const QUERY_TOKEN    = 't';
		const FILTER_SECRET  = 'dg_receipt_secret';
		const HMAC_ALGO      = 'sha256';
		const DATE_FORMAT    = 'M d, Y';
		const FALLBACK_PATH  = '/';

		/**
		 * In-process store when WP options are absent.
		 *
		 * @var array<string,array>
		 */
		private static $memory = array();

		/**
		 * Test or CLI secret override.
		 *
		 * @var string|null
		 */
		private static $secret_override = null;

		/**
		 * Override the HMAC secret (tests).
		 *
		 * @param string|null $secret Secret, or null to clear.
		 * @return void
		 */
		public static function use_secret( $secret ) {
			self::$secret_override = is_string( $secret ) && '' !== $secret ? $secret : null;
		}

		/**
		 * HMAC secret: filter, wp_salt('auth'), or the CLI fallback.
		 *
		 * @return string
		 */
		public static function secret() {
			if ( is_string( self::$secret_override ) && '' !== self::$secret_override ) {
				return self::$secret_override;
			}
			if ( function_exists( 'apply_filters' ) ) {
				$filtered = apply_filters( self::FILTER_SECRET, null );
				if ( is_string( $filtered ) && '' !== $filtered ) {
					return $filtered;
				}
			}
			if ( function_exists( 'wp_salt' ) ) {
				return (string) wp_salt( 'auth' );
			}
			return 'dg-receipt-dev-secret';
		}

		/**
		 * Reuse the issued bearer; use the signing key only for first issuance.
		 *
		 * @param string $app_id Application id.
		 * @return string
		 */
		public static function token( $app_id ) {
			$record = self::fetch( (string) $app_id );
			if ( is_array( $record ) ) {
				return isset( $record['token'] ) && is_string( $record['token'] ) ? $record['token'] : '';
			}
			return hash_hmac( self::HMAC_ALGO, (string) $app_id, self::secret() );
		}

		/**
		 * URL with only dg-receipt, app, and HMAC. Never name/email/work_title.
		 *
		 * @param int|string $portal_id Portal post id.
		 * @param string     $app_id    Application id.
		 * @return string
		 */
		public static function url( $portal_id, $app_id ) {
			$args = array(
				self::QUERY_FLAG  => '1',
				self::QUERY_APP   => (string) $app_id,
				self::QUERY_TOKEN => self::token( $app_id ),
			);
			$base = self::portal_base_url( $portal_id );
			if ( function_exists( 'add_query_arg' ) ) {
				return add_query_arg( $args, $base );
			}
			$sep = false === strpos( $base, '?' ) ? '?' : '&';
			return $base . $sep . http_build_query( $args );
		}

		/**
		 * Persist the receipt record (autoload no).
		 *
		 * @param string              $app_id Application id.
		 * @param array<string,mixed> $record Receipt fields.
		 * @return array<string,mixed>
		 */
		public static function store( $app_id, array $record ) {
			$app_id = (string) $app_id;
			$stored = self::fetch( $app_id );
			if ( is_array( $stored ) ) {
				return $stored;
			}
			if ( isset( $record['snapshot'] ) && ( ! is_array( $record['snapshot'] ) || ! Portal_Receipt_Snapshot::valid( $record['snapshot'] ) || ! self::matches_identity( $record, $record['snapshot'] ) ) ) {
				throw new InvalidArgumentException( 'Invalid receipt snapshot identity.' );
			}
			$record['token'] = self::token( $app_id );
			$record['appId'] = $app_id;
			if ( function_exists( 'add_option' ) ) {
				// First issuance is atomic: never replace another bearer or a revocation.
				add_option( self::OPTION_PREFIX . $app_id, $record, '', false );
				$stored = self::fetch( $app_id );
				if ( ! is_array( $stored ) ) {
					throw new RuntimeException( 'Could not persist application receipt.' );
				}
				return $stored;
			}
			self::$memory[ $app_id ] = $record;
			return $record;
		}

		/**
		 * Authorize only the bearer stored for this application, without a TTL.
		 *
		 * @param string $app_id Application id.
		 * @param string $token  HMAC from the query string.
		 * @return array<string,mixed>|null
		 */
		public static function load( $app_id, $token, $portal_id = null ) {
			$app_id = (string) $app_id;
			$token  = (string) $token;
			$record = self::fetch( $app_id );
			if ( '' === $app_id || '' === $token || ! is_array( $record ) ) {
				return null;
			}
			if ( ! isset( $record['appId'], $record['token'] ) || $record['appId'] !== $app_id
				|| ! is_string( $record['token'] ) || '' === $record['token'] ) {
				return null;
			}
			if ( isset( $record['applicationId'] ) && $record['applicationId'] !== $app_id ) {
				return null;
			}
			if ( ! hash_equals( $record['token'], $token ) || ( null !== $portal_id && ( ! isset( $record['portalId'] ) || (string) $record['portalId'] !== (string) $portal_id ) ) ) {
				return null;
			}
			$details = self::fetch_details( $app_id );
			if ( ! isset( $record['snapshot'] ) && is_array( $details ) && ( $details['basis'] ?? '' ) === self::basis( $record )
				&& isset( $details['snapshot'] ) && is_array( $details['snapshot'] ) && Portal_Receipt_Snapshot::valid( $details['snapshot'] )
				&& self::matches_identity( $record, $details['snapshot'] ) ) {
				$record['snapshot'] = $details['snapshot'];
			}
			return $record;
		}

		/** Append original-source details without mutating the canonical receipt or bearer. */
		public static function enrich( $app_id, $token, $portal_id, array $snapshot ) {
			if ( ! is_scalar( $portal_id ) || '' === (string) $portal_id ) {
				return false;
			}
			$record = self::load( $app_id, $token, $portal_id );
			if ( ! is_array( $record ) || ! Portal_Receipt_Snapshot::valid( $snapshot ) || ! $snapshot['partial'] || ! self::matches_identity( $record, $snapshot ) ) {
				return false;
			}
			if ( isset( $record['snapshot'] ) ) {
				return $record['snapshot'] === $snapshot;
			}
			$details = array(
				'basis'    => self::basis( $record ),
				'snapshot' => $snapshot,
			);
			if ( function_exists( 'add_option' ) ) {
				add_option( self::DETAILS_PREFIX . $app_id, $details, '', false );
			} elseif ( ! isset( self::$memory[ self::DETAILS_PREFIX . $app_id ] ) ) {
				self::$memory[ self::DETAILS_PREFIX . $app_id ] = $details;
			}
			// Detect revocation or canonical replacement during append; an orphan is never rendered.
			$loaded = self::load( $app_id, $token, $portal_id );
			return is_array( $loaded ) && isset( $loaded['snapshot'] ) && $loaded['snapshot'] === $snapshot;
		}

		private static function matches_identity( array $record, array $snapshot ) {
			return isset( $snapshot['identity'] ) && $snapshot['identity'] === array(
				'applicantName' => $record['applicantName'] ?? '',
				'email'         => $record['email'] ?? '',
			);
		}

		private static function basis( array $record ) {
			return hash( 'sha256', serialize( $record ) );
		}

		private static function fetch_details( $app_id ) {
			$key = self::DETAILS_PREFIX . $app_id;
			return function_exists( 'get_option' ) ? get_option( $key, null ) : ( self::$memory[ $key ] ?? null );
		}

		/**
		 * Load a stored receipt without verifying the token.
		 *
		 * @param string $app_id Application id.
		 * @return array<string,mixed>|null
		 */
		private static function fetch( $app_id ) {
			if ( function_exists( 'get_option' ) ) {
				$stored = get_option( self::OPTION_PREFIX . $app_id, null );
				return is_array( $stored ) ? $stored : null;
			}
			return isset( self::$memory[ $app_id ] ) ? self::$memory[ $app_id ] : null;
		}

		/**
		 * Permalink for the portal, or home/fallback when WP is absent.
		 *
		 * @param int|string $portal_id Portal post id.
		 * @return string
		 */
		private static function portal_base_url( $portal_id ) {
			if ( function_exists( 'get_permalink' ) ) {
				$permalink = get_permalink( $portal_id );
				if ( is_string( $permalink ) && '' !== $permalink ) {
					return $permalink;
				}
			}
			if ( function_exists( 'home_url' ) ) {
				return home_url( self::FALLBACK_PATH );
			}
			return self::FALLBACK_PATH;
		}
	}
}
