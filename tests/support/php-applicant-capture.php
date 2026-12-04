<?php
/**
 * CLI harness: report the applicant inputs the receipt snapshot persists.
 * Defines no WordPress symbols; the snapshot class only reads its own constant.
 */

// phpcs:disable
$repo_root = dirname( __DIR__, 2 );
require_once $repo_root . '/includes/Submission/class-portal-receipt-snapshot.php';

echo json_encode(
	array(
		'fields' => array_keys( Portal_Receipt_Snapshot::APPLICANT_FIELDS ),
	)
);
