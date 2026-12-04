<?php
/**
 * Submission test doubles: a failing Drive port, a mailer that fails on
 * demand, and an in-memory FileStore that records Sheet/Drive verbs.
 *
 * @package DragonGate
 */

/**
 * Mailer that throws or returns false so fail-open can be proven.
 */
class Portal_Harness_Mailer extends Portal_Mailer {
	/** @var string */
	private $fail_mode;

	/**
	 * @param string            $artifact_dir Artifact root.
	 * @param Portal_Files|null $files        Files facade.
	 * @param callable|null     $now_ms       Clock.
	 * @param string            $fail_mode    throw|false.
	 */
	public function __construct( $artifact_dir, $files, $now_ms, $fail_mode ) {
		parent::__construct( $artifact_dir, $files, $now_ms );
		$this->fail_mode = (string) $fail_mode;
	}

	/**
	 * @param array<string,mixed> $message Message.
	 * @return string|false
	 */
	public function send( array $message ) {
		if ( 'throw' === $this->fail_mode ) {
			throw new Exception( 'harness mail send failed' );
		}
		if ( 'false' === $this->fail_mode ) {
			return false;
		}
		return parent::send( $message );
	}

	/**
	 * @param array<string,mixed> $message Message.
	 * @return string|false
	 */
	public function send_operator_notify( array $message ) {
		return $this->send( $message );
	}
}

/**
 * Drive port that throws a Google-shaped error (no retry).
 */
class Portal_Harness_Drive {
	/**
	 * @param string $id Submission id.
	 * @return void
	 */
	public function set_submission_id( $id ) {
	}

	/**
	 * @param string|int $portal_id Portal id.
	 * @return void
	 */
	public function ensure_application_folder( $portal_id ) {
	}

	/**
	 * @return string
	 */
	public function folder_url() {
		return '';
	}

	/**
	 * @param string|int $portal_id Portal id.
	 * @param string     $field_id  Field id.
	 * @param string     $buffer    Bytes.
	 * @param string     $filename  Filename.
	 * @return string
	 */
	public function store_file( $portal_id, $field_id, $buffer, $filename ) {
		throw new Exception( 'Google Drive write failed: {"error":"invalid_grant","error_description":"Token has been expired or revoked."}' );
	}
}

/**
 * Records Zysys_FileStore verbs without hitting Google.
 */
class Portal_Fake_File_Store {
	public $calls       = array();
	public $headers     = array();
	private $file_seq   = 0;
	private $folder_seq = 0;

	/**
	 * @param array $headers Seeded A1 header row.
	 */
	public function __construct( $headers = array() ) {
		$this->headers = is_array( $headers ) ? array_values( $headers ) : array();
	}

	public function gsheet( $id ) {
		$this->calls[] = array(
			'op' => 'gsheet',
			'id' => (string) $id,
		);
	}

	public function gsheet_row( $sheet, $location ) {
		$this->calls[] = array(
			'op'       => 'gsheet_row',
			'sheet'    => (string) $sheet,
			'location' => (string) $location,
		);
	}

	public function add_row( ...$cells ) {
		$this->calls[] = array(
			'op'    => 'add_row',
			'cells' => array_values( $cells ),
		);
	}

	public function read_range( $range ) {
		$this->calls[] = array(
			'op'    => 'read_range',
			'range' => (string) $range,
		);
		if ( empty( $this->headers ) ) {
			return array();
		}
		return array( $this->headers );
	}

	public function update_values( $range, array $row ) {
		$this->headers = array_values( $row );
		$this->calls[] = array(
			'op'    => 'update_values',
			'range' => (string) $range,
			'row'   => $this->headers,
		);
	}

	public function drive_parent( $id ) {
		$this->calls[] = array(
			'op' => 'drive_parent',
			'id' => (string) $id,
		);
	}

	public function create_drive_subfolder( $name, $switch_to = false ) {
		++$this->folder_seq;
		$id            = 'folder_fake_' . $this->folder_seq;
		$this->calls[] = array(
			'op'   => 'create_drive_subfolder',
			'name' => (string) $name,
			'id'   => $id,
		);
		return $id;
	}

	public function store_drive_file( $filepath ) {
		++$this->file_seq;
		$id            = 'file_fake_' . $this->file_seq;
		$this->calls[] = array(
			'op'   => 'store_drive_file',
			'path' => (string) $filepath,
			'id'   => $id,
		);
		return $id;
	}

	public function get_drive_parent_id() {
		return 'folder_fake_parent';
	}

	public function __get( $key ) {
		return null;
	}

	/**
	 * @return array{calls:array,spreadsheetIds:array,cells:array,driveFolders:array,driveFiles:array}
	 */
	public function record() {
		$sheets  = array();
		$cells   = array();
		$folders = array();
		$files   = array();
		foreach ( $this->calls as $call ) {
			if ( 'gsheet' === $call['op'] ) {
				$sheets[] = $call['id'];
			}
			if ( 'add_row' === $call['op'] ) {
				$cells[] = $call['cells'];
			}
			if ( 'drive_parent' === $call['op'] ) {
				$folders[] = $call['id'];
			}
			if ( 'store_drive_file' === $call['op'] ) {
				$files[] = $call;
			}
		}
		return array(
			'calls'          => $this->calls,
			'spreadsheetIds' => $sheets,
			'cells'          => $cells,
			'driveFolders'   => $folders,
			'driveFiles'     => $files,
			'headers'        => $this->headers,
		);
	}
}
