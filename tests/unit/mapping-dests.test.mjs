/** Applicant source enumeration → persisted mapping → production sheet cells. */
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import test from "node:test";
import {
  defaultFieldDest,
  flattenMappableFields,
  genericStarterTemplate,
  keepBiosPrivate,
  normalizeLoaded,
  toggleSheetDest,
} from "../../src/wizard/definitionModel.js";

const root = process.cwd();
const applicant = {
  sub_title: "Mx",
  sub_name: "  Zoë O’Connor  ",
  sub_email: "Zoe+Applicant@Example.org",
  sub_inst_affil: " École & Universität ",
  sub_address_first_part: "001 Main St\nApt 02",
  sub_city: "Montréal",
  sub_country: "CA",
  sub_state: "Québec",
  sub_zip: "00102",
  sub_phone: "+01 (020) 003-004 ext. 05",
};

function fixture(t) {
  const dir = mkdtempSync(path.join(tmpdir(), "dg-mapping-"));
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

test("every rendered applicant control has an independently selectable mapping source", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  const { html } = php("php-render-definition.php", [save("definition", definition)]);
  const renderedNames = [...html.matchAll(/<(?:input|select)\b[^>]*\bname="(sub_[^"]+)"/g)]
    .map((match) => match[1]);
  const sources = flattenMappableFields(definition.fields);
  assert.deepEqual(renderedNames.sort(), Object.keys(applicant).sort(), "all actual applicant renderer children");
  for (const name of renderedNames) {
    assert.ok(sources.some((source) => source.id === name), `${name} is available in Map`);
  }
});

test("selected applicant sources survive model binding and serialize exact sheet values", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  const sources = flattenMappableFields(definition.fields);
  definition.mapping.fieldDest = { applicant: defaultFieldDest(definition.fields[0], definition.mapping) };
  for (const source of sources.filter((source) => source.id !== "applicant")) {
    definition.mapping.fieldDest[source.id] = toggleSheetDest("", "Housekeeping", source.label);
  }
  const loaded = normalizeLoaded(JSON.parse(JSON.stringify(definition)));
  const named = php("php-sheet-headers.php", [
    "named",
    save("definition", loaded),
    save("row", applicant),
    "Housekeeping",
  ]);
  assert.equal(named.Applicant, applicant.sub_name, "legacy pack → Applicant remains a name alias");
  for (const [key, value] of Object.entries(applicant)) {
    const source = sources.find((field) => field.id === key);
    assert.ok(source, `${key} can be selected`);
    assert.equal(named[source.label], value, `${key} retains exact text`);
  }
  const headers = Object.keys(named).reverse();
  const cells = php("php-sheet-headers.php", [
    "cells",
    save("cells-definition", loaded),
    save("cells-row", applicant),
    "Housekeeping",
    save("headers", headers),
  ]);
  assert.deepEqual(cells, headers.map((header) => named[header]));
});

test("manual child mappings work without a legacy pack destination and do not leak into another sheet", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  definition.mapping.fieldDest = {
    sub_name: "sheet:Housekeeping:Name",
    sub_zip: "sheet:Housekeeping:Postal code",
    sub_phone: "sheet:Adjudicator:Contact",
  };
  const definitionFile = save("definition", definition);
  const rowFile = save("row", applicant);
  assert.deepEqual(php("php-sheet-headers.php", ["named", definitionFile, rowFile, "Housekeeping"]), {
    Name: applicant.sub_name,
    "Postal code": applicant.sub_zip,
  });
  assert.deepEqual(php("php-sheet-headers.php", ["named", definitionFile, rowFile, "Adjudicator"]), {
    Contact: applicant.sub_phone,
  });
});

test("supported scalar types preserve text, zero and false, consent persists, and unselected siblings stay empty", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  definition.fields = [
    { id: "short", type: "short_text" },
    { id: "long", type: "long_text" },
    { id: "email", type: "email" },
    { id: "phone", type: "phone" },
    { id: "zero", type: "short_text" },
    { id: "false_value", type: "short_text" },
    { id: "consent", type: "disclaimer", required: true },
    { id: "optional_consent", type: "disclaimer" },
    {
      id: "branch",
      type: "branch",
      options: [
        { id: "selected", label: "Selected", children: [{ id: "active", type: "short_text" }] },
        { id: "sibling", label: "Sibling", children: [{ id: "inactive", type: "short_text" }] },
      ],
    },
  ];
  definition.mapping.fieldDest = Object.fromEntries(
    flattenMappableFields(definition.fields)
      .map((field) => [field.id, `sheet:Housekeeping:${field.id}`]),
  );
  const { named, validated } = php("php-mapping-values.php", [
    save("definition", definition),
    save("submission", {
      values: {
        sub_short: "  École  ",
        sub_long: "line one\nline two",
        sub_email: "Exact+Tag@Example.org",
        sub_phone: "+01 002",
        sub_zero: 0,
        sub_false_value: false,
        sub_consent: "1",
        sub_branch: "selected",
        sub_active: "actual",
        sub_inactive: "must not persist",
      },
    }),
  ]);
  assert.equal(validated.values.consent, true);
  assert.equal(validated.values.optional_consent, false);
  assert.equal(validated.values.inactive, undefined);
  assert.deepEqual(named, {
    short: "  École  ",
    long: "line one\nline two",
    email: "Exact+Tag@Example.org",
    phone: "+01 002",
    zero: "0",
    false_value: "0",
    consent: "1",
    optional_consent: "0",
    branch: "selected",
    active: "actual",
    inactive: "",
  });
});

test("all supported upload types map exact stored links without losing original file metadata", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  definition.fields = ["file", "score_file", "recording_file", "bio_file"]
    .map((type) => ({ id: type, type, required: true }));
  definition.mapping.fieldDest = Object.fromEntries(definition.fields
    .map((field) => [field.id, `sheet:Housekeeping:${field.id}`]));
  const files = Object.fromEntries(definition.fields.map((field) => [field.id, {
    name: field.type === "recording_file" ? "Original Track 001.mp3" : "Original Résumé 001.pdf",
    contents: field.type === "recording_file" ? "ID3-original-test-audio" : "%PDF-original-test-file",
  }]));
  const drivePaths = Object.fromEntries(definition.fields.map((field) => [
    `${field.id}_link`,
    `https://drive.google.com/file/d/${field.id}_001/view?token=Original%2BToken`,
  ]));
  const { named, validated } = php("php-mapping-values.php", [
    save("definition", definition),
    save("submission", { files, drivePaths }),
  ]);
  for (const field of definition.fields) {
    assert.equal(named[field.id], drivePaths[`${field.id}_link`]);
    assert.equal(validated.files[field.id].name, files[field.id].name);
  }
});

test("nested applicant packs serialize child mappings and removing the pack retires those sources", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  const pack = definition.fields[0];
  definition.fields = [{
    id: "details",
    type: "group",
    children: [{
      id: "route",
      type: "branch",
      options: [{ id: "apply", label: "Apply", children: [pack] }],
    }],
  }];
  definition.mapping.fieldDest = { sub_phone: "sheet:Housekeeping:Phone" };
  const rowFile = save("row", applicant);
  assert.deepEqual(
    php("php-sheet-headers.php", [
      "named",
      save("nested", definition),
      rowFile,
      "Housekeeping",
    ]),
    { Phone: applicant.sub_phone },
  );
  definition.fields = [];
  assert.deepEqual(
    php("php-sheet-headers.php", [
      "cells",
      save("removed", definition),
      rowFile,
      "Housekeeping",
    ]),
    [],
    "orphaned child destinations do not expose applicant data",
  );
});

test("mapping receipt URLs preserves the original token and exact URL bytes", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  definition.mapping.fieldDest = { receiptUrl: "sheet:Housekeeping:Receipt" };
  const receiptUrl = "https://example.org/receipt/?token=Original%2BToken_001&application=0002#receipt";
  assert.deepEqual(
    php("php-sheet-headers.php", [
      "named",
      save("definition", definition),
      save("row", { receiptUrl }),
      "Housekeeping",
    ]),
    { Receipt: receiptUrl },
  );
});

test("Map renders every applicant child with its persisted sheet selection", async () => {
  const { createServer } = await import("vite");
  const server = await createServer({ server: { middlewareMode: true }, appType: "custom" });
  try {
    const { default: MapStep } = await server.ssrLoadModule("/src/wizard/steps/MapStep.svelte");
    const { render } = await server.ssrLoadModule("svelte/server");
    const definition = applicantDefinition();
    definition.mapping.fieldDest = Object.fromEntries(
      flattenMappableFields(definition.fields)
        .map((source) => [source.id, defaultFieldDest(source, definition.mapping)]),
    );
    const { body } = render(MapStep, {
      props: {
        definition,
        onChange() {},
        onContinue() {},
        onBack() {},
      },
    });
    for (const key of Object.keys(applicant)) {
      const id = `dg-map-${key}-sheet-sheet_housekeeping`;
      const input = body.match(new RegExp(`<input[^>]*id="${id}"[^>]*>`));
      assert.ok(input, `${key} has its own selectable checkbox`);
      assert.match(input[0], /\bchecked(?:[\s=>])/, `${key} restores the selected destination`);
    }
  } finally {
    await server.close();
  }
});

test("missing optional applicant values produce empty mapped cells without changing present zero strings", (t) => {
  const save = fixture(t);
  const definition = applicantDefinition();
  definition.mapping.fieldDest = {
    sub_inst_affil: "sheet:Housekeeping:Affiliation",
    sub_zip: "sheet:Housekeeping:Postal code",
  };
  assert.deepEqual(
    php("php-sheet-headers.php", [
      "named",
      save("definition", definition),
      save("row", { sub_zip: "0" }),
      "Housekeeping",
    ]),
    { Affiliation: "", "Postal code": "0" },
  );
});

test("a blind portal defaults the bio away from the panel folder and sheet", () => {
  const bio = { id: "bio", type: "bio_file", label: "Bio" };
  assert.equal(defaultFieldDest(bio, undefined, true), "drive:Applicant Records|sheet:Housekeeping:Bio Link");
  assert.equal(defaultFieldDest(bio, undefined), "drive:Submissions|sheet:Housekeeping:Bio Link");
});

function blindBio(
  t,
  mode,
  { anonymize = true, bioDest, records = "folder-records", testMode = false, panelName = "Submissions" } = {},
) {
  const definition = {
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
        { id: "d", name: panelName, folderId: "folder-panel" },
        { id: "drive-records", name: "Applicant Records", folderId: records },
      ],
      fieldDest: {
        score: "drive:Submissions|sheet:Adjudicator:Score Link",
        bio: bioDest
          ?? "drive:Submissions|drive:Applicant Records|sheet:Housekeeping:Bio Link|sheet:Adjudicator:Bio Link",
        files: "sheet:Adjudicator:Files",
      },
    },
  };
  return php("php-blind-bio.php", [fixture(t)("definition", definition), mode]);
}

const bioParents = (out) => out.drive.filter(([, name]) => name === "bio.pdf").map(([parent]) => parent);

test("blind submit strips an old bio mapping from panel folder and adjudicator sheet", (t) => {
  const out = blindBio(t, "submit");
  assert.equal(out.error, null);
  assert.deepEqual(bioParents(out), ["folder-records/app-1"]);
  const adjudicator = JSON.stringify(out.rows.filter(([id]) => id === "sheet-adj"));
  assert.ok(!adjudicator.includes("file-2"), adjudicator);
  assert.ok(!adjudicator.includes("folder-records"), adjudicator);
});

test("blind retry strips the panel folder and refuses when no safe folder is set", (t) => {
  assert.deepEqual(bioParents(blindBio(t, "retry")), ["folder-records/app-1"]);
  for (const records of ["", "folder-panel"]) {
    const out = blindBio(t, "retry", { records });
    assert.deepEqual(out.drive, []);
    assert.match(out.error, /bio/i);
  }
});

test("blind definitions are saved without panel bio destinations", (t) => {
  assert.equal(blindBio(t, "save").bio, "drive:Applicant Records|sheet:Housekeeping:Bio Link");
});

test("test mode keeps a safe blind bio writable", (t) => {
  const out = blindBio(t, "submit", { testMode: true });
  assert.equal(out.error, null);
  assert.equal(bioParents(out).length, 1);
});

test("a non-blind portal keeps its bio mapping", (t) => {
  const out = blindBio(t, "submit", { anonymize: false, bioDest: "drive:Submissions|sheet:Adjudicator:Bio Link" });
  assert.deepEqual(bioParents(out), ["folder-panel/app-1"]);
  assert.match(JSON.stringify(out.rows), /file-2/);
});

test("the panel folder id or name never receives a blind bio on submit or retry", (t) => {
  for (const options of [{ records: "folder-panel" }, { panelName: "Applicant Records" }]) {
    const saved = blindBio(t, "save", options).bio;
    for (const mode of ["submit", "retry"]) {
      for (const bioDest of [undefined, saved]) {
        const out = blindBio(t, mode, { ...options, bioDest });
        assert.deepEqual(bioParents(out), [], `${mode} ${JSON.stringify(options)}`);
        assert.match(out.error, /bio/i);
      }
    }
  }
});

const PANEL_ID = "folder-panel-000000000000";

async function renderMap({ panelName = "Submissions", records, bioDest, anonymize = true } = {}) {
  const definition = normalizeLoaded({
    fields: [
      { id: "bio", type: "bio_file", label: "Biography" },
      { id: "score", type: "score_file", label: "Score" },
    ],
    options: { anonymize },
    mapping: {
      drive: [
        { id: "d", name: panelName, folderId: PANEL_ID },
        ...(records === undefined ? [] : [{ id: "r", name: "Applicant Records", folderId: records }]),
      ],
      fieldDest: {
        bio: bioDest ?? "drive:Applicant Records|sheet:Housekeeping:Bio Link",
        score: `drive:${panelName}|sheet:Housekeeping:Score Link`,
      },
    },
  });
  const { createServer } = await import("vite");
  const server = await createServer({ server: { middlewareMode: true }, appType: "custom" });
  try {
    const { default: MapStep } = await server.ssrLoadModule("/src/wizard/steps/MapStep.svelte");
    const { render } = await server.ssrLoadModule("svelte/server");
    const { body } = render(MapStep, { props: { definition, onChange() {}, onContinue() {}, onBack() {} } });
    const bioRow = body.split("data-mapped=").find((part) => part.includes("Biography"));
    return {
      body,
      bioMapped: bioRow.startsWith("\"true\""),
      checked: (id) => /\bchecked(?:[\s=>/])/.test(body.match(new RegExp(`<input[^>]*id="${id}"[^>]*>`))?.[0] ?? ""),
    };
  } finally {
    await server.close();
  }
}

test("Map warns when the private folder is the panel folder", async () => {
  const map = await renderMap({ records: PANEL_ID });
  assert.match(map.body, /panelist files go to/);
  assert.equal(map.bioMapped, false);
});

test("Map warns when the submissions card takes the private name", async () => {
  const map = await renderMap({ panelName: "Applicant Records" });
  assert.match(map.body, /Rename the submissions folder/);
  assert.equal(map.bioMapped, false);
  assert.doesNotMatch(map.body.match(/<input[^>]*id="dg-dest-records-id"[^>]*>/)[0], new RegExp(PANEL_ID));
});

test("Map does not count a bio as mapped while the private folder is unset", async () => {
  const map = await renderMap();
  assert.match(map.body, /Bio uploads are refused until/);
  assert.equal(map.bioMapped, false);
  assert.equal((await renderMap({ records: "folder-records-0000000000" })).bioMapped, true);
});

test("Map shows where a saved panel bio mapping will really go", async () => {
  const map = await renderMap({
    records: "folder-records-0000000000",
    bioDest: "drive:Submissions|sheet:Housekeeping:Bio Link|sheet:Adjudicator:Bio Link",
  });
  assert.equal(map.checked("dg-map-bio-drive"), true);
});

test("what the wizard saves for a blind portal drops panel bio destinations", () => {
  const definition = {
    fields: [{ id: "bio", type: "bio_file", label: "Biography" }],
    options: {},
    mapping: { fieldDest: { bio: "drive:Submissions|sheet:Housekeeping:Bio Link|sheet:Adjudicator:Bio Link" } },
  };
  assert.equal(
    keepBiosPrivate(definition, { anonymize: true }).mapping.fieldDest.bio,
    "drive:Applicant Records|sheet:Housekeeping:Bio Link",
  );
  assert.equal(keepBiosPrivate(definition, { anonymize: false }), definition);
});
test("Map summary names the private folder for blind bios only", async () => {
  assert.match((await renderMap()).body, /Bios: <strong>Applicant Records/);
  assert.doesNotMatch((await renderMap({ anonymize: false })).body, /Bios:/);
});
