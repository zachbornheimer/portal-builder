import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import test from "node:test";

function scenario(name) {
  const directory = mkdtempSync(path.join(tmpdir(), "receipt-import-"));
  try {
    const result = spawnSync("php", ["tests/support/php-receipt-import.php", directory, name], { encoding: "utf8" });
    assert.ifError(result.error);
    assert.equal(result.status, 0, result.stderr);
    return JSON.parse(result.stdout);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
}

test("original CSV details enrich existing receipts without rotating URLs or overwriting identity", () => {
  const result = scenario("success");
  assert.equal(result.result.applications, 2);
  assert.equal(result.result.enriched, 2);
  assert.equal(result.replayEnriched, 0);
  assert.equal(result.canonicalUnchanged, true);
  assert.equal(result.partial, true);
  assert.equal(result.backupMode, 0o600);
  assert.deepEqual(result.fields.filter(field => field.type === "short_text").map(field => field.value), [
    "scores",
    "A work, with commas",
    "arrangement",
  ]);
  assert.equal(
    result.fields.find(field => field.label === "Bio Link").value.url,
    "https://drive.google.com/file/d/bio",
  );
  assert.equal(result.fields.find(field => field.label === "Score Link").value.uploaded, false);
});

for (const name of ["identity", "token", "duplicate", "url", "rollback"]) {
  test(`historical import rejects ${name} and leaves all receipt options unchanged`, () => {
    const result = scenario(name);
    assert.equal(result.rejected, true);
    assert.equal(result.unchanged, true, result.reason);
  });
}
