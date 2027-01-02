/**
 * Drives shipped parse helpers, default mapping, and title repair.
 */
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import test from "node:test";
import {
  addSheet,
  addSheetsForBranchOptions,
  callForScoresTemplate,
  defaultFieldDest,
  defaultMapping,
  encodeDestParts,
  ensureMapping,
  fieldDestOptions,
  labelForDest,
  parseDestParts,
  parseFolderId,
  parseSpreadsheetId,
  removeSheet,
  repairStrippedUnicodeTitle,
  toggleSheetDest,
} from "../../src/wizard/definitionModel.js";

const SAMPLE_ID = "1a2B3c4D5e6F7g8H9i0Jklmnopqrstuvwx";

test("parseSpreadsheetId extracts id from a full Sheets URL", () => {
  assert.equal(
    parseSpreadsheetId(`https://docs.google.com/spreadsheets/d/${SAMPLE_ID}/edit#gid=0`),
    SAMPLE_ID,
  );
});

test("parseSpreadsheetId accepts a bare spreadsheet id", () => {
  assert.equal(parseSpreadsheetId(SAMPLE_ID), SAMPLE_ID);
});

test("parseSpreadsheetId returns empty for junk", () => {
  assert.equal(parseSpreadsheetId(""), "");
  assert.equal(parseSpreadsheetId("short"), "");
  assert.equal(parseSpreadsheetId("https://example.com/not-a-sheet"), "");
  assert.equal(parseSpreadsheetId("https://docs.google.com/document/d/abc/edit"), "");
});

test("parseFolderId extracts id from a folders URL", () => {
  assert.equal(
    parseFolderId(`https://drive.google.com/drive/folders/${SAMPLE_ID}`),
    SAMPLE_ID,
  );
});

test("parseFolderId extracts id from a Drive ?id= URL", () => {
  assert.equal(
    parseFolderId(`https://drive.google.com/open?id=${SAMPLE_ID}`),
    SAMPLE_ID,
  );
});

test("parseFolderId accepts a bare folder id", () => {
  assert.equal(parseFolderId(SAMPLE_ID), SAMPLE_ID);
});

test("parseFolderId returns empty for junk", () => {
  assert.equal(parseFolderId(""), "");
  assert.equal(parseFolderId("nope"), "");
  assert.equal(parseFolderId("https://example.com/drive"), "");
});

test("defaultMapping returns housekeeping, adjudicator, and submissions drive", () => {
  const mapping = defaultMapping();
  assert.equal(mapping.sheets.length, 2);
  assert.equal(mapping.sheets[0].role, "housekeeping");
  assert.equal(mapping.sheets[0].name, "Housekeeping");
  assert.equal(mapping.sheets[0].id, "sheet_housekeeping");
  assert.equal(mapping.sheets[0].spreadsheetId, "");
  assert.equal(mapping.sheets[1].role, "adjudicator");
  assert.equal(mapping.sheets[1].name, "Adjudicator");
  assert.equal(mapping.sheets[1].id, "sheet_adjudicator");
  assert.equal(mapping.drive.length, 1);
  assert.equal(mapping.drive[0].id, "drive_submissions");
  assert.equal(mapping.drive[0].name, "Submissions");
  assert.equal(mapping.drive[0].folderId, "");
});

test("ensureMapping keeps an old un-roled sheet id and still offers both dests", () => {
  const mapping = ensureMapping({
    sheets: [{ id: "sheet_main", name: "All Records", spreadsheetId: SAMPLE_ID }],
    drive: [],
  });
  assert.equal(mapping.sheets.length, 2);
  assert.equal(mapping.sheets[0].spreadsheetId, SAMPLE_ID);
  assert.equal(mapping.sheets[0].id, "sheet_main");
  const roles = mapping.sheets.map((s) => s.role);
  assert.ok(roles.includes("adjudicator") || mapping.sheets[1].id === "sheet_adjudicator");
  assert.equal(mapping.sheets[1].spreadsheetId, "");
  assert.equal(mapping.drive[0].id, "drive_submissions");
});

test("fieldDestOptions offers both sheet names, and Drive for file fields", () => {
  const mapping = defaultMapping();
  const textOpts = fieldDestOptions(
    { id: "work_title", type: "short_text", label: "Title of Work" },
    mapping,
  );
  const labels = textOpts.map((o) => o.label).join("\n");
  assert.match(labels, /Housekeeping/);
  assert.match(labels, /Adjudicator/);
  assert.doesNotMatch(labels, /Drive folder only/);

  const fileOpts = fieldDestOptions(
    { id: "score", type: "score_file", label: "Full Score" },
    mapping,
  );
  const fileLabels = fileOpts.map((o) => o.label).join("\n");
  assert.match(fileLabels, /Housekeeping/);
  assert.match(fileLabels, /Adjudicator/);
  assert.match(fileLabels, /Submissions \(Drive folder only\)/);
});

test("repairStrippedUnicodeTitle fixes Dohnu00e1nyi and leaves real titles alone", () => {
  assert.equal(repairStrippedUnicodeTitle("Dohnu00e1nyi"), "Dohnányi");
  assert.equal(repairStrippedUnicodeTitle("Herbolzheimer Prize"), "Herbolzheimer Prize");
  assert.equal(repairStrippedUnicodeTitle("Dohnányi"), "Dohnányi");
});

test("defaultFieldDest for branch targets both Housekeeping and Adjudicator", () => {
  const mapping = defaultMapping();
  const branch = {
    id: "category",
    type: "branch",
    label: "Application Category",
  };
  const dest = defaultFieldDest(branch, mapping);
  assert.match(dest, /Housekeeping/);
  assert.match(dest, /Adjudicator/);
  assert.equal(
    dest,
    "sheet:Housekeeping:Application Category|sheet:Adjudicator:Application Category",
  );

  const opts = fieldDestOptions(branch, mapping);
  const values = opts.map((o) => o.value);
  assert.ok(values.includes(dest), "dest options include dual-sheet default");

  const dualLabel = labelForDest(dest);
  assert.match(dualLabel, /Housekeeping/);
  assert.match(dualLabel, /Adjudicator/);
  assert.match(dualLabel, /Application Category/);
});

test("addSheet appends an extra card; removeSheet cannot drop housekeeping", () => {
  const withExtra = addSheet(defaultMapping(), "Poster Sessions");
  assert.equal(withExtra.sheets.length, 3);
  assert.equal(withExtra.sheets[2].name, "Poster Sessions");
  assert.ok(!withExtra.sheets[2].role);
  const afterRemove = removeSheet(withExtra, withExtra.sheets[2].id);
  assert.equal(afterRemove.sheets.length, 2);
  const stillHouse = removeSheet(withExtra, "sheet_housekeeping");
  assert.equal(stillHouse.sheets.length, 3);
});

test("toggleSheetDest and parseDestParts support three sheets", () => {
  let dest = toggleSheetDest("", "All Submissions", "Title");
  dest = toggleSheetDest(dest, "Poster Sessions", "Title");
  dest = toggleSheetDest(dest, "For Adjudication", "Title");
  const parts = parseDestParts(dest);
  assert.deepEqual(
    parts.sheets.map((s) => s.name),
    ["All Submissions", "Poster Sessions", "For Adjudication"],
  );
  dest = toggleSheetDest(dest, "Poster Sessions", "Title");
  assert.deepEqual(
    parseDestParts(dest).sheets.map((s) => s.name),
    ["All Submissions", "For Adjudication"],
  );
  assert.equal(
    encodeDestParts({
      sheets: [{ name: "A", column: "Col" }],
      drive: "SUBMISSION",
    }),
    "drive:SUBMISSION|sheet:A:Col",
  );
});

test("addSheetsForBranchOptions creates one extra sheet per option", () => {
  const branch = {
    id: "category",
    type: "branch",
    options: [
      { id: "poster", label: "Poster Sessions" },
      { id: "papers", label: "Research/Analysis Papers" },
      { id: "scores", label: "Scores/Recordings" },
    ],
  };
  const next = addSheetsForBranchOptions(defaultMapping(), branch);
  const names = next.sheets.map((s) => s.name);
  assert.ok(names.includes("Poster Sessions"));
  assert.ok(names.includes("Research/Analysis Papers"));
  assert.ok(names.includes("Scores/Recordings"));
  assert.equal(addSheetsForBranchOptions(next, branch).sheets.length, next.sheets.length);
});

test("callForScoresTemplate seeds fieldDest for category and score_kind on both sheets", () => {
  const def = callForScoresTemplate();
  const fd = def.mapping?.fieldDest;
  assert.ok(fd && typeof fd === "object");
  assert.match(fd.category, /Housekeeping/);
  assert.match(fd.category, /Adjudicator/);
  assert.match(fd.score_kind, /Housekeeping/);
  assert.match(fd.score_kind, /Adjudicator/);
});

function blindBio(mode, { anonymize = true, bioDest, records = "folder-records", testMode = false } = {}) {
  const dir = mkdtempSync(join(tmpdir(), "dg-blind-"));
  const file = join(dir, "definition.json");
  writeFileSync(
    file,
    JSON.stringify({
      fields: [
        { id: "score", type: "score_file", label: "Score" },
        { id: "bio", type: "bio_file", label: "Bio" },
      ],
      options: { anonymize },
      publish: { testMode },
      mapping: {
        sheets: [
          { id: "h", name: "Housekeeping", role: "housekeeping", spreadsheetId: "sheet-house" },
          { id: "a", name: "Adjudicator", role: "adjudicator", spreadsheetId: "sheet-adj" },
        ],
        drive: [
          { id: "d", name: "Submissions", folderId: "folder-panel" },
          { id: "drive-records", name: "Applicant Records", folderId: records },
        ],
        fieldDest: {
          score: "drive:Submissions|sheet:Adjudicator:Score Link",
          bio: bioDest
            ?? "drive:Submissions|drive:Applicant Records|sheet:Housekeeping:Bio Link|sheet:Adjudicator:Bio Link",
          files: "sheet:Adjudicator:Files",
        },
      },
    }),
  );
  try {
    const result = spawnSync("php", ["tests/support/php-blind-bio.php", file, mode], {
      encoding: "utf8",
      timeout: 10000,
    });
    assert.equal(result.status, 0, `${result.stdout}\n${result.stderr}`);
    return JSON.parse(result.stdout);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

const bioParents = (out) => out.drive.filter(([, name]) => name === "bio.pdf").map(([parent]) => parent);

test("blind submit strips an old bio mapping from panel folder and adjudicator sheet", () => {
  const out = blindBio("submit");
  assert.equal(out.error, null);
  assert.deepEqual(bioParents(out), ["folder-records/app-1"]);
  const adjudicator = JSON.stringify(out.rows.filter(([id]) => id === "sheet-adj"));
  assert.ok(!adjudicator.includes("file-2"), adjudicator);
  assert.ok(!adjudicator.includes("folder-records"), adjudicator);
});

test("blind retry strips the panel folder and refuses when no safe folder is set", () => {
  assert.deepEqual(bioParents(blindBio("retry")), ["folder-records/app-1"]);
  for (const records of ["", "folder-panel"]) {
    const out = blindBio("retry", { records });
    assert.deepEqual(out.drive, []);
    assert.match(out.error, /bio/i);
  }
});

test("blind definitions are saved without panel bio destinations", () => {
  assert.equal(blindBio("save").bio, "drive:Applicant Records|sheet:Housekeeping:Bio Link");
});

test("test mode keeps a safe blind bio writable", () => {
  const out = blindBio("submit", { testMode: true });
  assert.equal(out.error, null);
  assert.equal(bioParents(out).length, 1);
});

test("a non-blind portal keeps its bio mapping", () => {
  const out = blindBio("submit", { anonymize: false, bioDest: "drive:Submissions|sheet:Adjudicator:Bio Link" });
  assert.deepEqual(bioParents(out), ["folder-panel/app-1"]);
  assert.match(JSON.stringify(out.rows), /file-2/);
});
