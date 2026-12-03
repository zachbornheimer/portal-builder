<?php
/** Escaped presentation of original receipt details. @package DragonGate */

class Portal_Receipt_Presenter {
	const MISSING = 'Some original submission details were not retained. Contact details (title, affiliation, address, city, state/region, country, zip and phone), answers and uploads not shown here are unavailable; no current form defaults have been substituted.';

	public static function render( array $record ) {
		$id    = $record['applicationId'] ?? $record['appId'];
		$html  = '';
		$html .= '<article class="dg-receipt" data-dg-receipt="1" data-dg-app-id="' . esc_attr( $id ) . '"><h2>' . esc_html__( 'Application receipt', 'dragongate-portals' ) . '</h2><dl>';
		foreach ( array(
			'Application ID' => $id,
			'Portal'         => $record['portalTitle'] ?? '',
			'Submitted'      => $record['submittedAt'] ?? $record['dateReceived'] ?? '',
			'Name'           => $record['applicantName'] ?? '',
			'Email'          => $record['email'] ?? '',
			'Selection'      => $record['selection'] ?? '',
		) as $label => $value ) {
			$html .= self::answer( $label, $value );
		}
		$html    .= '</dl>';
		$snapshot = $record['snapshot'] ?? null;
		if ( ! is_array( $snapshot ) || ! Portal_Receipt_Snapshot::valid( $snapshot ) || $snapshot['partial'] ) {
			$html .= '<p class="dg-receipt-missing-details" role="note">' . esc_html__( self::MISSING, 'dragongate-portals' ) . '</p>';
		}
		if ( is_array( $snapshot ) && Portal_Receipt_Snapshot::valid( $snapshot ) ) {
			$html .= self::fields( $snapshot['fields'] );
		}
		return $html . '</article>';
	}

	private static function fields( array $fields ) {
		$html = '';
		foreach ( $fields as $node ) {
			$html .= '<section class="dg-receipt-field" data-dg-receipt-field="' . esc_attr( $node['id'] ) . '">';
			if ( in_array( $node['type'], array( 'group', 'applicant_pack' ), true ) ) {
				$html .= '<h3>' . esc_html( $node['label'] ) . '</h3>';
			} elseif ( in_array( $node['type'], Portal_Receipt_Snapshot::FILE_TYPES, true ) ) {
				$file  = $node['value'];
				$value = $file['uploaded'] ? 'Uploaded' : 'Not provided';
				if ( isset( $file['filename'] ) ) {
					$value .= ': ' . $file['filename'];
				}
				if ( isset( $file['bytes'] ) ) {
					$value .= ' (' . $file['bytes'] . ' bytes)';
				}
				$html .= '<dl>' . self::answer( $node['label'], $value ) . '</dl>';
				if ( $file['uploaded'] && isset( $file['url'] ) && Portal_Receipt_Snapshot::file_url( $file['url'] ) ) {
					$html .= '<a rel="noopener noreferrer" href="' . esc_attr( $file['url'] ) . '">' . esc_html__( 'View uploaded file (permission required)', 'dragongate-portals' ) . '</a>';
				}
			} else {
				$html .= '<dl>' . self::answer( $node['label'], $node['displayValue'] ?? $node['value'] ) . '</dl>';
			}
			if ( isset( $node['text'] ) && '' !== $node['text'] ) {
				$html .= '<p class="dg-receipt-consent-text">' . esc_html( $node['text'] ) . '</p>';
			}
			if ( isset( $node['children'] ) ) {
				$html .= self::fields( $node['children'] );
			}
			$html .= '</section>';
		}
		return $html;
	}

	private static function answer( $label, $value ) {
		if ( is_array( $value ) ) {
			$text = array();
			foreach ( $value as $item ) {
				$text[] = self::text( $item );
			}
			$value = implode( ', ', $text );
		} else {
			$value = self::text( $value );
		}
		return '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
	}

	private static function text( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'Yes' : 'No';
		}
		return '' === (string) $value ? 'Not provided' : (string) $value;
	}
}
