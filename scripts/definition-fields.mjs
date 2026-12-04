import { spawnSync } from 'node:child_process';
import { accessSync, constants, statSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const usage = 'Usage: mise run test:definition-fields -- <definition.json>\n';
const help = `${usage}\nPrint distinct decoded input, select, and textarea names, sorted one per line.
Offline render-time inventory across all emitted branches, including hidden panels.
Uses deterministic test/default site context, not a live site's configured legal disclaimers.
Not a browser's active successful-control set; says nothing about persistence or mapping.
Requires Node.js, PHP CLI, and PHP DOM. Accepts one raw definition JSON document.
`;
const harness = fileURLToPath(new URL('../tests/support/php-render-definition.php', import.meta.url));

function renderControlNames(file) {
  try {
    accessSync(file, constants.R_OK);
    if (!statSync(file).isFile()) throw new Error(`definition path is not a file: "${file}"`);
  } catch (error) {
    if (error.code) throw new Error(`unreadable definition "${file}" (${error.code})`);
    throw error;
  }
  const result = spawnSync('php', [harness, file, '--control-names'], {
    encoding: 'utf8', timeout: 10_000, maxBuffer: 16 * 1024 * 1024,
  });
  if (result.error) {
    if (result.error.code === 'ENOENT') {
      throw new Error('could not invoke PHP renderer (ENOENT); install PHP CLI with DOM and ensure php is on PATH');
    }
    throw new Error(`PHP renderer process failed (${result.error.code}): ${result.error.message}`);
  }
  if (result.status !== 0) {
    throw new Error(`renderer failed: ${result.stderr.trim() || `exit ${result.status}, signal ${result.signal}`}`);
  }
  let rendered;
  try {
    rendered = JSON.parse(result.stdout);
  } catch {
    throw new Error('renderer returned invalid JSON');
  }
  if (!rendered || rendered.ok !== true || typeof rendered.html !== 'string' || rendered.html === '' ||
      !Array.isArray(rendered.controlNames) || !rendered.controlNames.every((name) => typeof name === 'string')) {
    throw new Error('renderer did not return a successful HTML control inventory');
  }
  return rendered.controlNames;
}

function printInventory(names) {
  const sorted = [...new Set(names)].sort();
  if (sorted.length) process.stdout.write(`${sorted.join('\n')}\n`);
}

const args = process.argv.slice(2);
try {
  if (args.length === 1 && ['--help', '-h'].includes(args[0])) {
    process.stdout.write(help);
  } else {
    if (args.length !== 1) throw new Error(`expected one definition JSON path\n${usage.trimEnd()}`);
    const names = renderControlNames(resolve(args[0]));
    printInventory(names);
  }
} catch (error) {
  process.stderr.write(`definition-fields: ${error.message}\n`);
  process.exitCode = 1;
}
