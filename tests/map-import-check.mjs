import assert from 'node:assert/strict';
import zlib from 'node:zlib';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

// The project has no package.json type module, so load a temp .mjs copy.
const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'aurora-map-import-'));
const tempModule = path.join(tempDir, 'map-import.mjs');
fs.copyFileSync(new URL('../assets/map-import.js', import.meta.url), tempModule);
const { parseMapFile, unzipKmz } = await import(pathToFileURL(tempModule).href);
process.on('exit', () => { try { fs.rmSync(tempDir, { recursive: true, force: true }); } catch { /* ignore */ } });

function u16(value) {
  const out = Buffer.alloc(2);
  out.writeUInt16LE(value, 0);
  return out;
}
function u32(value) {
  const out = Buffer.alloc(4);
  out.writeUInt32LE(value >>> 0, 0);
  return out;
}
function makeZip(fileName, content, method = 0) {
  const name = Buffer.from(fileName, 'utf8');
  const data = Buffer.from(content, 'utf8');
  const body = method === 8 ? zlib.deflateRawSync(data) : data;
  const local = Buffer.concat([
    u32(0x04034b50), u16(20), u16(0), u16(method), u16(0), u16(0), u32(0),
    u32(body.length), u32(data.length), u16(name.length), u16(0), name, body,
  ]);
  const central = Buffer.concat([
    u32(0x02014b50), u16(20), u16(20), u16(0), u16(method), u16(0), u16(0), u32(0),
    u32(body.length), u32(data.length), u16(name.length), u16(0), u16(0), u16(0), u16(0), u32(0),
    u32(0), name,
  ]);
  const eocd = Buffer.concat([
    u32(0x06054b50), u16(0), u16(0), u16(1), u16(1), u32(central.length), u32(local.length), u16(0),
  ]);
  return Buffer.concat([local, central, eocd]);
}

const kml = `<?xml version="1.0"?>
<kml xmlns="http://www.opengis.net/kml/2.2"><Document>
  <Placemark><name>East paddock</name><description>Good grass</description>
    <Polygon><outerBoundaryIs><LinearRing><coordinates>
      144.70,-37.65,0 144.72,-37.65,0 144.72,-37.67,0 144.70,-37.67,0 144.70,-37.65,0
    </coordinates></LinearRing></outerBoundaryIs></Polygon>
  </Placemark>
  <Placemark><name>Lane fence</name>
    <LineString><coordinates>144.70,-37.65 144.72,-37.67</coordinates></LineString>
  </Placemark>
  <Placemark><name>Water point</name><Point><coordinates>144.71,-37.66</coordinates></Point></Placemark>
  <Placemark><name>Split block</name><MultiGeometry>
    <Polygon><outerBoundaryIs><LinearRing><coordinates>144.73,-37.65 144.74,-37.65 144.74,-37.66 144.73,-37.66 144.73,-37.65</coordinates></LinearRing></outerBoundaryIs></Polygon>
    <LineString><coordinates>144.73,-37.65 144.74,-37.66</coordinates></LineString>
  </MultiGeometry></Placemark>
</Document></kml>`;

const kmlResult = await parseMapFile('farm.kml', kml);
assert.equal(kmlResult.type, 'FeatureCollection');
assert.equal(kmlResult.features.length, 4);
assert.equal(kmlResult.features[0].geometry.type, 'Polygon');
assert.equal(kmlResult.features[0].properties.name, 'East paddock');
assert.equal(kmlResult.features[0].properties.description, 'Good grass');
assert.equal(kmlResult.features[0].geometry.coordinates[0].length, 5);
assert.deepEqual(kmlResult.features[0].geometry.coordinates[0][0], [144.7, -37.65]);
assert.equal(kmlResult.features[1].geometry.type, 'LineString');
assert.equal(kmlResult.features[1].properties.name, 'Lane fence');
assert.equal(kmlResult.features[2].properties.name, 'Split block');
assert.equal(kmlResult.features[2].geometry.type, 'Polygon');
assert.equal(kmlResult.features[3].geometry.type, 'LineString');

const gpx = `<?xml version="1.0"?><gpx xmlns="http://www.topografix.com/GPX/1/1">
  <trk><name>North track</name><trkseg>
    <trkpt lat="-37.65" lon="144.70"/><trkpt lat="-37.66" lon="144.71"/>
    <trkpt lat="-37.66" lon="144.71"/><trkpt lat="-37.67" lon="144.72"/>
  </trkseg></trk>
  <rte><name>River route</name><rtept lat="-37.60" lon="144.60"/><rtept lat="-37.61" lon="144.61"/></rte>
  <wpt lat="-37.65" lon="144.70"><name>Gate</name></wpt>
</gpx>`;
const gpxResult = await parseMapFile('walk.gpx', gpx);
assert.equal(gpxResult.features.length, 2);
assert.equal(gpxResult.features[0].properties.name, 'North track');
assert.equal(gpxResult.features[0].geometry.coordinates.length, 3);
assert.equal(gpxResult.features[1].properties.name, 'River route');

const geo = JSON.stringify({
  type: 'FeatureCollection',
  features: [
    { type: 'Feature', properties: { name: 'Geo area' }, geometry: { type: 'Polygon', coordinates: [[[144.7, -37.65], [144.71, -37.65], [144.71, -37.66], [144.7, -37.65]]] } },
    { type: 'Feature', properties: { name: 'Bad area' }, geometry: { type: 'Polygon', coordinates: [[[999, 999], [1, 2]]] } },
  ],
});
const geoResult = await parseMapFile('map.geojson', geo);
assert.equal(geoResult.features.length, 1);
assert.equal(geoResult.features[0].properties.name, 'Geo area');

const storedZip = makeZip('doc.kml', kml, 0);
const storedResult = await parseMapFile('farm.kmz', storedZip);
assert.equal(storedResult.features.length, 4);
assert.equal(await unzipKmz(storedZip, {}).then((text) => text.includes('East paddock')), true);
const deflatedZip = makeZip('folder/doc.kml', kml, 8);
const deflatedText = await unzipKmz(deflatedZip, { inflateRaw: (bytes) => zlib.inflateRawSync(bytes) });
assert.equal(deflatedText.includes('East paddock'), true);

const spacedKml = `<?xml version="1.0"?>
<kml xmlns="http://www.opengis.net/kml/2.2"><Document>
  <Placemark><name>Spaced paddock</name><description>Space after comma</description>
    <Polygon><outerBoundaryIs><LinearRing><coordinates>
      144.70, -37.65, 0
      144.72, -37.65, 0
      144.72, -37.67, 0
      144.70, -37.67, 0
      144.70, -37.65, 0
    </coordinates></LinearRing></outerBoundaryIs></Polygon>
  </Placemark>
</Document></kml>`;
const spacedResult = await parseMapFile('spaced.kml', spacedKml);
assert.equal(spacedResult.features.length, 1);
assert.equal(spacedResult.features[0].geometry.coordinates[0].length, 5);
assert.deepEqual(spacedResult.features[0].geometry.coordinates[0][0], [144.7, -37.65]);
assert.deepEqual(spacedResult.features[0].geometry.coordinates[0][2], [144.72, -37.67]);
assert.equal(spacedResult.features[0].properties.description, 'Space after comma');

let badRejected = false;
try { await parseMapFile('empty.kmz', new Uint8Array([1, 2, 3])); } catch { badRejected = true; }
assert.equal(badRejected, true);

/* Skipped item reports for KML and GPX. */
const kmlSkips = [];
const kmlWarn = `<?xml version="1.0"?>
<kml xmlns="http://www.opengis.net/kml/2.2"><Document>
  <Placemark><name>Point only</name><Point><coordinates>144.70,-37.65</coordinates></Point></Placemark>
  <Placemark><name>Mixed</name><Point><coordinates>144.70,-37.65</coordinates></Point>
    <Polygon><outerBoundaryIs><LinearRing><coordinates>144.70,-37.65 144.71,-37.65 144.71,-37.66 144.70,-37.65</coordinates></LinearRing></outerBoundaryIs></Polygon>
  </Placemark>
  <Placemark><name>Hole</name>
    <Polygon>
      <outerBoundaryIs><LinearRing><coordinates>144.70,-37.65 144.72,-37.65 144.72,-37.67 144.70,-37.67 144.70,-37.65</coordinates></LinearRing></outerBoundaryIs>
      <innerBoundaryIs><LinearRing><coordinates>144.705,-37.655 144.71,-37.655 144.71,-37.66 144.705,-37.655</coordinates></LinearRing></innerBoundaryIs>
    </Polygon>
  </Placemark>
</Document></kml>`;
const kmlWarnResult = await parseMapFile('warn.kml', kmlWarn, {
  onSkip: (position, reason) => kmlSkips.push([position, reason]),
});
assert.equal(kmlWarnResult.features.length, 2);
assert.deepEqual(kmlSkips.filter(([position]) => position === 1), [[1, 'Point placemarks are not imported.']]);
assert.deepEqual(kmlSkips.filter(([position]) => position === 2), [[2, 'Points inside placemarks are not imported.']]);
assert.deepEqual(kmlSkips.filter(([position]) => position === 3), [[3, 'Inner rings are not imported.']]);

const gpxSkips = [];
const gpxWarnResult = await parseMapFile('warn.gpx', gpx, {
  onSkip: (position, reason) => gpxSkips.push([position, reason]),
});
assert.equal(gpxWarnResult.features.length, 2);
assert.deepEqual(gpxSkips, [[1, 'GPX waypoints are not imported.']]);

/* Shapefile ZIP import. */
function makeZipEntries(entries) {
  const locals = [];
  const centrals = [];
  let offset = 0;
  for (const entry of entries) {
    const name = Buffer.from(entry.name, 'utf8');
    const data = Buffer.isBuffer(entry.content) ? entry.content : Buffer.from(String(entry.content), 'utf8');
    const local = Buffer.concat([
      u32(0x04034b50), u16(20), u16(0), u16(0), u16(0), u16(0), u32(0),
      u32(data.length), u32(data.length), u16(name.length), u16(0), name, data,
    ]);
    const central = Buffer.concat([
      u32(0x02014b50), u16(20), u16(20), u16(0), u16(0), u16(0), u16(0), u32(0),
      u32(data.length), u32(data.length), u16(name.length), u16(0), u16(0), u16(0), u16(0),
      u32(0), u32(offset), name,
    ]);
    locals.push(local);
    centrals.push(central);
    offset += local.length;
  }
  const localBuf = Buffer.concat(locals);
  const centralBuf = Buffer.concat(centrals);
  const eocd = Buffer.concat([
    u32(0x06054b50), u16(0), u16(0), u16(entries.length), u16(entries.length),
    u32(centralBuf.length), u32(localBuf.length), u16(0),
  ]);
  return Buffer.concat([localBuf, centralBuf, eocd]);
}

function dbfBuffer(fields, rows) {
  const recordLength = 1 + fields.reduce((sum, field) => sum + field.length, 0);
  const headerLength = 32 + fields.length * 32 + 1;
  const header = Buffer.alloc(headerLength);
  header[0] = 0x03;
  header.writeUInt32LE(rows.length, 4);
  header.writeUInt16LE(headerLength, 8);
  header.writeUInt16LE(recordLength, 10);
  fields.forEach((field, index) => {
    const at = 32 + index * 32;
    header.write(field.name.slice(0, 10), at, 'ascii');
    header[at + 11] = (field.type || 'C').charCodeAt(0);
    header[at + 16] = field.length;
  });
  header[headerLength - 1] = 0x0d;
  const records = rows.map((row) => {
    const record = Buffer.alloc(recordLength, 0x20);
    record[0] = 0x20;
    let cursor = 1;
    for (const field of fields) {
      const text = Buffer.from(String(row[field.name] ?? ''), 'utf8');
      text.copy(record, cursor, 0, Math.min(text.length, field.length));
      cursor += field.length;
    }
    return record;
  });
  return Buffer.concat([header, ...records, Buffer.from([0x1a])]);
}

function shpBuffer(shapeType, shapes) {
  const records = shapes.map((parts, index) => {
    const points = parts.flat();
    const starts = [];
    let start = 0;
    for (const part of parts) {
      starts.push(start);
      start += part.length;
    }
    const content = Buffer.alloc(4 + 32 + 4 + 4 + starts.length * 4 + points.length * 16);
    content.writeInt32LE(shapeType, 0);
    const xs = points.map((point) => point[0]);
    const ys = points.map((point) => point[1]);
    let at = 4;
    content.writeDoubleLE(Math.min(...xs), at); at += 8;
    content.writeDoubleLE(Math.min(...ys), at); at += 8;
    content.writeDoubleLE(Math.max(...xs), at); at += 8;
    content.writeDoubleLE(Math.max(...ys), at); at += 8;
    content.writeInt32LE(starts.length, at); at += 4;
    content.writeInt32LE(points.length, at); at += 4;
    for (const partStart of starts) {
      content.writeInt32LE(partStart, at);
      at += 4;
    }
    for (const [lng, lat] of points) {
      content.writeDoubleLE(lng, at); at += 8;
      content.writeDoubleLE(lat, at); at += 8;
    }
    const recordHeader = Buffer.alloc(8);
    recordHeader.writeInt32BE(index + 1, 0);
    recordHeader.writeInt32BE(content.length / 2, 4);
    return Buffer.concat([recordHeader, content]);
  });
  const body = Buffer.concat(records);
  const header = Buffer.alloc(100);
  header.writeInt32BE(9994, 0);
  header.writeInt32BE((100 + body.length) / 2, 24);
  header.writeInt32LE(1000, 28);
  header.writeInt32LE(shapeType, 32);
  return Buffer.concat([header, body]);
}

const wgs84Prj = 'GEOGCS["WGS 84",DATUM["WGS_1984"]]';
const polyZip = makeZipEntries([
  { name: 'farm.shp', content: shpBuffer(5, [[[[144.70, -37.65], [144.71, -37.65], [144.711, -37.66], [144.70, -37.66], [144.70, -37.65]]]]) },
  { name: 'farm.dbf', content: dbfBuffer([
    { name: 'name', type: 'C', length: 40 },
    { name: 'notes', type: 'C', length: 60 },
  ], [{ name: 'Shape paddock', notes: 'From GIS' }]) },
  { name: 'farm.prj', content: wgs84Prj },
]);
const polyZipResult = await parseMapFile('farm.zip', polyZip);
assert.equal(polyZipResult.features.length, 1);
assert.equal(polyZipResult.features[0].properties.name, 'Shape paddock');
assert.equal(polyZipResult.features[0].properties.description, 'From GIS');
assert.equal(polyZipResult.features[0].geometry.type, 'Polygon');
assert.equal(polyZipResult.features[0].geometry.coordinates[0].length, 5);
assert.deepEqual(polyZipResult.features[0].geometry.coordinates[0][0], [144.7, -37.65]);

const lineZip = makeZipEntries([
  { name: 'lanes.shp', content: shpBuffer(3, [[[[144.70, -37.65], [144.72, -37.67]]]]) },
  { name: 'lanes.dbf', content: dbfBuffer([{ name: 'NAME', type: 'C', length: 40 }], [{ NAME: 'Shape lane' }]) },
]);
const lineZipResult = await parseMapFile('lanes.zip', lineZip);
assert.equal(lineZipResult.features.length, 1);
assert.equal(lineZipResult.features[0].properties.name, 'Shape lane');
assert.equal(lineZipResult.features[0].geometry.type, 'LineString');
assert.deepEqual(lineZipResult.features[0].geometry.coordinates, [[144.7, -37.65], [144.72, -37.67]]);

const unnamedZip = makeZipEntries([
  { name: 'block.shp', content: shpBuffer(5, [[[[144.70, -37.65], [144.71, -37.65], [144.71, -37.66], [144.70, -37.65]]]]) },
]);
const unnamedResult = await parseMapFile('block.zip', unnamedZip);
assert.equal(unnamedResult.features[0].properties.name, 'Imported area 1');

const holeSkips = [];
const holeZip = makeZipEntries([
  { name: 'holes.shp', content: shpBuffer(5, [[
    [[144.70, -37.65], [144.72, -37.65], [144.72, -37.67], [144.70, -37.67], [144.70, -37.65]],
    [[144.705, -37.655], [144.71, -37.655], [144.71, -37.66], [144.705, -37.655]],
  ]]) },
]);
const holeResult = await parseMapFile('holes.zip', holeZip, {
  onSkip: (position, reason) => holeSkips.push([position, reason]),
});
assert.equal(holeResult.features.length, 1);
assert.deepEqual(holeSkips, [[1, 'Inner rings are not imported.']]);

const holeFirstSkips = [];
const holeFirstResult = await parseMapFile('holes-first.zip', makeZipEntries([
  { name: 'holes.shp', content: shpBuffer(5, [[
    [[144.705, -37.655], [144.71, -37.655], [144.71, -37.66], [144.705, -37.655]],
    [[144.70, -37.65], [144.72, -37.65], [144.72, -37.67], [144.70, -37.67], [144.70, -37.65]],
  ]]) },
]), {
  onSkip: (position, reason) => holeFirstSkips.push([position, reason]),
});
assert.equal(holeFirstResult.features.length, 1);
assert.deepEqual(holeFirstResult.features[0].geometry.coordinates[0][0], [144.7, -37.65]);
assert.deepEqual(holeFirstSkips, [[1, 'Inner rings are not imported.']]);

const pointSkips = [];
const pointShpZip = makeZipEntries([
  { name: 'points.shp', content: shpBuffer(1, [[[[144.70, -37.65]]]]) },
]);
const pointShpResult = await parseMapFile('points.zip', pointShpZip, {
  onSkip: (position, reason) => pointSkips.push([position, reason]),
});
assert.equal(pointShpResult.features.length, 0);
assert.deepEqual(pointSkips, [[1, 'Use polygon or line shapes.']]);

let badPrjRejected = false;
try { await parseMapFile('nad.zip', makeZipEntries([
  { name: 'farm.shp', content: shpBuffer(5, [[[[144.70, -37.65], [144.71, -37.65], [144.71, -37.66], [144.70, -37.65]]]]) },
  { name: 'farm.prj', content: 'PROJCS["NAD27"]' },
])); } catch (error) { badPrjRejected = error.message === 'Only shapefiles in WGS 84 can be imported.'; }
assert.equal(badPrjRejected, true);

let noShpRejected = false;
try { await parseMapFile('none.zip', makeZipEntries([{ name: 'readme.txt', content: 'hello' }])); } catch (error) { noShpRejected = error.message === 'This ZIP file has no shapefile inside.'; }
assert.equal(noShpRejected, true);

console.log('MAP IMPORT CHECK PASS');
