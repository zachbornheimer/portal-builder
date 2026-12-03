<?php
/** Original, display-only submission details. @package DragonGate */

class Portal_Receipt_Snapshot {
	const VERSION          = 1;
	const FILE_TYPES       = array( 'file', 'score_file', 'recording_file', 'bio_file' );
	const VALUE_TYPES      = array( 'short_text', 'long_text', 'email', 'phone', 'branch', 'multiselect', 'checkbox', 'disclaimer', 'consent' );
	const APPLICANT_FIELDS = array(
		'sub_title'              => 'Title',
		'sub_name'               => 'Name',
		'sub_email'              => 'Email Address',
		'sub_inst_affil'         => 'Institutional Affiliation',
		'sub_address_first_part' => 'Address (Home/Work)',
		'sub_city'               => 'City',
		'sub_country'            => 'Country',
		'sub_state'              => 'State/Region',
		'sub_zip'                => 'Zip',
		'sub_phone'              => 'Phone',
	);

	/** Capture only validated active answers and durable upload metadata, never POST/configuration. */
	public static function capture( array $definition, array $validated, array $uploads, array $site, array $identity ) {
		$fields = self::capture_fields( $definition['fields'], $validated, $uploads );
		if ( class_exists( 'Portal_Legal_Disclaimers' ) ) {
			foreach ( Portal_Legal_Disclaimers::rows() as $row ) {
				$fields[] = array(
					'id'    => $row['field_id'],
					'label' => $row['text'],
					'type'  => 'disclaimer',
					'value' => $validated['values'][ $row['field_id'] ],
				);
			}
		}
		if ( array_key_exists( 'anonymize_ack', $validated['values'] ) ) {
			$resolved = Portal_Site_Defaults::resolve( $definition, $site );
			$label    = ! empty( $resolved['anonymizeAck'] ) ? $resolved['anonymizeAck'] : Portal_Site_Defaults::BUILTIN_ANONYMIZE_ACK;
			$fields[] = array(
				'id'    => 'anonymize_ack',
				'label' => $label,
				'type'  => 'consent',
				'value' => $validated['values']['anonymize_ack'],
			);
		}
		$snapshot = array(
			'version'  => self::VERSION,
			'partial'  => false,
			'identity' => $identity,
			'fields'   => $fields,
		);
		if ( ! self::valid( $snapshot ) ) {
			throw new InvalidArgumentException( 'Invalid receipt snapshot.' );
		}
		return $snapshot;
	}

	private static function capture_fields( array $fields, array $validated, array $uploads ) {
		$out = array();
		foreach ( $fields as $field ) {
			$id   = $field['id'];
			$type = $field['type'];
			if ( 'static_html' === $type ) {
				continue;
			}
			$node = array(
				'id'    => $id,
				'label' => $field['label'],
				'type'  => $type,
			);
			if ( 'disclaimer' === $type && isset( $field['text'] ) ) {
				$node['text'] = (string) $field['text'];
			}
			if ( 'group' === $type ) {
				$node['children'] = self::capture_fields( $field['children'], $validated, $uploads );
			} elseif ( 'applicant_pack' === $type ) {
				$node['children'] = array();
				foreach ( self::APPLICANT_FIELDS as $key => $label ) {
					$child_type         = 'sub_email' === $key ? 'email' : ( 'sub_phone' === $key ? 'phone' : 'short_text' );
					$node['children'][] = array(
						'id'    => $key,
						'label' => $label,
						'type'  => $child_type,
						'value' => isset( $validated['applicant'][ $key ] ) ? $validated['applicant'][ $key ] : '',
					);
				}
			} elseif ( in_array( $type, self::FILE_TYPES, true ) ) {
				$node['value'] = array( 'uploaded' => isset( $uploads[ $id ] ) );
				if ( isset( $uploads[ $id ] ) ) {
					$meta                      = $uploads[ $id ];
					$original_name             = $validated['files'][ $id ]['name'] ?? $meta['filename'];
					$node['value']['filename'] = basename( str_replace( '\\', '/', $original_name ) );
					$node['value']['bytes']    = $meta['bytes'];
					if ( isset( $meta['path'] ) && self::file_url( $meta['path'] ) ) {
						$node['value']['url'] = $meta['path'];
					}
				}
			} else {
				$node['value'] = array_key_exists( $id, $validated['values'] ) ? $validated['values'][ $id ] : '';
				if ( 'branch' === $type ) {
					$node['children'] = array();
					foreach ( $field['options'] as $option ) {
						if ( $option['id'] === $node['value'] ) {
							$node['displayValue'] = $option['label'];
							$node['children']     = self::capture_fields( $option['children'], $validated, $uploads );
							break;
						}
					}
				}
			}
			$out[] = $node;
		}
		return $out;
	}

	/** Strict bounded serialization contract shared by issuance and historic import. */
	public static function valid( array $snapshot ) {
		if ( array_diff( array_keys( $snapshot ), array( 'version', 'partial', 'identity', 'source', 'fields' ) )
			|| ! isset( $snapshot['version'], $snapshot['partial'], $snapshot['identity'], $snapshot['fields'] )
			|| self::VERSION !== $snapshot['version'] || ! is_bool( $snapshot['partial'] )
			|| ! is_array( $snapshot['identity'] ) || ! is_array( $snapshot['fields'] ) ) {
			return false;
		}
		$identity = $snapshot['identity'];
		if ( count( $identity ) !== 2 || ! isset( $identity['applicantName'], $identity['email'] )
			|| ! is_string( $identity['applicantName'] ) || ! is_string( $identity['email'] ) ) {
			return false;
		}
		if ( $snapshot['partial'] ) {
			$source = isset( $snapshot['source'] ) ? $snapshot['source'] : null;
			if ( ! is_array( $source ) || count( $source ) !== 2 || ( $source['kind'] ?? null ) !== 'historic-csv'
				|| ! is_string( $source['sha256'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $source['sha256'] ) ) {
				return false;
			}
		} elseif ( isset( $snapshot['source'] ) ) {
			return false;
		}
		$count   = 0;
		$encoded = json_encode( $snapshot );
		return false !== $encoded && strlen( $encoded ) <= 1048576 && self::valid_fields( $snapshot['fields'], 0, $count );
	}

	private static function valid_fields( array $fields, $depth, &$count ) {
		if ( $depth > 10 || array_values( $fields ) !== $fields ) {
			return false;
		}
		foreach ( $fields as $node ) {
			if ( ++$count > 512 || ! is_array( $node ) || array_diff( array_keys( $node ), array( 'id', 'label', 'type', 'value', 'displayValue', 'children', 'text' ) ) ) {
				return false;
			}
			foreach ( array( 'id', 'label', 'type' ) as $key ) {
				if ( ! isset( $node[ $key ] ) || ! is_string( $node[ $key ] ) || ( 'label' !== $key && '' === $node[ $key ] ) ) {
					return false;
				}
			}
			$type = $node['type'];
			if ( isset( $node['text'] ) && ( 'disclaimer' !== $type || ! is_string( $node['text'] ) ) ) {
				return false;
			}
			$container = in_array( $type, array( 'group', 'applicant_pack' ), true );
			if ( $container ) {
				if ( array_key_exists( 'value', $node ) || ! isset( $node['children'] ) ) {
					return false;
				}
			} elseif ( in_array( $type, self::FILE_TYPES, true ) ) {
				if ( ! isset( $node['value'] ) || ! self::valid_file( $node['value'] ) ) {
					return false;
				}
			} elseif ( ! in_array( $type, self::VALUE_TYPES, true ) || ! array_key_exists( 'value', $node ) || ! self::scalar_list( $node['value'] ) ) {
				return false;
			}
			if ( isset( $node['displayValue'] ) && ! self::scalar_list( $node['displayValue'] ) ) {
				return false;
			}
			if ( isset( $node['children'] ) && ( ( ! $container && 'branch' !== $type ) || ! is_array( $node['children'] ) || ! self::valid_fields( $node['children'], $depth + 1, $count ) ) ) {
				return false;
			}
		}
		return true;
	}

	private static function scalar_list( $value ) {
		if ( is_scalar( $value ) ) {
			return ! is_float( $value ) || is_finite( $value );
		}
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return false;
		}
		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) || ( is_float( $item ) && ! is_finite( $item ) ) ) {
				return false;
			}
		}
		return true;
	}

	private static function valid_file( $file ) {
		if ( ! is_array( $file ) || array_diff( array_keys( $file ), array( 'uploaded', 'filename', 'bytes', 'url' ) ) || ! isset( $file['uploaded'] ) || ! is_bool( $file['uploaded'] ) ) {
			return false;
		}
		if ( ! $file['uploaded'] && count( $file ) !== 1 ) {
			return false;
		}
		if ( isset( $file['filename'] ) && ( ! is_string( $file['filename'] ) || preg_match( '~[/\\\\\x00-\x1f]~', $file['filename'] ) ) ) {
			return false;
		}
		if ( isset( $file['bytes'] ) && ( ! is_int( $file['bytes'] ) || $file['bytes'] < 0 ) ) {
			return false;
		}
		return ! isset( $file['url'] ) || self::file_url( $file['url'] );
	}

	/** Existing Drive permissions authorize downloads; local paths and arbitrary URLs are never links. */
	public static function file_url( $url ) {
		if ( ! is_string( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) || preg_match( '/[\x00-\x20]/', $url ) ) {
			return false;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' || ! in_array( strtolower( $parts['host'] ?? '' ), array( 'drive.google.com', 'docs.google.com' ), true )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		parse_str( $parts['query'] ?? '', $query );
		return ! array_diff( array_keys( $query ), array( 'id', 'usp', 'export', 'resourcekey' ) );
	}
}
