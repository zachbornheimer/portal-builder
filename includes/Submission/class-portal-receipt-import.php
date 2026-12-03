<?php
/** Restore retained receipt details from an original destination export. */
if ( ! class_exists( 'Portal_Receipt_Import' ) ) {
	class Portal_Receipt_Import {
		const PORTAL_ID = 25657;
		const COLUMNS   = array( 'Applicant', 'Bio Link', 'Application Category', 'Score Link', 'Title of Work or Presentation', 'Select a Category', 'Rec Link', 'Files', 'Application ID', 'Application Receipt Link', 'Email', 'Date Received' );

		/** Validate the entire export against original signed records before any write. */
		public static function plan( $csv ) {
			$stream = fopen( 'php://memory', 'r+' );
			fwrite( $stream, $csv );
			rewind( $stream );
			try {
				$headers = fgetcsv( $stream, 0, ',', '"', '' );
				if ( self::COLUMNS !== $headers ) {
					throw new InvalidArgumentException( 'Receipt export columns do not match the original source.' );
				}
				$plan   = array();
				$source = hash( 'sha256', $csv );
				while ( false !== ( $cells = fgetcsv( $stream, 0, ',', '"', '' ) ) ) {
					if ( array( null ) === $cells ) {
						continue; }
					if ( count( $cells ) !== count( $headers ) || count( $plan ) >= 200 ) {
						throw new InvalidArgumentException( 'Receipt export has an invalid row or exceeds 200 applications.' );
					}
					$row = array_combine( $headers, $cells );
					$id  = $row['Application ID'];
					if ( ! preg_match( '/^[A-Za-z0-9_.-]{1,100}$/D', $id ) || isset( $plan[ $id ] ) ) {
						throw new InvalidArgumentException( 'Receipt export contains an invalid or duplicate application identity.' );
					}
					$token    = self::authorize_row( $row );
					$snapshot = self::snapshot( $row, $source );
					$record   = Portal_Receipt::load( $id, $token, self::PORTAL_ID );
					if ( ! Portal_Receipt_Snapshot::valid( $snapshot ) || ( isset( $record['snapshot'] ) && $record['snapshot'] !== $snapshot ) ) {
						throw new InvalidArgumentException( 'Receipt snapshot is invalid or conflicts with retained submission details.' );
					}
					$plan[ $id ] = array(
						'applicationId' => $id,
						'token'         => $token,
						'snapshot'      => $snapshot,
					);
				}
				if ( empty( $plan ) ) {
					throw new InvalidArgumentException( 'Receipt export contains no applications.' ); }
				return array_values( $plan );
			} finally {
				fclose( $stream );
			}
		}

		/** Append details only; persist a private rollback manifest before the first write. */
		public static function apply( $csv, $backup_directory ) {
			$plan = self::plan( $csv );
			if ( ! is_dir( $backup_directory ) || is_link( $backup_directory ) || ( fileperms( $backup_directory ) & 0077 ) ) {
				throw new InvalidArgumentException( 'Receipt import requires a private existing backup directory.' );
			}
			$absent = array();
			foreach ( $plan as $item ) {
				$key = 'dg_receipt_details_' . $item['applicationId'];
				if ( false === get_option( $key, false ) ) {
					$absent[] = $key; }
			}
			$backup   = $backup_directory . '/receipt-details-' . hash( 'sha256', $csv ) . '-' . bin2hex( random_bytes( 6 ) ) . '.json';
			$manifest = json_encode(
				array(
					'sourceSha256'  => hash( 'sha256', $csv ),
					'absentOptions' => $absent,
				),
				JSON_THROW_ON_ERROR
			);
			$handle   = fopen( $backup, 'x' );
			if ( false === $handle ) {
				throw new RuntimeException( 'Receipt import backup could not be created.' ); }
			try {
				if ( ! chmod( $backup, 0600 ) || fwrite( $handle, $manifest ) !== strlen( $manifest ) || ! fflush( $handle ) ) {
					throw new RuntimeException( 'Receipt import backup could not be persisted.' );
				}
			} finally {
				fclose( $handle ); }
			$added = array();
			try {
				foreach ( $plan as $item ) {
					$key     = 'dg_receipt_details_' . $item['applicationId'];
					$before  = get_option( $key, false );
					$applied = Portal_Receipt::enrich( $item['applicationId'], $item['token'], self::PORTAL_ID, $item['snapshot'] );
					$after   = get_option( $key, false );
					if ( false === $before && is_array( $after ) && ( $after['snapshot'] ?? null ) === $item['snapshot'] ) {
						$added[ $key ] = $after; }
					if ( ! $applied ) {
						throw new RuntimeException( 'Receipt enrichment refused a planned application.' );
					}
					$record = Portal_Receipt::load( $item['applicationId'], $item['token'], self::PORTAL_ID );
					if ( ! is_array( $record ) || ( $record['snapshot'] ?? null ) !== $item['snapshot'] ) {
						throw new RuntimeException( 'Receipt enrichment failed its saved-value comparison.' );
					}
				}
			} catch ( Throwable $failure ) {
				foreach ( $added as $key => $value ) {
					if ( get_option( $key ) === $value && ! delete_option( $key ) ) {
						throw new RuntimeException( 'Receipt rollback failed; retain the backup manifest.', 0, $failure );
					}
				}
				throw $failure;
			}
			return array(
				'applications' => count( $plan ),
				'enriched'     => count( $added ),
				'backup'       => $backup,
				'sourceSha256' => hash( 'sha256', $csv ),
			);
		}

		private static function authorize_row( array $row ) {
			$url = parse_url( $row['Application Receipt Link'] );
			if ( ! is_array( $url ) || 'https' !== ( $url['scheme'] ?? '' ) || 'isjac.org' !== ( $url['host'] ?? '' )
				|| isset( $url['user'] ) || isset( $url['pass'] ) || isset( $url['fragment'] ) ) {
				throw new InvalidArgumentException( 'Receipt export contains an invalid receipt address.' );
			}
			parse_str( $url['query'] ?? '', $query );
			if ( ( $query['app'] ?? null ) !== $row['Application ID'] || '1' !== ( $query['dg-receipt'] ?? null )
				|| (string) self::PORTAL_ID !== ( $query['p'] ?? null ) || ! is_string( $query['t'] ?? null ) ) {
				throw new InvalidArgumentException( 'Receipt URL does not match its application and portal.' );
			}
			$record = Portal_Receipt::load( $row['Application ID'], $query['t'], self::PORTAL_ID );
			if ( ! is_array( $record ) || ( $record['applicantName'] ?? null ) !== $row['Applicant']
				|| ( $record['email'] ?? null ) !== $row['Email'] || ( $record['receiptUrl'] ?? null ) !== $row['Application Receipt Link']
				|| ( $record['dateReceived'] ?? null ) !== $row['Date Received'] ) {
				throw new InvalidArgumentException( 'Receipt export does not match the saved application identity, date, and URL.' );
			}
			return $query['t'];
		}

		private static function snapshot( array $row, $source ) {
			$fields = array();
			foreach ( array( 'Application Category', 'Title of Work or Presentation', 'Select a Category' ) as $label ) {
				$fields[] = array(
					'id'    => sanitize_key( str_replace( ' ', '_', $label ) ),
					'label' => $label,
					'type'  => 'short_text',
					'value' => $row[ $label ],
				);
			}
			foreach ( array( 'Bio Link', 'Score Link', 'Rec Link', 'Files' ) as $label ) {
				$url   = $row[ $label ];
				$value = array( 'uploaded' => '' !== $url );
				if ( '' !== $url ) {
					if ( ! filter_var( $url, FILTER_VALIDATE_URL ) || 'https' !== parse_url( $url, PHP_URL_SCHEME ) || 'drive.google.com' !== parse_url( $url, PHP_URL_HOST ) ) {
						throw new InvalidArgumentException( 'Receipt export contains an invalid submitted-file reference.' );
					}
					$value['url'] = $url;
				}
				$fields[] = array(
					'id'    => sanitize_key( str_replace( ' ', '_', $label ) ),
					'label' => $label,
					'type'  => 'file',
					'value' => $value,
				);
			}
			return array(
				'version'  => 1,
				'partial'  => true,
				'identity' => array(
					'applicantName' => $row['Applicant'],
					'email'         => $row['Email'],
				),
				'source'   => array(
					'kind'   => 'historic-csv',
					'sha256' => $source,
				),
				'fields'   => $fields,
			);
		}
	}
}
