## 0.1.15

### Fixes

- Keep already-issued receipt links valid when WordPress authentication keys change; existing URLs do not need to be replaced
- Preserve receipt authorization and deliberate revocation across repeated submissions, and report a receipt-storage failure before publishing an unusable link
- Show an accurate unavailable-link message instead of claiming receipts expire

### Tooling

- Add a vendor-prefix guard so the ZYS-2607 collision cannot come back: it fails when plugin PHP names a bundled dependency (GuzzleHttp, Monolog, Psr, Google and `Google_*`, Firebase, PHPMailer, and any package added to `composer.lock` later) without the `DragonGate\Vendor\` prefix, when `portal-builder.php` or `includes/` loads `vendor/autoload.php` instead of `vendor-prefixed/autoload.php`, when `composer.json` requires a package Strauss does not prefix, or when a production package in `composer.lock` is missing from the built `vendor-prefixed/`. The rule is a foxguard rule generated from `composer.lock` (`rules/unprefixed-vendor-reference.yml.tmpl`, run by `scripts/vendor-guard.mjs`), wired into `mise run vendor-guard`, `mise run foxguard`, `mise run ci` and the CI foxguard job, and into an hk pre-push step named `vendor-prefix-guard` (which also runs the collision test when `composer.json`, `composer.lock` or `scripts/prefix-vendor.sh` is pushed)
- Fix a finding by prefixing the name (`use DragonGate\Vendor\GuzzleHttp\Client;`, a global `Google_Client` becomes `DragonGate_Vendor_Google_Client`); there is no suppression comment. A package Strauss deliberately leaves unprefixed goes in `composer.json` `extra.strauss.exclude_from_prefix`, which the guard reads, with the reason in the pull request

## 0.1.14

### Fixes

- Namespace-prefix every bundled third-party library (Google API client, Guzzle, Monolog, psr/*, firebase/php-jwt, PHPMailer) under `DragonGate\Vendor\` with Strauss, and load only the prefixed copies, so another plugin's older Guzzle or psr/log can no longer win the autoload race and fatal the submit path with `Undefined constant GuzzleHttp\ClientInterface::MAJOR_VERSION` (ZYS-2607)
- Ship only the Drive and Sheets Google services in the release zip, which no longer contains the unprefixed `vendor/` tree
- Align the `DG_VERSION` constant with the 0.1.13 plugin header

## 0.1.13

### Fixes

- Pin monolog/monolog to ^2.9 so submissions no longer hit a fatal when another plugin loads psr/log 1.x first (ZYS-2607)
- Catch Throwable across the public submit path so a PHP Error returns the controlled try-again failure (ZYS-2607)

## 0.1.12

### Features

- Show Auto when the schedule closes a portal and reserve Closed for manual switch-off
- Rename the wizard publish step to Status and make its save actions explicit
- Add a Records step with a merged submission feed in place of the two PHP record tables
- Carry applicant name, user id, and invite id on submission records
- Add an Invitations section to send, resend, revoke, and copy invitation links
- Sign one-time invitation links that admit a submission past the deadline
- Prefill applicant fields from a valid invitation and fall back to the closed page when the link is stale
- Send invitation mail through Portal_Mailer with overridable subject and body
- Expose records, invites, and invite candidates under dragongate/v1
- Show public deadline times with the real zone abbreviation for that instant
- Let staff view the public page as open or closed
- Add shortcodes that render real portal dates and a truthful status chip

### Fixes

- Replace the hardcoded 2027 guidelines dates with the portal definition dates
- Store portal data outside the document root under a per-site directory and stop retaining token-bearing mail captures in the plugin tree
- Rename the guidelines link label to Submission guidelines
- Verify each data root can be written before use and fall back from DG_DATA_ROOT to the off-docroot directory to uploads, logging every skipped root so operator rows are never dropped silently
- Reflect effective submission availability in the admin switch: unpublished or schedule-closed portals stay off and disabled with an explanation; manual toggling remains available inside the submission window
- Let Save portal publish a manually closed draft without changing its manual closure, while Save draft remains the explicit unpublished action
- Clarify that the form builder's top-level control changes where the next field is added, explain the already-selected state, and preserve drag-to-top-level behavior
- Restore visible checked and focus states for admin checkboxes and radios, retain checkbox state updates, and remove empty input names
- Align inherited-setting reset buttons and other admin defaults controls in consistently spaced, vertically centered rows
- Reject malformed Records responses with safe type/count diagnostics instead of silently presenting them as an empty submission list, and keep request failures separate from a successful empty response
- Make invitation expiry compact with a visible dropdown affordance, provide keyboard-accessible candidate options, and reduce invitation row actions to quiet links
- Build the release ZIP on PHP 8.1 and declare 8.1 as the plugin floor, matching the locked Google API dependencies
- Catch Throwable, not just Exception, across the public submit path so a PHP Error — TypeError in a destination write or a missing Google dependency at live adapter construction — returns the controlled try-again failure with an operator log row instead of a WordPress critical-error page
- Pin monolog/monolog to ^2.9 so the bundled Google client no longer fatals with a Monolog\Logger::emergency() signature error when another plugin loads an untyped psr/log 1.x LoggerInterface first (ZYS-2607); this is a compile-time declaration fatal that no Throwable catch can intercept

### Tests

- Prove schedule-driven portal status in unit tests
- Cover Error and TypeError behavior in the public submit handler and destination pipeline alongside the existing Exception coverage, and keep the public-submit hardening harness running on PHP 8.2+ by aliasing a user-defined PHPMailer stub instead of the internal Exception class
- Cover effective switch availability, top-level insertion behavior, admin control styling, Records error handling, and invitation accessibility

### Documentation

- Update README and the first-hour readme for the new Status and Records steps
- Refresh site-defaults, docs-a11y, and submit-log for the new console

## 0.1.11

### Fixes

- Check preview arm order without a second browser
- Allow the preview readiness check
- Match the shared preview open and arm it immediately
- Do not wait on the pending preview promise
- Load the preview module inline so the suite cannot hang
- Document the staged byte-range helper
- Open every file preview through one loader
- Copy dropped file bytes during the drop turn
- Show a visible player for recording confirm
- Stop Remove upload from opening the file picker (#9)
- CFS Turnstile incomplete keys + Open/confirm Safari

### Maintenance

- Merge main into the preview loader branch

### Other

- Merge pull request #16 from zachbornheimer/fix/preview-test-deterministic
- Merge pull request #15 from zachbornheimer/fix/preview-dialog-assertion
- Merge pull request #14 from zachbornheimer/fix/preview-release-tests
- Merge pull request #13 from zachbornheimer/fix/preview-test-promise
- Merge pull request #12 from zachbornheimer/fix/preview-test-hang
- Merge pull request #11 from zachbornheimer/fix/zys-1710-dropped-file-bytes
- Merge pull request #10 from zachbornheimer/fix/audio-preview

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.9...v0.1.11>

## 0.1.10

### Fixes

- Treat incomplete Turnstile keys as keys_complete off so CFS submits are not blocked
- Harden Safari Open/confirm for packet file preview

### Maintenance

- CI lint runs php -l in Actions (defer full phpcs until baseline)

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.9...v0.1.10>

## 0.1.9

### Fixes

- Keep theme upgrades intact and relocate to dragongate-portals
- Ship CHANGELOG.md in the plugin zip

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.8...v0.1.9>

## 0.1.8

### Features

- Show DragonGate seal and changelog on plugin updates

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.7...v0.1.8>

## 0.1.7

### Features

- Let signed-in administrators see members portals

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.6...v0.1.7>

## 0.1.6

### Features

- Add view-as preview and receipt From name

### Fixes

- Show every site disclosure on the definition form

### Tests

- Assert live CFS form shows all three disclosures

### Maintenance

- Add mise, Lefthook, aube, and cut-release

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.4...v0.1.6>

## 0.1.4

### Features

- Make option promote an admin action and use Bits radios

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.3...v0.1.4>

## 0.1.3

### Features

- Add Bits UI, DG_prefixes, and pb_ to dg_ option move
- Say on or before a date, or a window like mid-December
- Ship the Claude Design homepage

### Fixes

- Store Turnstile keys as dg_turnstile_* and require them on members
- Give file cards a section break before the next heading
- Prove file bytes before marking a packet file opened
- Stop button hover from flashing

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.2...v0.1.3>

## 0.1.2

### Fixes

- Drop “call,” cap the gated pane, follow brand shadow

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.1...v0.1.2>

## 0.1.1

### Fixes

- Confirm files in a modal and ship 0.1.1
- Find GitHub updates when the API is rate-limited

**Full Changelog**: <https://github.com/zachbornheimer/portal-builder/compare/v0.1.0...v0.1.1>

## 0.1.0

### Features

- Let WordPress find GitHub Release updates
- Let staff and applicants replace a current packet file
- Mask Google secrets, Turnstile gate, and packet console
- Keep per-portal testMode off the mapped production dests
- Keep connect-Google notice until test write succeeds
- Ship semver 0.1.0 and document ZIP upgrade
- Write an operator log row for each definition submit
- Add Google connection probe on Settings
- Recommend a generic starter on Start
- Notify the portal operator on successful submit
- White-label public form from host brand settings
- DragonGate Portals marketing site and waitlist
- Stage public file picks before submit
- Require anonymize certification and send signed receipts
- Live Google dest-header writes and CFS submit path
- Single-step definition submit with MIME gate (P3)
- Mockable submit artifacts for definition fields (3.x)
- Definition renderer, open-state, and public render path (2.1)
- Schema validator and REST get/put (1.1–1.3)
- Design tokens, wizard shell, and save integrity

### Fixes

- Build the plugin ZIP without git-archive-all
- Keep fail-closed and guidelines label on site defaults
- Keep public POST out of legacy Portal_Submission
- Refuse identifying PDFs when anonymize cannot run
- Let vanilla WordPress restrict a portal by role
- Add terms and subprocessors; About claims only shipped behavior
- Label application fee as not charged in this form
- Send portal edits to the setup wizard
- Drop Consortium from product members copy
- Do not show submit success after a public form exception
- Keep public submit errors human and uploads off the web root
- Show one reason-specific closed message
- Match Google API setup copy to OAuth client runtime
- Send supportsAllDrives on every write
- Hide the public seal on the ISJAC white-label preset
- Logo seal, drop privacy line, pill buttons
- Open confirm and app-page links in a new tab
- Use wp_rest nonce for file staging and quiet Processing status
- Drop unprefixed portal-group classes from the public form
- Stop legacy portal.css from stretching public-form radios
- Ship public form tokens from assets so prod is not unstyled
- Pretty-permalink seed for closed-preview query preservation
- Prime closed flag on wp and harden closed-preview e2e (2.2)
- Skip empty Google Drive folder IDs in submission processing

### Tests

- Prove generic host submit writes sheet and receipt
- Harden portal CRUD list search and REST budgets
- Stabilize portal admin create-edit-trash via REST (1.4)
- Assert definition HTML via request fetch (2.1)
- Closed/preview e2e and open-state pure unit tests (2.2)
- Resilient portal CRUD via REST persist (1.4)
- Harden mock Sheet/Drive/mail facades (0.3)
- Definition REST put/get against LocalWP (1.2–1.3)
- Seed/cleanup helpers and full smoke lifecycle (0.2)
- Document env.local and tighten fixture asserts (0.1)
- Playwright smoke against LocalWP admin (0.2)
- File-backed Sheet/Drive/mail mocks and unit runner (0.3)
- Add env assert config and portal fixtures (0.1)

### Documentation

- Packet console, ZIP upgrade, sitemap and robots
- Walk ZIP install through the definition wizard
- Portal domain model contract for full rewrite

### Maintenance

- Npm CI scripts and GH workflow stubs (0.4)
- E2e runbook and phase workflow (0.4)

### Other

- Indent the release ZIP script
- merge: mockable definition submit pipeline (3.x)
- merge: portal CRUD e2e from worktree (1.4)
- merge: public definition render from worktree (2.1)
- Can move tags
- Svelting
- Svelting!
- Things are improving stylistically
- Updated logo
- Fixing labelling issues
- gsuite syntax error fix, asset versioning, and version bump
- Updated gsuite commit
- About page!
- Adding about page
- Attempted rebrand
- Added svg icon
- Adding duplicate feature, code cleanup, and sidebar image
- Fix Add Row button: handle case when 0 rows exist
- Fix tag display: restore {{ }} wrappers for all tags
- Add enhanced record keeping features and fix copy functionality
- Working on the releasing process
- Added missing auth to release
- Updated release-drafter.yml
- Attempted simplification of release
- Updated release workflow
- Renamed the .github/actions => .github/workflows
- Added missing .github dir
- Added missing .gitattributes and .gitignore
- Added a readme and updated license text
- Added missing .gitmodules
- Updated latest version for gsuite-filestore
- Updated system to build!
- Updated stored files
- Changes based on deployment
- Added some style and missing files
- Initial commit
