/**
 * Receipt URL carries only app id + HMAC. Mailer interpolates closed tokens.
 */
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import test from "node:test";

const root = process.cwd();
const harness = path.join(root, "tests/support/php-receipt.php");
const pipelineHarness = path.join(root, "tests/support/php-submit-pipeline.php");
const definition = path.join(
  root,
  "tests/fixtures/portals/herbolzheimer.definition.json",
);
const submission = path.join(
  root,
  "tests/fixtures/portals/herbolzheimer.submission.json",
);
const artifactDir = path.join(root, "tests/.artifacts/receipt");

/**
 * @param {string[]} args
 * @param {NodeJS.ProcessEnv} [envOverride]
 */
function runReceipt(args, envOverride = {}) {
  const r = spawnSync("php", [harness, ...args], {
    encoding: "utf8",
    env: { ...process.env, DG_TEST_MODE: "1", ...envOverride },
  });
  return {
    code: r.status,
    out: (r.stdout || "") + (r.stderr || ""),
    stdout: r.stdout || "",
  };
}

function parseJson(text) {
  const start = text.indexOf("{") === -1 ? text.indexOf("[") : text.indexOf("{");
  assert.notEqual(start, -1, `no JSON in: ${text}`);
  return JSON.parse(text.slice(start));
}

/**
 * @param {string} name
 * @param {unknown} data
 */
function writeJson(name, data) {
  const dest = path.join(artifactDir, name);
  fs.mkdirSync(path.dirname(dest), { recursive: true });
  fs.writeFileSync(dest, `${JSON.stringify(data, null, 2)}\n`);
  return dest;
}

function details(input) {
  const r = runReceipt(["details", writeJson("detail-scenario.json", input)]);
  assert.equal(r.code, 0, r.out);
  return parseJson(r.stdout);
}
function historicSnapshot(fields = []) {
  return {
    version: 1,
    partial: true,
    identity: { applicantName: "Alice Secret", email: "alice.secret@example.com" },
    source: { kind: "historic-csv", sha256: "a".repeat(64) },
    fields,
  };
}
const answer = (id, type, value, label = id) => ({ id, type, value, label });
const flatten = (nodes) => nodes.flatMap((node) => [node, ...flatten(node.children || [])]);

test("production submission preserves all actual input types and original active answers", () => {
  const def = JSON.parse(fs.readFileSync(definition, "utf8"));
  def.title = "Original portal title";
  def.options.anonymizeApiKey = "SECRET_CONFIG";
  def.fields.push(
    { id: "notes", type: "long_text", label: "Original notes" },
    { id: "other_email", type: "email", label: "Other email" },
    { id: "other_phone", type: "phone", label: "Other phone" },
    { id: "empty", type: "short_text", label: "Optional empty" },
    { id: "zero", type: "short_text", label: "Zero" },
    { id: "false_value", type: "short_text", label: "False" },
    {
      id: "agree",
      type: "disclaimer",
      label: "Consent wording",
      text: "Original detailed consent <b>terms</b>",
      required: true,
    },
    { id: "unchecked", type: "disclaimer", label: "Optional checkbox" },
    { id: "extra", type: "file", label: "Attachment" },
    { id: "bio", type: "bio_file", label: "Biography" },
    { id: "no_upload", type: "file", label: "Optional upload" },
    {
      id: "choice",
      type: "branch",
      label: "Category",
      options: [
        {
          id: "papers",
          label: "Original branch label",
          children: [
            { id: "abstract", type: "long_text", label: "Paper abstract" },
            {
              id: "nested",
              type: "branch",
              label: "Nested category",
              options: [
                { id: "talk", label: "Talk", children: [{ id: "duration", type: "short_text", label: "Duration" }] },
                {
                  id: "poster",
                  label: "Poster",
                  children: [{ id: "hidden_nested", type: "short_text", label: "Hidden" }],
                },
              ],
            },
          ],
        },
        {
          id: "scores",
          label: "Inactive",
          children: [{ id: "hidden", type: "short_text", label: "Hidden", required: true }],
        },
      ],
    },
    { id: "static", type: "static_html", html: "not an answer" },
  );
  const sub = JSON.parse(fs.readFileSync(submission, "utf8"));
  sub.legalDisclaimers = [{ id: "site_terms", text: "Original site terms" }];
  sub.values.sub_site_terms = "on";
  Object.assign(sub.values, {
    sub_notes: "<script>hostile()</script>\nSecond line",
    sub_other_email: "other@example.org",
    sub_other_phone: "0044 (0)20 0000 ext. 007",
    sub_phone: "+49 (0)30 0000 x0",
    sub_zip: "00100",
    sub_inst_affil: "",
    sub_empty: "",
    sub_zero: "0",
    sub_false_value: false,
    sub_agree: "on",
    sub_choice: "papers",
    sub_abstract: "Original abstract",
    sub_nested: "talk",
    sub_duration: "0",
    sub_hidden: "INACTIVE_SECRET",
    sub_hidden_nested: "INACTIVE_SECRET",
    nonce: "NONCE_SECRET",
    apiKey: "POST_SECRET",
  });
  sub.files.extra = { name: "../original.txt", contents: "submitted attachment" };
  sub.files.bio = { name: "bio.pdf", contents: "%PDF original biography" };
  const r = spawnSync("php", [
    pipelineHarness,
    writeJson("all-types-def.json", def),
    writeJson("all-types-sub.json", sub),
    artifactDir,
    "25657",
  ], {
    encoding: "utf8",
    env: { ...process.env, DG_TEST_MODE: "1" },
  });
  assert.equal(r.status, 0, r.stdout + r.stderr);
  const record = parseJson(r.stdout).receipt_record;
  const byId = Object.fromEntries(flatten(record.snapshot.fields).map((n) => [n.id, n]));
  for (
    const [id, value] of Object.entries({
      sub_phone: "+49 (0)30 0000 x0",
      other_phone: "0044 (0)20 0000 ext. 007",
      sub_zip: "00100",
      sub_inst_affil: "",
      empty: "",
      zero: "0",
      false_value: false,
      agree: true,
      unchecked: false,
      duration: "0",
    })
  ) {
    assert.equal(byId[id].value, value, id);
  }
  assert.equal(byId.choice.displayValue, "Original branch label");
  assert.equal(byId.nested.displayValue, "Talk");
  assert.equal(byId.site_terms.value, true);
  assert.equal(byId.site_terms.label, "Original site terms");
  assert.equal(byId.agree.text, "Original detailed consent <b>terms</b>");
  assert.equal(byId.hidden, undefined);
  assert.equal(byId.hidden_nested, undefined);
  assert.equal(byId.static, undefined);
  assert.deepEqual(byId.extra.value, { uploaded: true, filename: "original.txt", bytes: 20 });
  assert.equal(byId.bio.value.uploaded, true);
  assert.deepEqual(byId.no_upload.value, { uploaded: false });
  assert.doesNotMatch(JSON.stringify(record.snapshot), /SECRET|tmp_name|contents|"path"|nonce|apiKey/);
  const restored = runReceipt(["render-record", writeJson("complete-record.json", record)]);
  assert.equal(restored.code, 0, restored.out);
  const view = parseJson(restored.stdout);
  assert.deepEqual(view.record.snapshot, record.snapshot);
  assert.match(view.html, /Original portal title/);
  assert.match(view.html, /Original notes/);
  assert.match(view.html, /&lt;script&gt;hostile\(\)&lt;\/script&gt;/);
  assert.doesNotMatch(view.html, /<script>|INACTIVE_SECRET|missing-details/);
  assert.match(view.html, /Original detailed consent &lt;b&gt;terms&lt;\/b&gt;/);
  assert.match(view.html, /Optional checkbox<\/dt><dd>No<\/dd>/);
  assert.doesNotMatch(view.html, /<style/);
  writeJson("complete-view.json", view);
  const repeated = runReceipt(["render-record", writeJson("repeat-record.json", record), "repeat"]);
  assert.equal(repeated.code, 0, repeated.out);
  assert.deepEqual(parseJson(repeated.stdout).record, record);
});

test("validated text rejects compound values instead of silently discarding submitted answers", () => {
  const def = { title: "Input validation", fields: [{ id: "answer", label: "Answer", type: "short_text" }] };
  const r = spawnSync("php", [
    pipelineHarness,
    writeJson("compound-def.json", def),
    writeJson("compound-sub.json", { values: { sub_answer: ["unexpected"] } }),
    artifactDir,
    "25657",
  ], {
    encoding: "utf8",
    env: { ...process.env, DG_TEST_MODE: "1" },
  });
  assert.equal(r.status, 1);
  assert.equal(parseJson(r.stderr).code, "dg_submission_invalid");
});

test("an optional applicant pack retains every blank control without inventing an email", () => {
  const def = {
    title: "Optional applicant",
    fields: [{ id: "applicant", label: "Applicant", type: "applicant_pack" }],
  };
  const r = spawnSync("php", [
    pipelineHarness,
    writeJson("optional-pack-def.json", def),
    writeJson("optional-pack-sub.json", { values: {} }),
    artifactDir,
    "25657",
  ], {
    encoding: "utf8",
    env: { ...process.env, DG_TEST_MODE: "1" },
  });
  assert.equal(r.status, 0, r.stdout + r.stderr);
  const nodes = parseJson(r.stdout).receipt_record.snapshot.fields[0].children;
  for (const node of nodes) assert.equal(node.value, "", node.id);
  assert.deepEqual(nodes.map((node) => node.id), [
    "sub_title",
    "sub_name",
    "sub_email",
    "sub_inst_affil",
    "sub_address_first_part",
    "sub_city",
    "sub_country",
    "sub_state",
    "sub_zip",
    "sub_phone",
  ]);
});

test("historic enrichment preserves canonical receipt, URL and bearer across fresh processes", () => {
  const snapshot = historicSnapshot([
    answer("work", "short_text", "Original work"),
    answer("multi", "multiselect", ["0", "first", "second"]),
    answer("unchecked", "checkbox", false),
    answer("accepted", "consent", true),
    answer("file", "file", {
      uploaded: true,
      filename: "score.pdf",
      url: "https://drive.google.com/file/d/original/view?usp=sharing",
    }),
  ]);
  const result = details({ attempts: [{ snapshot }, { snapshot }] });
  assert.deepEqual(result.attempts, [true, true]);
  assert.equal(result.canonical_unchanged, true);
  assert.equal(result.url_unchanged, true);
  assert.deepEqual(result.record.snapshot, snapshot);
  assert.match(result.html, /0, first, second/);
  assert.match(result.html, /permission required/);
  assert.match(result.html, /Contact details/);
  assert.match(result.html, /phone/);
  const restored = details({ restore: result.options });
  assert.deepEqual(restored.record.snapshot, snapshot);
  const changed = structuredClone(snapshot);
  changed.fields[0].value = "Changed work";
  const conflict = details({ attempts: [{ snapshot }, { snapshot: changed }] });
  assert.deepEqual(conflict.attempts, [true, false]);
  assert.equal(conflict.record.snapshot.fields[0].value, "Original work");
});

for (const override of [{ appId: "wrong" }, { token: "wrong" }, { portalId: 99 }]) {
  test(`historic enrichment rejects mismatched identity ${JSON.stringify(override)}`, () => {
    const result = details({ attempts: [{ snapshot: historicSnapshot(), ...override }] });
    assert.deepEqual(result.attempts, [false]);
    assert.equal(result.writes, false);
  });
}

test("wrong portal never renders an otherwise valid bearer", () => {
  const result = details({ renderPortal: 99 });
  assert.match(result.html, /invalid/i);
  assert.doesNotMatch(result.html, /Alice Secret/);
});

test("enrichment rejects identity changes, malformed fields, secrets and unsafe upload URLs", () => {
  const valid = historicSnapshot();
  const wrongIdentity = structuredClone(valid);
  wrongIdentity.identity.email = "another@example.com";
  const malicious = [
    wrongIdentity,
    { ...valid, version: 2 },
    { ...valid, nonce: "secret" },
    { ...valid, fields: [answer("file", "file", { uploaded: true, path: "/tmp/private" })] },
    ...[
      "javascript:alert(1)",
      "https://evil.example/score",
      "https://drive.google.com.evil.example/file",
      "https://user:pass@drive.google.com/file",
      "https://drive.google.com/file?access_token=secret",
    ].map((url) => ({ ...valid, fields: [answer("file", "file", { uploaded: true, url })] })),
  ];
  const result = details({ attempts: malicious.map((snapshot) => ({ snapshot })) });
  assert.deepEqual(result.attempts, malicious.map(() => false));
  assert.equal(result.writes, false);
});

for (const race of ["revoke", "identity"]) {
  test(`enrichment cannot expose details after concurrent ${race}`, () => {
    const result = details({
      attempts: [{ snapshot: historicSnapshot([answer("work", "short_text", "Original private work")]), race }],
    });
    assert.deepEqual(result.attempts, [false]);
    assert.doesNotMatch(result.html, /Original private work/);
  });
}

test("native snapshots cannot be replaced by enrichment", () => {
  const native = { ...historicSnapshot([answer("work", "short_text", "First issuance")]), partial: false };
  delete native.source;
  const result = details({ native, attempts: [{ snapshot: historicSnapshot() }] });
  assert.deepEqual(result.attempts, [false]);
  assert.deepEqual(result.record.snapshot, native);
  assert.equal(result.canonical_unchanged, true);
});

test("a receipt remains authorized after a fresh process reads its saved record", () => {
  const issued = runReceipt(["lifetime", "rotate"]);
  assert.equal(issued.code, 0, issued.out);
  const record = writeJson("saved-record.json", parseJson(issued.stdout).saved_record);
  const restored = runReceipt(["restore-record", record]);
  assert.equal(restored.code, 0, restored.out);
  assert.equal(parseJson(restored.stdout).authorized, true);
});

test("concurrent receipt issuance keeps the winning stored bearer and URL", () => {
  const { code, out, stdout } = runReceipt(["concurrent-issuance"]);
  assert.equal(code, 0, out);
  assert.deepEqual(parseJson(stdout), {
    winning_bearer_preserved: true,
    url_uses_winning_bearer: true,
    winning_bearer_authorized: true,
  });
});

for (const scenario of ["rotate", "repeat-store"]) {
  test(`issued receipt survives signing-key rotation (${scenario})`, () => {
    const { code, out, stdout } = runReceipt(["lifetime", scenario]);
    assert.equal(code, 0, out);
    const result = parseJson(stdout);
    assert.equal(result.authorized, true, "original bearer remains authorized");
    assert.match(result.html, /Alice Secret/);
    assert.equal(result.url_unchanged, true, "published URL remains unchanged");
    assert.equal(result.token_unchanged, true, "stored issuance remains authoritative");
  });
}

for (const keyState of ["rotated", "same-key"]) {
  for (const scenario of ["delete", "revoke", "replace", "missing-token", "wrong-app", "cross-app", "tamper"]) {
    test(`receipt rejects unauthorized access (${keyState}, ${scenario})`, () => {
      const { code, out, stdout } = runReceipt(["lifetime", scenario, keyState]);
      assert.equal(code, 0, out);
      const result = parseJson(stdout);
      assert.equal(result.authorized, false);
      assert.doesNotMatch(result.html, /Alice Secret|alice\.secret@example\.com/);
      assert.match(result.html, /invalid|not found/i);
    });
  }
}

test("receipt issuance reports failed durable persistence", () => {
  const { code, out, stdout } = runReceipt(["persistence-failure"]);
  assert.equal(code, 0, out);
  assert.equal(parseJson(stdout).rejected, true, "must not issue an unreadable receipt");
});

test("receipt URL from builder has no email= or name=", () => {
  const { code, out, stdout } = runReceipt(["url", "25657", "dg_no_pii"]);
  assert.equal(code, 0, out);
  const data = parseJson(stdout);
  const url = String(data.url || "");
  assert.match(url, /dg-receipt=1/);
  assert.match(url, /(?:\?|&)app=dg_no_pii(?:&|$)/);
  assert.match(url, /(?:\?|&)t=[0-9a-f]{32,}/i);
  assert.doesNotMatch(url, /email=/i);
  assert.doesNotMatch(url, /name=/i);
  assert.doesNotMatch(url, /work_title=/i);
});

test("HMAC mismatch does not render stored identity", () => {
  const { code, out, stdout } = runReceipt([
    "render",
    "dg_hmac_mismatch",
    "bad",
    "Alice Secret",
    "alice.secret@example.com",
  ]);
  assert.equal(code, 0, out);
  const html = String(parseJson(stdout).html || "");
  assert.match(html, /dg-receipt/);
  assert.doesNotMatch(html, /Alice Secret/);
  assert.doesNotMatch(html, /alice\.secret@example\.com/i);
  assert.match(html, /invalid|not found|expired/i);
});

test("matching HMAC renders stored applicant name", () => {
  const { code, out, stdout } = runReceipt([
    "render",
    "dg_hmac_ok",
    "good",
    "Alice Secret",
    "alice.secret@example.com",
  ]);
  assert.equal(code, 0, out);
  const html = String(parseJson(stdout).html || "");
  assert.match(html, /Alice Secret/);
  assert.match(html, /alice\.secret@example\.com/i);
  assert.match(html, /dg_hmac_ok/);
});

test("mailer interpolates {{$receiptLink}} and {{receipt_url}} aliases", () => {
  const templateFile = writeJson("template.json", {
    template: "Hello {{applicant_name}}. Link A {{$receiptLink}} Link B {{receipt_url}} for {{portal_title}}.",
  });
  const tokensFile = writeJson("tokens.json", {
    applicant_name: "John Doe",
    portal_title: "2027 Call for Scores and Papers",
    receipt_url: "http://localhost:10033/portal/25657?dg-receipt=1&app=dg_x&t=abc",
  });
  const { code, out, stdout } = runReceipt([
    "interpolate",
    templateFile,
    tokensFile,
  ]);
  assert.equal(code, 0, out);
  const result = String(parseJson(stdout).result || "");
  assert.match(result, /Hello John Doe/);
  assert.match(result, /2027 Call for Scores and Papers/);
  assert.equal(
    (result.match(/dg-receipt=1&app=dg_x&t=abc/g) || []).length,
    2,
    result,
  );
});

test("pipeline receipt URL and mail body omit email query args", () => {
  const env = { ...process.env, DG_TEST_MODE: "1" };
  const r = spawnSync(
    "php",
    [pipelineHarness, definition, submission, artifactDir, "herbolzheimer-receipt"],
    { encoding: "utf8", env },
  );
  const text = (r.stdout || "") + (r.stderr || "");
  assert.equal(r.status, 0, text);
  const data = parseJson(text);
  const url = String(data.receipt_url || data.row?.receiptUrl || "");
  assert.ok(url, `expected receipt url, got ${JSON.stringify(data.row)}`);
  assert.doesNotMatch(url, /email=/i);
  assert.doesNotMatch(url, /name=/i);
  assert.match(url, /dg-receipt=1/);
  assert.ok(data.mailPath && fs.existsSync(data.mailPath), "mail capture");
  const mail = JSON.parse(fs.readFileSync(data.mailPath, "utf8"));
  const blob = `${mail.subject || ""}\n${mail.body || ""}\n${JSON.stringify(mail.tokens || {})}`;
  assert.match(blob, /dg-receipt=1/);
  assert.doesNotMatch(blob, /email=/i);
  assert.equal(data.row?.email, "applicant@example.com");
  const snapshot = data.receipt_record?.snapshot;
  assert.equal(snapshot?.version, 1, "receipt persists original submission details");
  assert.equal(snapshot.partial, false);
  assert.equal(snapshot.fields[0].children.find((f) => f.id === "sub_phone").value, "+1-919-555-0100");
  assert.equal(snapshot.fields[1].children[0].value, "Symphony No. 1");
  assert.equal(snapshot.fields[1].children[1].value.uploaded, true);
  assert.match(String(data.row?.dateReceived || ""), /[A-Za-z]{3} \d{2}, \d{4}/);
});
