# Submission — layout

`class-portal-submission-pipeline.php`: the request boundary. Reads the request, admits it (validation, spam gate, open/preview), builds the submit input, and keeps the public form's last success. Its `render_success`/`render_errors`/`last_errors`/`record_public_failure` statics are thin calls to the presenter and public-error owners, kept because `portal-builder.php` and `includes/Definition/class-portal-public-render.php` call them directly.
`class-portal-submission-service.php`: the submission use case. Stores uploads, publishes the sheet row and receipt, mails applicant and operator, writes the operator log and packet; returns receipt facts or a WP_Error.
`class-portal-submission-composition.php`: composition root. Selects file or Google adapters and attaches the default log.
`class-portal-submission-presenter.php`: success and failure markup.
`class-portal-submission-public-errors.php`: the one human failure sentence plus its technical log line, and the last error list.
`class-portal-submission-uploads.php`: request upload normalization and staged-token handoff.
`class-portal-submission-destinations.php`: dest vocabulary and per-dest outcome reporting.
`class-portal-submission-field-rules.php`: field id and file-rule vocabulary.
`class-portal-submission-validator.php`: definition values and uploads to validated input.
`class-portal-submission-selections.php`: selection labels and columns.
`class-portal-submit-admission.php`: preview/closed decision.
`class-portal-submit-log.php`: operator JSONL log.
`class-portal-mailer.php`: receipt/operator message composition and fail-open delivery.
`class-portal-receipt.php`: receipt record and URL.
`class-portal-staged-file.php`: staged upload files and numbered destination names.
`class-portal-anonymize-decision.php`: anonymize outcome.
`class-portal-notification-when.php`: notification clause.
`class-portal-test-mode.php`: artifact root selection.

Test support: `tests/support/wp-facsimile.php` owns the WordPress stand-ins, `tests/support/submission-fixtures.php` owns the test doubles, `tests/support/php-submit-pipeline.php` is the CLI scenario runner.
