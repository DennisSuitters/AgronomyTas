/*
 * Read KML, KMZ, GPX, GeoJSON and shapefile ZIP map files in the browser.
 *
 * parseMapFile(name, input) returns a GeoJSON FeatureCollection with
 * Polygon and LineString features. Points are skipped. No library is used.
 */

const MAX_FEATURES = 500;
const MAX_POINTS = 5000;
const MAX_XML_CHARS = 10 * 1024 * 1024;
const MAX_KMZ_ENTRIES = 5000;
const MAX_KMZ_BYTES = 10 * 1024 * 1024;

const localName = (name) => String(name || '').split(':').pop().toLowerCase();

function decodeXml(text) {
  return String(text || '')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&apos;/g, "'")
    .replace(/&#x([0-9a-fA-F]+);/g, (_, hex) => {
      const code = parseInt(hex, 16);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : '';
    })
    .replace(/&#([0-9]+);/g, (_, dec) => {
      const code = parseInt(dec, 10);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : '';
    })
    .replace(/&amp;/g, '&');
}

function parseAttributes(raw) {
  const attrs = {};
  const text = String(raw || '');
  const pattern = /([^\s=/>]+)\s*=\s*(?:"([^"]*)"|'([^']*)')/g;
  let match;
  while ((match = pattern.exec(text)) !== null) {
    attrs[localName(match[1])] = decodeXml(match[2] ?? match[3] ?? '');
  }
  return attrs;
}

/** Small XML parser that makes a tree of { name, attrs, children, text }. */
function parseXml(source) {
  const text = String(source || '').replace(/^\uFEFF/, '');
  const root = { name: '#root', attrs: {}, children: [], text: '' };
  const stack = [root];
  let index = 0;
  const top = () => stack[stack.length - 1];
  while (index < text.length) {
    const next = text.indexOf('<', index);
    if (next < 0) {
      top().text += decodeXml(text.slice(index));
      break;
    }
    if (next > index) {
      top().text += decodeXml(text.slice(index, next));
    }
    index = next;
    if (text.startsWith('<!--', index)) {
      const end = text.indexOf('-->', index + 4);
      index = end < 0 ? text.length : end + 3;
      continue;
    }
    if (text.startsWith('<![CDATA[', index)) {
      const end = text.indexOf(']]>', index + 9);
      const content = text.slice(index + 9, end < 0 ? text.length : end);
      top().text += content;
      index = end < 0 ? text.length : end + 3;
      continue;
    }
    if (text.startsWith('<?', index)) {
      const end = text.indexOf('?>', index + 2);
      index = end < 0 ? text.length : end + 2;
      continue;
    }
    if (text.startsWith('<!', index)) {
      const end = text.indexOf('>', index + 2);
      index = end < 0 ? text.length : end + 1;
      continue;
    }
    let end = index + 1;
    let quote = '';
    while (end < text.length) {
      const ch = text[end];
      if (quote) {
        if (ch === quote) quote = '';
      } else if (ch === '"' || ch === "'") {
        quote = ch;
      } else if (ch === '>') {
        break;
      }
      end += 1;
    }
    if (end >= text.length) break;
    const raw = text.slice(index + 1, end).trim();
    index = end + 1;
    if (!raw) continue;
    if (raw.startsWith('/')) {
      const closing = localName(raw.slice(1).split(/\s+/)[0]);
      for (let depth = stack.length - 1; depth > 0; depth -= 1) {
        if (stack[depth].name === closing) {
          stack.length = depth;
          break;
        }
      }
      continue;
    }
    const selfClose = raw.endsWith('/');
    const body = selfClose ? raw.slice(0, -1).trim() : raw;
    const space = body.search(/\s/);
    const tag = space < 0 ? body : body.slice(0, space);
    const attrs = space < 0 ? {} : parseAttributes(body.slice(space + 1));
    const node = { name: localName(tag), attrs, children: [], text: '' };
    top().children.push(node);
    if (!selfClose) stack.push(node);
  }
  return root;
}

function childNodes(node, name) {
  return (node?.children || []).filter((item) => item.name === name);
}

function childrenByName(node, name, out = []) {
  for (const child of node?.children || []) {
    if (child.name === name) out.push(child);
    childrenByName(child, name, out);
  }
  return out;
}

function firstChildText(node, name) {
  const found = childNodes(node, name)[0];
  if (!found) return '';
  const text = (found.text || '').trim();
  if (text) return text;
  return (found.children || []).map((child) => (child.text || '').trim()).filter(Boolean).join(' ').trim();
}

function cleanPoint(lat, lng) {
  const a = Number(lat);
  const b = Number(lng);
  if (!Number.isFinite(a) || !Number.isFinite(b)) return null;
  if (a < -90 || a > 90 || b < -180 || b > 180) return null;
  return [Math.round(b * 1e7) / 1e7, Math.round(a * 1e7) / 1e7];
}

function cleanLine(points) {
  const out = [];
  for (const point of points || []) {
    if (!point) continue;
    const prev = out[out.length - 1];
    if (prev && prev[0] === point[0] && prev[1] === point[1]) continue;
    out.push(point);
    if (out.length >= MAX_POINTS) break;
  }
  return out.length >= 2 ? out : null;
}

function cleanRing(points) {
  const line = cleanLine(points);
  if (!line) return null;
  const ring = line.map((point) => [point[0], point[1]]);
  const first = ring[0];
  const last = ring[ring.length - 1];
  if (first[0] !== last[0] || first[1] !== last[1]) ring.push([first[0], first[1]]);
  return ring.length >= 4 ? ring : null;
}

function parseCoordinateText(text) {
  const points = [];
  const number = '-?\\d+(?:\\.\\d+)?(?:[eE][+-]?\\d+)?';
  const tuple = new RegExp(`(${number})\\s*,\\s*(${number})(?:\\s*,\\s*${number})?`, 'g');
  const source = String(text || '');
  let match;
  while ((match = tuple.exec(source)) !== null) {
    const point = cleanPoint(match[2], match[1]);
    if (point) points.push(point);
    if (points.length >= MAX_POINTS * 2) break;
  }
  return points;
}

function kmlCoordinates(node) {
  const coordNode = childrenByName(node, 'coordinates')[0];
  return parseCoordinateText(coordNode?.text || '');
}

function collectKmlGeometry(node, polygons, lines, flags) {
  for (const child of node?.children || []) {
    if (child.name === 'polygon') {
      if (childrenByName(child, 'innerboundaryis').length) flags.inner = true;
      const outer = childrenByName(child, 'outerboundaryis')[0] || child;
      polygons.push(kmlCoordinates(outer));
    } else if (child.name === 'linestring') {
      lines.push(kmlCoordinates(child));
    } else if (child.name === 'point') {
      flags.point = true;
    } else if (child.name !== 'name' && child.name !== 'description') {
      collectKmlGeometry(child, polygons, lines, flags);
    }
  }
}

function parseKml(xmlText, options = {}) {
  const onSkip = typeof options.onSkip === 'function' ? options.onSkip : null;
  const tree = parseXml(xmlText);
  const features = [];
  const placemarks = childrenByName(tree, 'placemark');
  let areaCount = 0;
  let lineCount = 0;
  for (let placemarkIndex = 0; placemarkIndex < placemarks.length; placemarkIndex += 1) {
    if (features.length >= MAX_FEATURES) break;
    const placemark = placemarks[placemarkIndex];
    const position = placemarkIndex + 1;
    const name = firstChildText(placemark, 'name').slice(0, 120);
    const description = firstChildText(placemark, 'description').slice(0, 2000);
    const polygons = [];
    const lines = [];
    const flags = { point: false, inner: false };
    collectKmlGeometry(placemark, polygons, lines, flags);
    const before = features.length;
    for (const coords of polygons) {
      if (features.length >= MAX_FEATURES) break;
      const ring = cleanRing(coords);
      if (!ring) continue;
      areaCount += 1;
      features.push({
        type: 'Feature',
        properties: { name: name || `Imported area ${areaCount}`, description },
        geometry: { type: 'Polygon', coordinates: [ring] },
      });
    }
    for (const coords of lines) {
      if (features.length >= MAX_FEATURES) break;
      const line = cleanLine(coords);
      if (!line) continue;
      lineCount += 1;
      features.push({
        type: 'Feature',
        properties: { name: name || `Imported fence ${lineCount}`, description },
        geometry: { type: 'LineString', coordinates: line },
      });
    }
    if (onSkip && flags.point) {
      onSkip(position, features.length > before
        ? 'Points inside placemarks are not imported.'
        : 'Point placemarks are not imported.');
    }
    if (onSkip && flags.inner) onSkip(position, 'Inner rings are not imported.');
  }
  return { type: 'FeatureCollection', features };
}

function gpxNodePoint(node) {
  const lat = node?.attrs?.lat;
  const lon = node?.attrs?.lon;
  if (lat === undefined || lon === undefined) return null;
  return cleanPoint(lat, lon);
}

function parseGpx(xmlText, options = {}) {
  const onSkip = typeof options.onSkip === 'function' ? options.onSkip : null;
  const tree = parseXml(xmlText);
  const features = [];
  let lineCount = 0;
  const pushLine = (points, name) => {
    if (features.length >= MAX_FEATURES) return;
    const line = cleanLine(points);
    if (!line) return;
    lineCount += 1;
    features.push({
      type: 'Feature',
      properties: { name: (name || '').slice(0, 120) || `Imported track ${lineCount}`, description: '' },
      geometry: { type: 'LineString', coordinates: line },
    });
  };
  for (const trk of childrenByName(tree, 'trk')) {
    const name = firstChildText(trk, 'name');
    for (const segment of childNodes(trk, 'trkseg')) {
      const points = childNodes(segment, 'trkpt').map(gpxNodePoint).filter(Boolean);
      pushLine(points, name);
    }
  }
  for (const route of childrenByName(tree, 'rte')) {
    const name = firstChildText(route, 'name');
    const points = childNodes(route, 'rtept').map(gpxNodePoint).filter(Boolean);
    pushLine(points, name);
  }
  if (onSkip) {
    const waypoints = childrenByName(tree, 'wpt');
    for (let index = 0; index < waypoints.length; index += 1) {
      onSkip(index + 1, 'GPX waypoints are not imported.');
    }
  }
  return { type: 'FeatureCollection', features };
}

function cleanGeoJson(data, onSkip) {
  const features = [];
  const add = (geometry, properties = {}) => {
    if (features.length >= MAX_FEATURES || !geometry || typeof geometry !== 'object') return;
    const props = properties && typeof properties === 'object' && !Array.isArray(properties) ? { ...properties } : {};
    const name = String(props.name || props.Name || '').trim().slice(0, 120);
    const description = String(props.description || props.Description || '').trim().slice(0, 2000);
    if (geometry.type === 'Polygon' && Array.isArray(geometry.coordinates)) {
      const ring = cleanRing((geometry.coordinates[0] || []).map((pair) => cleanPoint(pair?.[1], pair?.[0])));
      if (!ring) return;
      features.push({
        type: 'Feature',
        properties: { ...props, name: name || `Imported area ${features.length + 1}`, description },
        geometry: { type: 'Polygon', coordinates: [ring] },
      });
    } else if (geometry.type === 'LineString' && Array.isArray(geometry.coordinates)) {
      const line = cleanLine(geometry.coordinates.map((pair) => cleanPoint(pair?.[1], pair?.[0])));
      if (!line) return;
      features.push({
        type: 'Feature',
        properties: { ...props, name: name || `Imported fence ${features.length + 1}`, description },
        geometry: { type: 'LineString', coordinates: line },
      });
    } else if (geometry.type === 'MultiPolygon' && Array.isArray(geometry.coordinates)) {
      for (const polygon of geometry.coordinates) {
        add({ type: 'Polygon', coordinates: polygon }, properties);
      }
    } else if (geometry.type === 'MultiLineString' && Array.isArray(geometry.coordinates)) {
      for (const line of geometry.coordinates) {
        add({ type: 'LineString', coordinates: line }, properties);
      }
    } else if (geometry.type === 'GeometryCollection' && Array.isArray(geometry.geometries)) {
      for (const child of geometry.geometries) add(child, properties);
    }
  };
  if (data?.type === 'FeatureCollection' && Array.isArray(data.features)) {
    for (let index = 0; index < data.features.length; index += 1) {
      if (features.length >= MAX_FEATURES) break;
      const feature = data.features[index];
      const before = features.length;
      add(feature?.geometry, feature?.properties || {});
      if (features.length === before && typeof onSkip === 'function') {
        const type = feature?.geometry?.type || '';
        const reason = ['Polygon', 'LineString', 'MultiPolygon', 'MultiLineString', 'GeometryCollection'].includes(type)
          ? 'The geometry has no valid points.' : 'Use Polygon or LineString features.';
        onSkip(index + 1, reason);
      }
    }
  } else if (data?.type === 'Feature') {
    add(data.geometry, data.properties || {});
  } else if (data?.type) {
    add(data, {});
  }
  return { type: 'FeatureCollection', features };
}

function toBytes(input) {
  if (input instanceof Uint8Array) return input;
  if (input instanceof ArrayBuffer) return new Uint8Array(input);
  if (ArrayBuffer.isView(input)) return new Uint8Array(input.buffer, input.byteOffset, input.byteLength);
  if (input && typeof ArrayBuffer !== 'undefined' && input.buffer instanceof ArrayBuffer) {
    return new Uint8Array(input.buffer, input.byteOffset || 0, input.byteLength);
  }
  return null;
}

async function inflateWithStream(bytes, missingMessage = 'This browser cannot open a compressed KMZ file. Export it as KML and try again.') {
  if (typeof DecompressionStream === 'undefined') {
    throw new Error(missingMessage);
  }
  let stream;
  try {
    stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
  } catch (error) {
    throw new Error('This KMZ file could not be unpacked.');
  }
  const reader = stream.getReader();
  const chunks = [];
  let total = 0;
  try {
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      total += value.byteLength;
      if (total > MAX_XML_CHARS) {
        try { await reader.cancel(); } catch { /* already closed */ }
        throw new Error('This KMZ file is too large.');
      }
      chunks.push(value);
    }
  } finally {
    try { reader.releaseLock(); } catch { /* already released */ }
  }
  const out = new Uint8Array(total);
  let offset = 0;
  for (const chunk of chunks) {
    out.set(chunk, offset);
    offset += chunk.byteLength;
  }
  return out;
}

const KMZ_ERRORS = {
  empty: 'This KMZ file is empty or not valid.',
  tooLarge: 'This KMZ file is too large.',
  mapTooLarge: 'This KMZ map file is too large.',
  notZip: 'This KMZ file is not a valid ZIP file.',
  invalid: 'This KMZ file is not valid.',
  method: 'This KMZ file uses a squeeze method that is not supported.',
  inflate: 'This browser cannot open a compressed KMZ file. Export it as KML and try again.',
};

const ZIP_ERRORS = {
  empty: 'This ZIP file is empty or not valid.',
  tooLarge: 'This ZIP file is too large.',
  mapTooLarge: 'This ZIP file is too large.',
  notZip: 'This ZIP file is not a valid ZIP file.',
  invalid: 'This ZIP file is not valid.',
  method: 'This ZIP file uses a squeeze method that is not supported.',
  inflate: 'This browser cannot open a compressed ZIP file. Unzip it and try again.',
};

/** List the files in a ZIP byte array from the central directory. */
function readZipDirectory(bytes, errors, maxBytes) {
  if (!bytes || bytes.byteLength < 22) throw new Error(errors.empty);
  if (bytes.byteLength > maxBytes) throw new Error(errors.tooLarge);
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  let eocd = -1;
  const scanStart = Math.max(0, bytes.byteLength - 65557);
  for (let offset = bytes.byteLength - 22; offset >= scanStart; offset -= 1) {
    if (view.getUint32(offset, true) === 0x06054b50) {
      eocd = offset;
      break;
    }
  }
  if (eocd < 0) throw new Error(errors.notZip);
  const entryCount = view.getUint16(eocd + 10, true);
  const dirSize = view.getUint32(eocd + 12, true);
  const dirOffset = view.getUint32(eocd + 16, true);
  if (entryCount > MAX_KMZ_ENTRIES || dirOffset + dirSize > bytes.byteLength) {
    throw new Error(errors.invalid);
  }
  const decoder = new TextDecoder('utf-8');
  const entries = [];
  let cursor = dirOffset;
  for (let index = 0; index < entryCount; index += 1) {
    if (cursor + 46 > bytes.byteLength || view.getUint32(cursor, true) !== 0x02014b50) break;
    const method = view.getUint16(cursor + 10, true);
    const compressedSize = view.getUint32(cursor + 20, true);
    const uncompressedSize = view.getUint32(cursor + 24, true);
    const nameLen = view.getUint16(cursor + 28, true);
    const extraLen = view.getUint16(cursor + 30, true);
    const commentLen = view.getUint16(cursor + 32, true);
    const localOffset = view.getUint32(cursor + 42, true);
    if (cursor + 46 + nameLen > bytes.byteLength) break;
    const name = decoder.decode(bytes.subarray(cursor + 46, cursor + 46 + nameLen));
    cursor += 46 + nameLen + extraLen + commentLen;
    entries.push({
      name, base: name.split('/').pop() || '', method, compressedSize, uncompressedSize, localOffset,
    });
  }
  return entries;
}

async function extractZipEntry(bytes, entry, options, errors) {
  if (entry.uncompressedSize > MAX_XML_CHARS) throw new Error(errors.mapTooLarge);
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const local = entry.localOffset;
  if (local + 30 > bytes.byteLength || view.getUint32(local, true) !== 0x04034b50) {
    throw new Error(errors.invalid);
  }
  const localNameLen = view.getUint16(local + 26, true);
  const localExtraLen = view.getUint16(local + 28, true);
  const dataStart = local + 30 + localNameLen + localExtraLen;
  const dataEnd = dataStart + entry.compressedSize;
  if (dataEnd > bytes.byteLength) throw new Error(errors.invalid);
  const compressed = bytes.subarray(dataStart, dataEnd);
  if (entry.method === 0) {
    if (compressed.byteLength > MAX_XML_CHARS) throw new Error(errors.mapTooLarge);
    return compressed;
  }
  if (entry.method === 8) {
    const inflate = options.inflateRaw || await (async () => {
      if (typeof DecompressionStream === 'undefined') throw new Error(errors.inflate);
      return (data) => inflateWithStream(data, errors.inflate);
    })();
    const raw = await inflate(compressed);
    if (!(raw instanceof Uint8Array) || raw.byteLength > MAX_XML_CHARS) {
      throw new Error(errors.mapTooLarge);
    }
    return raw;
  }
  throw new Error(errors.method);
}

/** Read the KML text from a KMZ (ZIP) byte array. */
export async function unzipKmz(input, options = {}) {
  const bytes = toBytes(input);
  if (!bytes || bytes.byteLength < 22) throw new Error(KMZ_ERRORS.empty);
  const entries = readZipDirectory(bytes, KMZ_ERRORS, MAX_XML_CHARS * 2);
  let chosen = null;
  for (const entry of entries) {
    if (!/\.kml$/i.test(entry.base)) continue;
    if (entry.base.toLowerCase() === 'doc.kml') {
      chosen = entry;
      break;
    }
    if (!chosen) chosen = entry;
  }
  if (!chosen) throw new Error('This KMZ file has no KML map file inside.');
  const raw = await extractZipEntry(bytes, chosen, options, KMZ_ERRORS);
  return new TextDecoder('utf-8').decode(raw).replace(/^\uFEFF/, '');
}

function dbfText(raw) {
  const decoder = new TextDecoder('utf-8');
  let text = decoder.decode(raw).replace(/\u0000/g, '').trim();
  if (text.includes('\uFFFD')) {
    let latin = '';
    for (const code of raw) latin += String.fromCharCode(code);
    text = latin.replace(/\u0000/g, '').trim();
  }
  return text;
}

/** Read field names and text rows from a DBF file. */
function parseDbf(bytes) {
  if (!bytes || bytes.byteLength < 32) return { fields: [], rows: [] };
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const recordCount = view.getUint32(4, true);
  const headerLength = view.getUint16(8, true);
  const recordLength = view.getUint16(10, true);
  if (headerLength < 32 || recordLength < 1 || recordCount > 100000
    || headerLength + recordCount * recordLength > bytes.byteLength) {
    return { fields: [], rows: [] };
  }
  const fields = [];
  for (let offset = 32; offset + 32 <= headerLength && bytes[offset] !== 0x0d; offset += 32) {
    let name = '';
    for (let index = 0; index < 11; index += 1) {
      const code = bytes[offset + index];
      if (!code) break;
      name += String.fromCharCode(code);
    }
    const type = String.fromCharCode(bytes[offset + 11] || 32).toUpperCase();
    const length = bytes[offset + 16] || 0;
    fields.push({ name, type, length });
  }
  const rows = [];
  for (let index = 0; index < recordCount; index += 1) {
    const start = headerLength + index * recordLength;
    if (start + recordLength > bytes.byteLength) break;
    if (bytes[start] === 0x2a) {
      rows.push({});
      continue;
    }
    let cursor = start + 1;
    const row = {};
    for (const field of fields) {
      const raw = bytes.subarray(cursor, Math.min(bytes.byteLength, cursor + field.length));
      cursor += field.length;
      if (field.name) row[field.name] = dbfText(raw);
    }
    rows.push(row);
  }
  return { fields, rows };
}

/** Turn .shp polygon and polyline shapes into features. */
function parseShp(bytes, dbf, onSkip) {
  if (!bytes || bytes.byteLength < 100) throw new Error('This shapefile is not valid.');
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  if (view.getInt32(0, false) !== 9994) throw new Error('This shapefile is not valid.');
  const fileWords = view.getInt32(24, false);
  const end = Math.min(bytes.byteLength, fileWords > 0 ? fileWords * 2 : bytes.byteLength);
  const nameField = dbf.fields.find((field) => field.name.toLowerCase() === 'name')
    || dbf.fields.find((field) => field.type === 'C');
  const descriptionField = dbf.fields.find((field) => /^(description|notes)$/i.test(field.name));
  const features = [];
  let areaCount = 0;
  let lineCount = 0;
  let offset = 100;
  let recordIndex = 0;
  while (offset + 8 <= end && features.length < MAX_FEATURES) {
    const contentWords = view.getInt32(offset + 4, false);
    const contentStart = offset + 8;
    const contentEnd = contentStart + contentWords * 2;
    if (contentWords < 2 || contentEnd > end) throw new Error('This shapefile is not valid.');
    const position = recordIndex + 1;
    const row = dbf.rows[recordIndex] || {};
    recordIndex += 1;
    const shapeType = view.getInt32(contentStart, true);
    offset = contentEnd;
    if (shapeType === 0) continue;
    if (shapeType !== 3 && shapeType !== 5) {
      if (onSkip) onSkip(position, 'Use polygon or line shapes.');
      continue;
    }
    if (contentStart + 44 > contentEnd) throw new Error('This shapefile is not valid.');
    const numParts = view.getInt32(contentStart + 36, true);
    const numPoints = view.getInt32(contentStart + 40, true);
    const pointsStart = contentStart + 44 + numParts * 4;
    if (numParts < 0 || numPoints < 0 || pointsStart + numPoints * 16 > contentEnd) {
      throw new Error('This shapefile is not valid.');
    }
    const parts = [];
    for (let index = 0; index < numParts; index += 1) {
      parts.push(view.getInt32(contentStart + 44 + index * 4, true));
    }
    parts.push(numPoints);
    const name = nameField ? String(row[nameField.name] || '').slice(0, 120) : '';
    const description = descriptionField ? String(row[descriptionField.name] || '').slice(0, 2000) : '';
    if (shapeType === 3) {
      let added = 0;
      for (let part = 0; part < numParts; part += 1) {
        if (features.length >= MAX_FEATURES) break;
        const start = Math.max(0, Math.min(numPoints, parts[part]));
        const stop = Math.max(start, Math.min(numPoints, parts[part + 1]));
        const points = [];
        for (let index = start; index < stop; index += 1) {
          const x = view.getFloat64(pointsStart + index * 16, true);
          const y = view.getFloat64(pointsStart + index * 16 + 8, true);
          points.push(cleanPoint(y, x));
        }
        const line = cleanLine(points);
        if (!line) continue;
        lineCount += 1;
        added += 1;
        features.push({
          type: 'Feature',
          properties: { name: name || `Imported fence ${lineCount}`, description },
          geometry: { type: 'LineString', coordinates: line },
        });
      }
      if (!added && onSkip) onSkip(position, 'The geometry has no valid points.');
    } else {
      if (features.length >= MAX_FEATURES) continue;
      const rings = [];
      for (let part = 0; part < numParts; part += 1) {
        const start = Math.max(0, Math.min(numPoints, parts[part]));
        const stop = Math.max(start, Math.min(numPoints, parts[part + 1]));
        const points = [];
        for (let index = start; index < stop; index += 1) {
          const x = view.getFloat64(pointsStart + index * 16, true);
          const y = view.getFloat64(pointsStart + index * 16 + 8, true);
          points.push(cleanPoint(y, x));
        }
        const ring = cleanRing(points);
        if (ring) rings.push(ring);
      }
      if (!rings.length) {
        if (onSkip) onSkip(position, 'The geometry has no valid points.');
        continue;
      }
      let outer = rings[0];
      let outerArea = -1;
      for (const ring of rings) {
        let sum = 0;
        for (let index = 0; index + 1 < ring.length; index += 1) {
          sum += ring[index][0] * ring[index + 1][1] - ring[index + 1][0] * ring[index][1];
        }
        if (Math.abs(sum) > outerArea) {
          outerArea = Math.abs(sum);
          outer = ring;
        }
      }
      areaCount += 1;
      features.push({
        type: 'Feature',
        properties: { name: name || `Imported area ${areaCount}`, description },
        geometry: { type: 'Polygon', coordinates: [outer] },
      });
      if (rings.length > 1 && onSkip) onSkip(position, 'Inner rings are not imported.');
    }
  }
  return { type: 'FeatureCollection', features };
}

/** Read polygon and line shapes from the first shapefile in a ZIP. */
async function parseShapefileZip(bytes, options = {}) {
  const onSkip = typeof options.onSkip === 'function' ? options.onSkip : null;
  const entries = readZipDirectory(bytes, ZIP_ERRORS, MAX_KMZ_BYTES);
  const shapeEntry = entries.find((entry) => /\.shp$/i.test(entry.base));
  if (!shapeEntry) throw new Error('This ZIP file has no shapefile inside.');
  const stem = shapeEntry.base.replace(/\.shp$/i, '').toLowerCase();
  const dbfEntry = entries.find((entry) => /\.dbf$/i.test(entry.base)
    && entry.base.replace(/\.dbf$/i, '').toLowerCase() === stem);
  const prjEntry = entries.find((entry) => /\.prj$/i.test(entry.base)
    && entry.base.replace(/\.prj$/i, '').toLowerCase() === stem);
  if (prjEntry) {
    const prj = new TextDecoder('utf-8').decode(await extractZipEntry(bytes, prjEntry, options, ZIP_ERRORS));
    if (!/WGS[_\s]?(?:1984|84)|EPSG:4326/i.test(prj)) {
      throw new Error('Only shapefiles in WGS 84 can be imported.');
    }
  }
  const shpBytes = await extractZipEntry(bytes, shapeEntry, options, ZIP_ERRORS);
  const dbf = dbfEntry
    ? parseDbf(await extractZipEntry(bytes, dbfEntry, options, ZIP_ERRORS))
    : { fields: [], rows: [] };
  return parseShp(shpBytes, dbf, onSkip);
}

async function readInput(input) {
  if (typeof input === 'string') return input;
  const bytes = toBytes(input);
  if (bytes) return bytes;
  if (input && typeof input === 'object') {
    if (typeof input.name === 'string' && typeof input.text === 'function') {
      return await input.text();
    }
  }
  throw new Error('Choose a KML, KMZ, GPX, GeoJSON or shapefile ZIP map file.');
}

/**
 * Read a map file and return a GeoJSON FeatureCollection.
 * KML, KMZ, GPX and shapefile ZIP files become areas (Polygon) and fences (LineString).
 */
export async function parseMapFile(fileName, input, options = {}) {
  const name = String(fileName || '').toLowerCase();
  const extension = (name.match(/\.([a-z0-9]+)$/) || [])[1] || '';
  if (extension === 'zip') {
    const bytes = toBytes(input) || (input instanceof ArrayBuffer ? new Uint8Array(input) : null);
    if (!bytes) {
      if (input && typeof input.arrayBuffer === 'function') {
        return parseShapefileZip(new Uint8Array(await input.arrayBuffer()), options);
      }
      throw new Error('This shapefile ZIP could not be read.');
    }
    return parseShapefileZip(bytes, options);
  }
  if (extension === 'kmz') {
    const bytes = toBytes(input) || (input instanceof ArrayBuffer ? new Uint8Array(input) : null);
    if (!bytes) {
      if (input && typeof input.arrayBuffer === 'function') {
        return parseKml(await unzipKmz(await input.arrayBuffer()), options);
      }
      throw new Error('This KMZ file could not be read.');
    }
    return parseKml(await unzipKmz(bytes), options);
  }
  const text = await readInput(input);
  if (typeof text !== 'string' || !text.trim()) {
    throw new Error('This map file is empty.');
  }
  if (text.length > MAX_XML_CHARS) throw new Error('This map file is too large.');
  if (extension === 'kml') return parseKml(text, options);
  if (extension === 'gpx') return parseGpx(text, options);
  if (extension === 'geojson' || extension === 'json') {
    let data;
    try {
      data = JSON.parse(text);
    } catch {
      throw new Error('This GeoJSON file is not valid JSON.');
    }
    return cleanGeoJson(data, options.onSkip);
  }
  const trimmed = text.trim();
  if (trimmed.startsWith('{')) {
    try {
      return cleanGeoJson(JSON.parse(trimmed), options.onSkip);
    } catch {
      throw new Error('This map file is not valid.');
    }
  }
  if (/<kml[\s>]/i.test(trimmed)) return parseKml(text, options);
  if (/<gpx[\s>]/i.test(trimmed)) return parseGpx(text, options);
  throw new Error('Choose a KML, KMZ, GPX, GeoJSON or shapefile ZIP map file.');
}
