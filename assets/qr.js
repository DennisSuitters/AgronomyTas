/*
 * Small QR Code Model 2 encoder for byte-mode text.
 *
 * It makes versions 1 to 15 with error correction levels L, M, Q and H.
 * The public helpers are qrMatrix(text, options) and qrSvg(text, options).
 * No outside library is needed.
 */

const ECC_BITS = { L: 1, M: 0, Q: 3, H: 2 };
const ECC_ORDER = ['L', 'M', 'Q', 'H'];

/* RS block groups for each version and level: [count, total codewords, data codewords]. */
const RS_BLOCKS = {
  1: {
    L: [[1, 26, 19]], M: [[1, 26, 16]], Q: [[1, 26, 13]], H: [[1, 26, 9]],
  },
  2: {
    L: [[1, 44, 34]], M: [[1, 44, 28]], Q: [[1, 44, 22]], H: [[1, 44, 16]],
  },
  3: {
    L: [[1, 70, 55]], M: [[1, 70, 44]], Q: [[2, 35, 17]], H: [[2, 35, 13]],
  },
  4: {
    L: [[1, 100, 80]], M: [[2, 50, 32]], Q: [[2, 50, 24]], H: [[4, 25, 9]],
  },
  5: {
    L: [[1, 134, 108]], M: [[2, 67, 43]], Q: [[2, 33, 15], [2, 34, 16]], H: [[2, 33, 11], [2, 34, 12]],
  },
  6: {
    L: [[2, 86, 68]], M: [[4, 43, 27]], Q: [[4, 43, 19]], H: [[4, 43, 15]],
  },
  7: {
    L: [[2, 98, 78]], M: [[4, 49, 31]], Q: [[2, 32, 14], [4, 33, 15]], H: [[4, 39, 13], [1, 40, 14]],
  },
  8: {
    L: [[2, 121, 97]], M: [[2, 60, 38], [2, 61, 39]], Q: [[4, 40, 18], [2, 41, 19]], H: [[4, 40, 14], [2, 41, 15]],
  },
  9: {
    L: [[2, 146, 116]], M: [[3, 58, 36], [2, 59, 37]], Q: [[4, 36, 16], [4, 37, 17]], H: [[4, 36, 12], [4, 37, 13]],
  },
  10: {
    L: [[2, 86, 68], [2, 87, 69]], M: [[4, 69, 43], [1, 70, 44]], Q: [[6, 43, 19], [2, 44, 20]], H: [[6, 43, 15], [2, 44, 16]],
  },
  11: {
    L: [[4, 101, 81]], M: [[1, 80, 50], [4, 81, 51]], Q: [[4, 50, 22], [4, 51, 23]], H: [[3, 36, 12], [8, 37, 13]],
  },
  12: {
    L: [[2, 116, 92], [2, 117, 93]], M: [[6, 58, 36], [2, 59, 37]], Q: [[4, 46, 20], [6, 47, 21]], H: [[7, 42, 14], [4, 43, 15]],
  },
  13: {
    L: [[4, 133, 107]], M: [[8, 59, 37], [1, 60, 38]], Q: [[8, 44, 20], [4, 45, 21]], H: [[12, 33, 11], [4, 34, 12]],
  },
  14: {
    L: [[3, 145, 115], [1, 146, 116]], M: [[4, 64, 40], [5, 65, 41]], Q: [[11, 36, 16], [5, 37, 17]], H: [[11, 36, 12], [5, 37, 13]],
  },
  15: {
    L: [[5, 109, 87], [1, 110, 88]], M: [[5, 65, 41], [5, 66, 42]], Q: [[5, 54, 24], [7, 55, 25]], H: [[11, 36, 12], [7, 37, 13]],
  },
};

const ALIGNMENT = {
  1: [], 2: [6, 18], 3: [6, 22], 4: [6, 26], 5: [6, 30],
  6: [6, 34], 7: [6, 22, 38], 8: [6, 24, 42], 9: [6, 26, 46],
  10: [6, 28, 50], 11: [6, 30, 54], 12: [6, 32, 58], 13: [6, 34, 62],
  14: [6, 26, 46, 66], 15: [6, 26, 48, 70],
};

const MAX_VERSION = 15;

/* GF(256) with primitive polynomial 0x11d, used by Reed-Solomon. */
const GF_EXP = new Uint8Array(512);
const GF_LOG = new Uint8Array(256);
(function buildGalois() {
  let value = 1;
  for (let i = 0; i < 255; i += 1) {
    GF_EXP[i] = value;
    GF_LOG[value] = i;
    value <<= 1;
    if (value & 0x100) value ^= 0x11d;
  }
  for (let i = 255; i < 512; i += 1) GF_EXP[i] = GF_EXP[i - 255];
}());

function gfMul(a, b) {
  if (a === 0 || b === 0) return 0;
  return GF_EXP[GF_LOG[a] + GF_LOG[b]];
}

function generatorPoly(count) {
  let poly = [1];
  for (let i = 0; i < count; i += 1) {
    const next = new Array(poly.length + 1).fill(0);
    const factor = GF_EXP[i];
    for (let j = 0; j < poly.length; j += 1) {
      next[j] ^= poly[j];
      next[j + 1] ^= gfMul(poly[j], factor);
    }
    poly = next;
  }
  return poly;
}

function rsRemainder(data, ecCount) {
  const gen = generatorPoly(ecCount);
  const rem = new Array(ecCount).fill(0);
  for (const byte of data) {
    const factor = byte ^ rem[0];
    for (let j = 0; j < ecCount - 1; j += 1) rem[j] = rem[j + 1];
    rem[ecCount - 1] = 0;
    if (factor !== 0) {
      for (let j = 0; j < ecCount; j += 1) {
        rem[j] ^= gfMul(gen[j + 1], factor);
      }
    }
  }
  return rem;
}

function blockList(version, ecc) {
  const groups = RS_BLOCKS[version]?.[ecc];
  if (!groups) throw new Error('Unsupported QR version or error correction level.');
  const blocks = [];
  for (const [count, total, data] of groups) {
    for (let i = 0; i < count; i += 1) blocks.push({ total, data });
  }
  return blocks;
}

function dataCapacityBits(version, ecc) {
  return blockList(version, ecc).reduce((sum, block) => sum + block.data * 8, 0);
}

function charCountBits(version) {
  return version <= 9 ? 8 : 16;
}

function encodeBits(version, ecc, bytes) {
  const bits = [];
  const put = (value, length) => {
    for (let i = length - 1; i >= 0; i -= 1) bits.push((value >>> i) & 1);
  };
  put(0b0100, 4);
  put(bytes.length, charCountBits(version));
  for (const byte of bytes) put(byte, 8);
  const capacity = dataCapacityBits(version, ecc);
  if (bits.length > capacity) throw new Error('The text is too long for this QR version.');
  const terminator = Math.min(4, capacity - bits.length);
  for (let i = 0; i < terminator; i += 1) bits.push(0);
  while (bits.length % 8 !== 0) bits.push(0);
  const codewords = [];
  for (let i = 0; i < bits.length; i += 8) {
    let byte = 0;
    for (let j = 0; j < 8; j += 1) byte = (byte << 1) | bits[i + j];
    codewords.push(byte);
  }
  let pad = 0;
  while (codewords.length < capacity / 8) {
    codewords.push(pad % 2 === 0 ? 0xec : 0x11);
    pad += 1;
  }
  return codewords;
}

function buildCodewords(version, ecc, bytes) {
  const data = encodeBits(version, ecc, bytes);
  const blocks = blockList(version, ecc);
  let offset = 0;
  const dataBlocks = [];
  const ecBlocks = [];
  for (const block of blocks) {
    const chunk = data.slice(offset, offset + block.data);
    offset += block.data;
    const ecCount = block.total - block.data;
    dataBlocks.push(chunk);
    ecBlocks.push(rsRemainder(chunk, ecCount));
  }
  const result = [];
  const maxData = Math.max(...dataBlocks.map((block) => block.length));
  for (let i = 0; i < maxData; i += 1) {
    for (const block of dataBlocks) {
      if (i < block.length) result.push(block[i]);
    }
  }
  const maxEc = Math.max(...ecBlocks.map((block) => block.length));
  for (let i = 0; i < maxEc; i += 1) {
    for (const block of ecBlocks) {
      if (i < block.length) result.push(block[i]);
    }
  }
  return result;
}

function bchFormat(data) {
  let value = data << 10;
  while (Math.floor(Math.log2(value)) >= 10) {
    value ^= 0x537 << (Math.floor(Math.log2(value)) - 10);
  }
  return ((data << 10) | value) ^ 0x5412;
}

function bchVersion(version) {
  let value = version << 12;
  while (Math.floor(Math.log2(value)) >= 12) {
    value ^= 0x1f25 << (Math.floor(Math.log2(value)) - 12);
  }
  return (version << 12) | value;
}

function blankMatrix(size) {
  return Array.from({ length: size }, () => new Array(size).fill(null));
}

function setupFinder(matrix, row, col) {
  const size = matrix.length;
  for (let r = -1; r <= 7; r += 1) {
    for (let c = -1; c <= 7; c += 1) {
      const rr = row + r;
      const cc = col + c;
      if (rr < 0 || cc < 0 || rr >= size || cc >= size) continue;
      const dark = (
        (r >= 0 && r <= 6 && (c === 0 || c === 6))
        || (c >= 0 && c <= 6 && (r === 0 || r === 6))
        || (r >= 2 && r <= 4 && c >= 2 && c <= 4)
      );
      matrix[rr][cc] = dark;
    }
  }
}

function setupFunctionPatterns(version) {
  const size = version * 4 + 17;
  const matrix = blankMatrix(size);
  setupFinder(matrix, 0, 0);
  setupFinder(matrix, size - 7, 0);
  setupFinder(matrix, 0, size - 7);

  const positions = ALIGNMENT[version] || [];
  for (const row of positions) {
    for (const col of positions) {
      if (matrix[row][col] !== null) continue;
      for (let r = -2; r <= 2; r += 1) {
        for (let c = -2; c <= 2; c += 1) {
          const dark = Math.abs(r) === 2 || Math.abs(c) === 2 || (r === 0 && c === 0);
          matrix[row + r][col + c] = dark;
        }
      }
    }
  }

  for (let r = 8; r < size - 8; r += 1) {
    if (matrix[r][6] === null) matrix[r][6] = r % 2 === 0;
  }
  for (let c = 8; c < size - 8; c += 1) {
    if (matrix[6][c] === null) matrix[6][c] = c % 2 === 0;
  }
  return matrix;
}

function putFormatInfo(matrix, ecc, mask) {
  const size = matrix.length;
  const bits = bchFormat((ECC_BITS[ecc] << 3) | mask);
  for (let i = 0; i < 15; i += 1) {
    const dark = ((bits >> i) & 1) === 1;
    if (i < 6) matrix[i][8] = dark;
    else if (i < 8) matrix[i + 1][8] = dark;
    else matrix[size - 15 + i][8] = dark;
  }
  for (let i = 0; i < 15; i += 1) {
    const dark = ((bits >> i) & 1) === 1;
    if (i < 8) matrix[8][size - i - 1] = dark;
    else if (i < 9) matrix[8][15 - i] = dark;
    else matrix[8][15 - i - 1] = dark;
  }
  matrix[size - 8][8] = true;
}

function putVersionInfo(matrix, version) {
  if (version < 7) return;
  const size = matrix.length;
  const bits = bchVersion(version);
  for (let i = 0; i < 18; i += 1) {
    const dark = ((bits >> i) & 1) === 1;
    matrix[Math.floor(i / 3)][(i % 3) + size - 11] = dark;
    matrix[(i % 3) + size - 11][Math.floor(i / 3)] = dark;
  }
}

function maskAt(mask, row, col) {
  switch (mask) {
    case 0: return (row + col) % 2 === 0;
    case 1: return row % 2 === 0;
    case 2: return col % 3 === 0;
    case 3: return (row + col) % 3 === 0;
    case 4: return (Math.floor(row / 2) + Math.floor(col / 3)) % 2 === 0;
    case 5: return ((row * col) % 2) + ((row * col) % 3) === 0;
    case 6: return (((row * col) % 2) + ((row * col) % 3)) % 2 === 0;
    case 7: return (((row * col) % 3) + ((row + col) % 2)) % 2 === 0;
    default: return false;
  }
}

function placeData(matrix, codewords, mask) {
  const size = matrix.length;
  let row = size - 1;
  let direction = -1;
  let bitIndex = 7;
  let byteIndex = 0;
  let col = size - 1;
  while (col > 0) {
    if (col === 6) col -= 1;
    const columns = [col, col - 1];
    for (;;) {
      for (const c of columns) {
        if (matrix[row][c] === null) {
          let dark = false;
          if (byteIndex < codewords.length) {
            dark = ((codewords[byteIndex] >> bitIndex) & 1) === 1;
          }
          if (maskAt(mask, row, c)) dark = !dark;
          matrix[row][c] = dark;
          bitIndex -= 1;
          if (bitIndex === -1) {
            byteIndex += 1;
            bitIndex = 7;
          }
        }
      }
      row += direction;
      if (row < 0 || row >= size) {
        row -= direction;
        direction = -direction;
        break;
      }
    }
    col -= 2;
  }
}

function penalty(matrix) {
  const size = matrix.length;
  let score = 0;

  const lineScore = (line) => {
    let total = 0;
    let run = 1;
    for (let i = 1; i <= line.length; i += 1) {
      if (i < line.length && line[i] === line[i - 1]) {
        run += 1;
      } else {
        if (run >= 5) total += 3 + (run - 5);
        run = 1;
      }
    }
    return total;
  };

  for (let r = 0; r < size; r += 1) {
    score += lineScore(matrix[r]);
    score += lineScore(matrix.map((line) => line[r]));
  }

  for (let r = 0; r < size - 1; r += 1) {
    for (let c = 0; c < size - 1; c += 1) {
      const value = matrix[r][c];
      if (value === matrix[r][c + 1] && value === matrix[r + 1][c] && value === matrix[r + 1][c + 1]) {
        score += 3;
      }
    }
  }

  const patternA = [true, false, true, true, true, false, true, false, false, false, false];
  const patternB = [false, false, false, false, true, false, true, true, true, false, true];
  const matches = (line, start, pattern) => {
    for (let i = 0; i < 11; i += 1) {
      if (line[start + i] !== pattern[i]) return false;
    }
    return true;
  };
  for (let r = 0; r < size; r += 1) {
    for (let c = 0; c <= size - 11; c += 1) {
      if (matches(matrix[r], c, patternA) || matches(matrix[r], c, patternB)) score += 40;
    }
  }
  for (let c = 0; c < size; c += 1) {
    const column = matrix.map((line) => line[c]);
    for (let r = 0; r <= size - 11; r += 1) {
      if (matches(column, r, patternA) || matches(column, r, patternB)) score += 40;
    }
  }

  let dark = 0;
  for (const line of matrix) for (const value of line) if (value) dark += 1;
  const percent = (dark * 100) / (size * size);
  score += Math.floor(Math.abs(percent - 50) / 5) * 10;
  return score;
}

function buildMatrix(text, ecc, version, mask, codewords) {
  const base = setupFunctionPatterns(version);
  putFormatInfo(base, ecc, mask);
  putVersionInfo(base, version);
  placeData(base, codewords, mask);
  return base.map((line) => line.map((value) => Boolean(value)));
}

/**
 * Encode text and return the QR module grid.
 * options: { ecc: 'L'|'M'|'Q'|'H', version: number, mask: 0..7 }
 */
export function qrMatrix(text, options = {}) {
  const value = String(text ?? '');
  const ecc = String(options.ecc || 'M').toUpperCase();
  if (!ECC_ORDER.includes(ecc)) throw new Error('Choose an error correction level of L, M, Q or H.');
  const bytes = new TextEncoder().encode(value);

  let version = Number(options.version) || 0;
  if (version) {
    if (!Number.isInteger(version) || version < 1 || version > MAX_VERSION) {
      throw new Error('QR version must be from 1 to 15.');
    }
    const needed = 4 + charCountBits(version) + bytes.length * 8;
    if (needed > dataCapacityBits(version, ecc)) {
      throw new Error('The text is too long for this QR version.');
    }
  } else {
    for (let candidate = 1; candidate <= MAX_VERSION; candidate += 1) {
      const needed = 4 + charCountBits(candidate) + bytes.length * 8;
      if (needed <= dataCapacityBits(candidate, ecc)) {
        version = candidate;
        break;
      }
    }
    if (!version) throw new Error('The text is too long for a QR code with this error correction level.');
  }

  const codewords = buildCodewords(version, ecc, bytes);
  let mask = options.mask === undefined || options.mask === null ? null : Number(options.mask);
  if (mask !== null) {
    if (!Number.isInteger(mask) || mask < 0 || mask > 7) throw new Error('QR mask must be from 0 to 7.');
  } else {
    let bestScore = Infinity;
    for (let candidate = 0; candidate < 8; candidate += 1) {
      const tryMatrix = buildMatrix(value, ecc, version, candidate, codewords);
      const score = penalty(tryMatrix);
      if (score < bestScore) {
        bestScore = score;
        mask = candidate;
      }
    }
  }
  const modules = buildMatrix(value, ecc, version, mask, codewords);
  return { size: modules.length, modules, version, mask, ecc };
}

function escapeXml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');
}

/**
 * Return an SVG string for a QR code.
 * options: { ecc, version, mask, quiet (default 4), size (default 160), label }
 */
export function qrSvg(text, options = {}) {
  const { size: optionsSize = 160, quiet = 4, label = '' } = options;
  const matrix = qrMatrix(text, options);
  const border = Math.max(0, Math.min(16, Math.floor(Number(quiet) || 0)));
  const total = matrix.size + border * 2;
  const size = Number(optionsSize) > 0 ? Number(optionsSize) : 160;
  let path = '';
  for (let r = 0; r < matrix.size; r += 1) {
    for (let c = 0; c < matrix.size; c += 1) {
      if (!matrix.modules[r][c]) continue;
      path += `M${c + border} ${r + border}h1v1h-1z`;
    }
  }
  const aria = escapeXml(label || 'QR code');
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${total} ${total}" role="img" aria-label="${aria}" shape-rendering="crispEdges"><rect width="${total}" height="${total}" fill="#ffffff"/><path d="${path}" fill="#000000"/></svg>`;
}
