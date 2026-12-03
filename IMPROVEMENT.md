# Improvement: Keep issued receipt links valid without changing their URLs

## Intent

Restore existing receipt access and keep future links valid indefinitely, without changing application IDs, bearer tokens, or published URLs. ZYS-8955 tracks the production symptom.

## Contract and ownership

`Portal_Receipt` owns issuance and authorization. An existing `dg_receipt_{appId}` record, its matching `appId`, and its exact nonempty saved bearer authorize access; WordPress authentication-key rotation does not revoke a receipt. Deleting the record or clearing/replacing its bearer deliberately revokes access. There is no time limit. Missing/corrupt records, wrong applications, and altered tokens fail closed.

First issuance uses `add_option` (non-autoloaded), then reads the winning record. Duplicate/concurrent issuance cannot replace an existing bearer or revocation. Failed persistence throws before the pipeline publishes a receipt. The pipeline builds its final Sheet/email/success URL from the durable bearer. CLI-only operation uses memory only when WordPress options are absent.

## Evidence and regression coverage

The previous implementation persisted the issued token but authorized against a newly calculated HMAC using the current WordPress auth salt. Changing that salt rejected the original URL even while the saved record and original token remained intact. The renderer incorrectly called every failure an expiration.

A local characterization observed the original bearer rejected and the URL changed after key rotation. The desired receipt tests then failed on rotation, repeat issuance, and failed persistence (12 passed, 3 failed). Regression coverage includes unchanged URLs after key rotation, a new process loading the saved record, duplicate/concurrent issuance, failed persistence, and wrong/tampered/deleted/revoked/missing-token/cross-application access with unchanged and rotated keys.

Run the affected public paths with:

```sh
mise exec -- node --test tests/unit/receipt.test.mjs tests/unit/submit-pipeline.test.mjs tests/unit/generic-host-submit.test.mjs
```

Read-only production diagnosis found the sampled original CSV bearer still matches its stored receipt token, with matching app and portal IDs. Opening that exact original URL in the user's Dia session rendered the invalid receipt message. This rules out record loss and bearer overwrite for that sample; the deployed HMAC basis still needs direct confirmation. Local regression evidence does not claim deployment or live repair.

## Release safety

Publish a receipt-only stable release through the existing release/WordPress-update channel. Use the established webmaster update operation with an open `webmaster:isjac` task; it owns backup, verification, and automatic rollback. Never edit application records or replace published URLs to repair authorization. Live completion requires reopening the exact original CSV receipt URL after the update; neither unit tests nor a new URL are substitutes.
