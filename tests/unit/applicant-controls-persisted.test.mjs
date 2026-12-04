/**
 * A control the applicant sees must survive submission somewhere durable.
 *
 * 2027 failure: the applicant pack rendered ten required inputs, but only the
 * ones named in `mapping.fieldDest` were written anywhere. `sub_phone` and the
 * address block were validated and then discarded, so every downstream
 * artifact — sheet, CSV, receipt — was silent about them.
 */
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import test from "node:test";
import { genericStarterTemplate } from "../../src/wizard/definitionModel.js";

const root = process.cwd();

/** Destinations the 2027 definition actually declared. */
const DESTINATIONS_2027 = [
  "category",
  "score_kind",
  "applicant",
  "bio",
  "poster_description",
  "paper_title",
  "paper_abstract",
  "large_title",
  "large_score",
  "large_rec",
  "small_title",
  "small_score",
  "small_rec",
  "arrangement_title",
  "arrangement_score",
  "arrangement_rec",
  "first_takes_title",
  "first_takes_score",
  "first_takes_rec",
  "student_title",
  "student_score",
  "student_rec",
  "files",
  "applicationId",
  "email",
  "dateReceived",
  "receiptUrl",
];

/** The pack id stood in for the applicant's name; `email` for the address. */
const DESTINATION_ALIASES = { applicant: "sub_name", email: "sub_email" };

/** Pre-0.1.17 receipts kept nothing beyond those destinations. */
const NO_SNAPSHOT = [];

function fixture(t) {
  const dir = mkdtempSync(path.join(tmpdir(), "dg-persisted-"));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  return (name, value) => {
    const file = path.join(dir, `${name}.json`);
    writeFileSync(file, JSON.stringify(value));
    return file;
  };
}

function php(harness, args) {
  const result = spawnSync("php", [path.join(root, "tests/support", harness), ...args], {
    encoding: "utf8",
    env: { ...process.env, DG_TEST_MODE: "1" },
    timeout: 10_000,
  });
  assert.equal(result.status, 0, `${result.stdout}\n${result.stderr}`);
  return JSON.parse(result.stdout);
}

function applicantDefinition() {
  const definition = genericStarterTemplate();
  definition.fields = [definition.fields[0]];
  return definition;
}

/** Names the renderer asks the applicant for. */
function renderedNames(t) {
  const save = fixture(t);
  const { html } = php("php-render-definition.php", [save("definition", applicantDefinition())]);
  return [...new Set([...html.matchAll(/<(?:input|select|textarea)\b[^>]*\bname="(sub_[^"]+)"/g)].map((m) => m[1]))];
}

/** Names the receipt snapshot persists, whatever the mapping says. */
function capturedNames() {
  return php("php-applicant-capture.php", []).fields;
}

/** Destinations expanded through the pack/email aliases. */
function destinationsOf(fieldDest) {
  const out = new Set();
  for (const id of Object.keys(fieldDest)) {
    out.add(id);
    if (DESTINATION_ALIASES[id]) out.add(DESTINATION_ALIASES[id]);
  }
  return [...out];
}

function uncovered(names, captured, destinations) {
  return names.filter((name) => !captured.includes(name) && !destinations.includes(name));
}

test("every rendered applicant control is captured or destined", (t) => {
  const names = renderedNames(t);
  const destinations = destinationsOf(applicantDefinition().mapping.fieldDest);
  const lost = uncovered(names, capturedNames(), destinations);
  assert.deepEqual(lost, [], `controls the applicant sees but nothing keeps: ${lost.join(", ")}`);
});

test("the 2027 configuration is rejected by this guard", (t) => {
  const lost = uncovered(
    renderedNames(t),
    NO_SNAPSHOT,
    destinationsOf(
      Object.fromEntries(DESTINATIONS_2027.map((id) => [id, "sheet:All Submissions:x"])),
    ),
  );
  assert.deepEqual(lost.sort(), [
    "sub_address_first_part",
    "sub_city",
    "sub_country",
    "sub_inst_affil",
    "sub_phone",
    "sub_state",
    "sub_title",
    "sub_zip",
  ]);
});
