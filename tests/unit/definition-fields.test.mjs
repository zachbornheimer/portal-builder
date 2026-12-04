import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, writeFileSync, rmSync, chmodSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const root = fileURLToPath(new URL('../../', import.meta.url));
const cli = path.join(root, 'scripts/definition-fields.mjs');
const harness = path.join(root, 'tests/support/php-render-definition.php');
const applicant = { version: 1, fields: [{ id: 'applicant', type: 'applicant_pack' }] };
const applicantNames = [
  'sub_address_first_part', 'sub_city', 'sub_country', 'sub_email', 'sub_inst_affil',
  'sub_name', 'sub_phone', 'sub_state', 'sub_title', 'sub_zip',
];
const usage = 'Usage: mise run test:definition-fields -- <definition.json>\n';

function fixture(t, value) {
  const dir = mkdtempSync(path.join(tmpdir(), 'dg-definition-fields-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  const file = path.join(dir, 'definition with spaces.json');
  writeFileSync(file, typeof value === 'string' ? value : JSON.stringify(value));
  return file;
}

function run(args, env = process.env) {
  return spawnSync(process.execPath, [cli, ...args], {
    encoding: 'utf8', env, cwd: tmpdir(), timeout: 10_000,
  });
}

function succeeds(result, names) {
  assert.ifError(result.error);
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stderr, '');
  assert.equal(result.stdout, names.length ? `${names.join('\n')}\n` : '');
}

function fails(result, message) {
  assert.equal(result.status, 1);
  assert.equal(result.stdout, '');
  assert.equal(result.stderr, `definition-fields: ${message}\n`);
}

for (const mapping of [undefined, {}, { fieldDest: {} }]) {
  test(`applicant-only inventory is exact with mapping ${JSON.stringify(mapping)}`, (t) => {
    const definition = { ...applicant, ...(mapping === undefined ? {} : { mapping }) };
    assert.equal(JSON.stringify(definition).includes('phone'), false);
    succeeds(run([fixture(t, definition)]), applicantNames);
  });
}

test('applicant inventory agrees with required and optional PHP validation keys', (t) => {
  const result = spawnSync('php', ['-r', `require $argv[1]; echo json_encode(array_merge(Portal_Submission_Field_Rules::APPLICANT_PACK_REQUIRED, Portal_Submission_Field_Rules::APPLICANT_PACK_OPTIONAL));`,
    path.join(root, 'includes/Submission/class-portal-submission-field-rules.php')], { encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
  succeeds(run([fixture(t, applicant)]), [...new Set(JSON.parse(result.stdout))].sort());
});

test('nested hidden branches include dynamic controls and staging, not structural or static names', (t) => {
  const definition = { version: 1, fields: [{ id: 'outer', type: 'group', children: [
    { id: 'notice', type: 'static_html', html: '<p name="not_a_control">name="sub_phone" &lt;input name="fake"&gt;</p><!-- <input name="comment"> -->' },
    { id: 'sub_custom_42', type: 'short_text', label: '<input name="label_fake">' },
    { id: 'route', type: 'branch', options: [
      { id: 'a', label: 'A', children: [{ id: 'inner', type: 'group', children: [
        { id: 'description_9', type: 'long_text' }, { id: 'upload_7', type: 'file' },
      ] }] },
      { id: 'b', label: 'B', children: [{ id: 'nested_route', type: 'branch', options: [
        { id: 'yes', label: 'Yes', children: [{ id: 'contact_5', type: 'email' }] },
        { id: 'no', label: 'No', children: [{ id: 'consent', type: 'disclaimer', label: 'Agree' }] },
      ] }] },
    ] },
  ] }] };
  const file = fixture(t, definition);
  const rendered = spawnSync('php', [harness, file], { encoding: 'utf8' });
  assert.equal(rendered.status, 0, rendered.stderr);
  const { html } = JSON.parse(rendered.stdout);
  assert.match(html, /data-dg-branch-option="a" hidden/);
  assert.match(html, /data-dg-branch-option="b" hidden/);
  assert.equal([...html.matchAll(/name="sub_route"/g)].length, 2);
  assert.match(html, /<textarea[^>]+name="sub_description_9"/);
  assert.match(html, /type="hidden" name="sub_upload_7_staged"/);
  succeeds(run([file]), [
    'sub_consent', 'sub_contact_5', 'sub_custom_42', 'sub_description_9',
    'sub_nested_route', 'sub_route', 'sub_upload_7', 'sub_upload_7_staged',
  ]);
});

test('without applicant_pack no applicant children leak from renderer source', (t) => {
  succeeds(run([fixture(t, { fields: [{ id: 'piece', type: 'short_text' }] })]), ['sub_piece']);
});

test('successfully rendered static content has a genuinely empty inventory', (t) => {
  succeeds(run([fixture(t, { fields: [{ id: 'notice', type: 'static_html', html: '<p>Info</p>' }] })]), []);
});

test('deterministic defaults include requested anonymize acknowledgment but no live legal controls', (t) => {
  succeeds(run([fixture(t, { ...applicant, options: { anonymize: true } })]),
    [...applicantNames, 'sub_anonymize_ack'].sort());
});

test('help explains the render-time and site-context boundaries', () => {
  const result = run(['--help']);
  assert.equal(result.status, 0);
  assert.equal(result.stderr, '');
  assert.equal(result.stdout, `${usage}\nPrint distinct decoded input, select, and textarea names, sorted one per line.\nOffline render-time inventory across all emitted branches, including hidden panels.\nUses deterministic test/default site context, not a live site's configured legal disclaimers.\nNot a browser's active successful-control set; says nothing about persistence or mapping.\nRequires Node.js, PHP CLI, and PHP DOM. Accepts one raw definition JSON document.\n`);
});

test('missing and extra arguments do not choose a default portal', () => {
  for (const args of [[], ['one', 'two']]) {
    const result = run(args);
    assert.equal(result.status, 1);
    assert.equal(result.stdout, '');
    assert.equal(result.stderr, `definition-fields: expected one definition JSON path\n${usage}`);
  }
});

test('missing and directory paths fail with actionable diagnostics', (t) => {
  const file = fixture(t, applicant);
  fails(run([`${file}.missing`]), `unreadable definition "${file}.missing" (ENOENT)`);
  fails(run([path.dirname(file)]), `definition path is not a file: "${path.dirname(file)}"`);
});

for (const [name, value, diagnostic] of [
  ['invalid JSON', '{', 'dg_definition_invalid_json: Definition is not valid JSON.'],
  ['invalid schema', {}, 'dg_definition_fields: fields must be an array.'],
  ['invalid field', { fields: [{ id: 'x', type: 'bogus' }] }, 'dg_definition_field_type: Unknown field type "bogus" on x.'],
  ['empty render', { fields: [] }, 'empty render'],
  ['test wrapper instead of raw definition', { definition: applicant, legalDisclaimers: [] }, 'dg_definition_fields: fields must be an array.'],
]) {
  test(`${name} prints no successful inventory`, (t) => {
    fails(run([fixture(t, value)]), `renderer failed: ${diagnostic}`);
  });
}

test('unreadable definition fails without output', {
  skip: process.getuid?.() === 0 || process.platform === 'win32'
    ? 'POSIX file permissions must restrict the current user' : false,
}, (t) => {
  const file = fixture(t, applicant);
  chmodSync(file, 0o000);
  fails(run([file]), `unreadable definition "${file}" (EACCES)`);
});

test('PHP execution errors report the process cause, not missing installation', {
  skip: process.platform === 'win32'
    ? 'non-executable PATH entries do not yield EACCES on Windows' : false,
}, (t) => {
  const file = fixture(t, applicant);
  const dir = path.dirname(file);
  writeFileSync(path.join(dir, 'php'), 'not executable');
  fails(run([file], { ...process.env, PATH: dir }),
    'PHP renderer process failed (EACCES): spawnSync php EACCES');
});

test('unavailable PHP fails without an empty-success inventory', (t) => {
  const dir = path.dirname(fixture(t, applicant));
  fails(run([path.join(dir, 'definition with spaces.json')], { ...process.env, PATH: dir }),
    'could not invoke PHP renderer (ENOENT); install PHP CLI with DOM and ensure php is on PATH');
});

test('checked-in composite fixture works through the exact mise entrypoint', () => {
  const result = spawnSync('mise', ['run', 'test:definition-fields', '--', 'tests/fixtures/portals/call-for-scores.definition.json'], {
    cwd: root, encoding: 'utf8', timeout: 20_000, env: { ...process.env, MISE_QUIET: '1' },
  });
  succeeds(result, [
    ...applicantNames, 'sub_bio', 'sub_bio_staged', 'sub_category', 'sub_score_kind',
    'sub_poster_description', 'sub_poster_description_staged', 'sub_paper_title',
    'sub_paper_abstract', 'sub_paper_abstract_staged',
    ...['large', 'small', 'arrangement', 'first_takes', 'student'].flatMap((prefix) => [
      `sub_${prefix}_title`, `sub_${prefix}_score`, `sub_${prefix}_score_staged`,
      `sub_${prefix}_rec`, `sub_${prefix}_rec_staged`,
    ]),
  ].sort());
});
