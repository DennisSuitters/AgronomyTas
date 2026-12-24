/*
 * Checks for assets/qr.js. Run: node tests/qr-check.mjs
 * Reference matrix hashes come from the QR Code Model 2 spec vectors.
 */
import { copyFileSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createHash } from 'node:crypto';
import assert from 'node:assert/strict';

const dir = mkdtempSync(join(tmpdir(), 'aurora-qr-'));
const modulePath = join(dir, 'qr.mjs');
copyFileSync(new URL('../assets/qr.js', import.meta.url), modulePath);
const { qrMatrix, qrSvg } = await import(pathToFileURL(modulePath).href);

const sha = (text) => createHash('sha256').update(text).digest('hex');
const matrixText = (matrix) => matrix.modules.map((row) => row.map((cell) => (cell ? '1' : '0')).join('')).join('\n');

let passed = 0;
let failed = 0;
const check = (name, fn) => {
  try {
    fn();
    passed += 1;
    console.log('PASS', name);
  } catch (error) {
    failed += 1;
    console.error('FAIL', name, '-', error.message);
  }
};

check('version 1-M byte mode matrix matches the reference (mask 0)', () => {
  const result = qrMatrix('HELLO', { ecc: 'M', version: 1, mask: 0 });
  assert.equal(result.size, 21);
  assert.equal(result.version, 1);
  assert.equal(sha(matrixText(result)), 'b664c5ebcc2451fb6630e63f516abd72b3cdfbf16b9ceb0d92d226f6a6d0cde0');
});

check('version 1-M byte mode matrix matches the reference (mask 7)', () => {
  const result = qrMatrix('HELLO', { ecc: 'M', version: 1, mask: 7 });
  assert.equal(sha(matrixText(result)), 'c59a8159c247ab477a18292aa2f9bfbe4775ec9af09bc6556d3824289c8360e9');
});

check('URL matrix auto picks version 4-M and matches reference (mask 0)', () => {
  const result = qrMatrix('https://example.com/farm/item?farm=1&item=feature:12', { ecc: 'M', mask: 0 });
  assert.equal(result.version, 4);
  assert.equal(result.size, 33);
  assert.equal(sha(matrixText(result)), '874b35b913e3507f5fc1ec9eb910b0798a0b4d8c93222343c1f4e129b5ece92d');
});

check('level L and mask 3 match reference for another version', () => {
  const result = qrMatrix('North paddock gate 2', { ecc: 'L', version: 2, mask: 3 });
  assert.equal(sha(matrixText(result)), '42f213fe41273799676287805e4a510e95bfa1a16717cdb52d39383491ee82ce');
});

check('UTF-8 text uses byte mode and matches reference', () => {
  const result = qrMatrix('Café — 100% rain', { ecc: 'M', version: 2, mask: 5 });
  assert.equal(sha(matrixText(result)), 'f56a5cce67215209bdafb4fdc66bd4d88f5870e308818cd700d8e6a7ffc7f2fd');
});

check('level H version 4 mask 0 matches reference', () => {
  const result = qrMatrix('z'.repeat(30), { ecc: 'H', version: 4, mask: 0 });
  assert.equal(result.version, 4);
  assert.equal(sha(matrixText(result)), 'c2882f431868681109a5dfbd48e9ea21bf25d3262b66e78513c1ddf0ab70c359');
});

check('version 12-Q includes version info and matches reference', () => {
  const result = qrMatrix('x'.repeat(180), { ecc: 'Q', version: 12, mask: 0 });
  assert.equal(result.version, 12);
  assert.equal(result.size, 65);
  assert.equal(sha(matrixText(result)), '99163c499722ff3436506fd1df9ea53b3566ebafc06177739072c06f460eb892');
});

check('version 15-M handles 400 characters and matches reference', () => {
  const result = qrMatrix('y'.repeat(400), { ecc: 'M', version: 15, mask: 0 });
  assert.equal(result.version, 15);
  assert.equal(result.size, 77);
  assert.equal(sha(matrixText(result)), 'aa585bcd34803b0c11af66f15764b8670bb51de5c3f537d896ade8688056cac9');
});

check('auto version pick and auto mask produce a usable matrix', () => {
  for (const [text, ecc, expectedVersion] of [
    ['HELLO', 'M', 1],
    ['https://example.com/farm/item?farm=1&item=feature:12', 'M', 4],
    ['x'.repeat(180), 'Q', 12],
  ]) {
    const auto = qrMatrix(text, { ecc });
    assert.equal(auto.version, expectedVersion);
    assert.ok(auto.mask >= 0 && auto.mask <= 7);
    assert.equal(auto.modules.length, auto.size);
    const forced = qrMatrix(text, { ecc, version: auto.version, mask: auto.mask });
    assert.deepEqual(auto.modules, forced.modules);
    for (const [row, col] of [[0, 0], [0, auto.size - 7], [auto.size - 7, 0]]) {
      assert.equal(auto.modules[row][col], true, 'finder outer corner is dark');
      assert.equal(auto.modules[row + 3][col + 3], true, 'finder centre is dark');
      assert.equal(auto.modules[row + 1][col + 1], false, 'finder inner ring is light');
    }
  }
});

check('every error level and forced mask builds a matrix with fixed size', () => {
  for (const ecc of ['L', 'M', 'Q', 'H']) {
    for (let mask = 0; mask < 8; mask += 1) {
      const result = qrMatrix('Farm QR', { ecc, mask });
      assert.equal(result.size, result.version * 4 + 17);
      assert.equal(result.modules.length, result.size);
      assert.equal(result.modules[result.size - 8][8], true, 'dark module');
      assert.equal(result.modules[6][8], true, 'timing pattern');
    }
  }
});

check('SVG has quiet zone, size, role, label escape and crisp edges', () => {
  const svg = qrSvg('Gate "A" <north>', { size: 240, quiet: 2, label: 'Gate & "North"' });
  assert.match(svg, /^<svg xmlns="http:\/\/www\.w3\.org\/2000\/svg"/);
  assert.match(svg, /width="240" height="240"/);
  assert.match(svg, /role="img"/);
  assert.match(svg, /aria-label="Gate &amp; &quot;North&quot;"/);
  assert.match(svg, /shape-rendering="crispEdges"/);
  assert.match(svg, /<rect width="29" height="29" fill="#ffffff"\/>/);
  assert.match(svg, /<path d="M/);
  assert.ok(!svg.includes('<north>'));
});

check('SVG default size and quiet zone', () => {
  const svg = qrSvg('HELLO');
  assert.match(svg, /width="160" height="160"/);
  assert.match(svg, /viewBox="0 0 29 29"/);
  assert.match(svg, /aria-label="QR code"/);
});

check('bad input and overflow fail with clear errors', () => {
  assert.throws(() => qrMatrix('hello', { ecc: 'Z' }), /error correction/);
  assert.throws(() => qrMatrix('hello', { version: 16 }), /1 to 15/);
  assert.throws(() => qrMatrix('hello', { mask: 8 }), /0 to 7/);
  assert.throws(() => qrMatrix('y'.repeat(500), { ecc: 'M' }), /too long/);
  assert.throws(() => qrMatrix('y'.repeat(30), { ecc: 'H', version: 1 }), /too long/);
});

rmSync(dir, { recursive: true, force: true });
console.log(`${passed} QR checks passed, ${failed} failed.`);
if (failed) process.exitCode = 1;
