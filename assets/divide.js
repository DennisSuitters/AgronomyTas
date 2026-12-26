import { polygonAreaSqm, polylineLengthM } from './geo.js';

const MAX_PARTS = 100;
const MIN_AREA = 1;
const EPS = 1e-9;
const EPS_DISTANCE = 1e-6;
const ANGLE_STEP = 5;
const ANGLES = Array.from(
  { length: 180 / ANGLE_STEP },
  (_, index) => (index * ANGLE_STEP * Math.PI) / 180,
);

function cleanPolygon(points) {
  const cleaned = [];
  for (const point of points || []) {
    if (!Array.isArray(point) || point.length < 2) continue;
    const lat = Number(point[0]);
    const lng = Number(point[1]);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
    const last = cleaned[cleaned.length - 1];
    if (last && Math.abs(last[0] - lat) < 1e-12 && Math.abs(last[1] - lng) < 1e-12) continue;
    cleaned.push([lat, lng]);
  }
  if (cleaned.length > 2) {
    const first = cleaned[0];
    const last = cleaned[cleaned.length - 1];
    if (Math.abs(first[0] - last[0]) < 1e-12 && Math.abs(first[1] - last[1]) < 1e-12) cleaned.pop();
  }
  return cleaned.length >= 3 ? cleaned : [];
}

function bounds(points, axis) {
  let min = Infinity;
  let max = -Infinity;
  for (const point of points) {
    min = Math.min(min, point[axis]);
    max = Math.max(max, point[axis]);
  }
  return [min, max];
}

/** Keep the part of a polygon on one side of a latitude (axis 0) or longitude (axis 1) line. */
function clip(points, axis, cut, keepGreater) {
  const inside = (point) => (keepGreater ? point[axis] >= cut : point[axis] <= cut);
  const output = [];

  for (let index = 0; index < points.length; index += 1) {
    const start = points[index];
    const end = points[(index + 1) % points.length];
    const startIn = inside(start);
    const endIn = inside(end);
    if (startIn) output.push(start);
    if (startIn !== endIn) {
      const span = end[axis] - start[axis];
      if (Math.abs(span) < 1e-15) continue;
      const t = (cut - start[axis]) / span;
      const point = [
        start[0] + (end[0] - start[0]) * t,
        start[1] + (end[1] - start[1]) * t,
      ];
      point[axis] = cut;
      output.push(point);
    }
  }

  return cleanPolygon(output);
}

function clipBand(points, axis, low, high) {
  const result = clip(points, axis, low, true);
  return result.length ? clip(result, axis, high, false) : [];
}

/** Area in local metres. */
function localArea(points) {
  let sum = 0;
  for (let index = 0; index < points.length; index += 1) {
    const [x1, y1] = points[index];
    const [x2, y2] = points[(index + 1) % points.length];
    sum += x1 * y2 - x2 * y1;
  }
  return Math.abs(sum) / 2;
}

function areaBelow(points, axis, cut) {
  return localArea(clip(points, axis, cut, false));
}

/** Coordinate that leaves target square metres below it. */
function cutAtArea(points, axis, target) {
  const [min, max] = bounds(points, axis);
  let low = min;
  let high = max;
  for (let step = 0; step < 48; step += 1) {
    const mid = (low + high) / 2;
    if (areaBelow(points, axis, mid) < target) low = mid;
    else high = mid;
  }
  const span = max - min;
  const nudge = Math.max(span * 1e-6, EPS_DISTANCE * 2);
  return Math.min(max - nudge, (low + high) / 2 + nudge);
}

/** Local metre frame around the polygon centroid. */
function localFrame(points) {
  let lat0 = 0;
  let lng0 = 0;
  for (const point of points) {
    lat0 += point[0];
    lng0 += point[1];
  }
  lat0 /= points.length;
  lng0 /= points.length;
  const cosLat = Math.max(Math.cos((lat0 * Math.PI) / 180), 0.01);
  return {
    points: points.map(([lat, lng]) => [
      (lng - lng0) * 111320 * cosLat,
      (lat - lat0) * 110574,
    ]),
    toLatLng: ([x, y]) => [
      lat0 + y / 110574,
      lng0 + x / (111320 * cosLat),
    ],
  };
}

function rotate(points, angle) {
  const cos = Math.cos(angle);
  const sin = Math.sin(angle);
  return points.map(([x, y]) => [x * cos + y * sin, -x * sin + y * cos]);
}

function toWorld(points, angle, toLatLng) {
  const cos = Math.cos(angle);
  const sin = Math.sin(angle);
  return points.map(([x, y]) => toLatLng([x * cos - y * sin, x * sin + y * cos]));
}

function stripPiecesLocal(points, parts, forcedAxis = null) {
  const total = localArea(points);
  if (total <= MIN_AREA) return [];
  const [min0, max0] = bounds(points, 0);
  const [min1, max1] = bounds(points, 1);
  const axis = forcedAxis === 0 || forcedAxis === 1
    ? forcedAxis
    : (max1 - min1 >= max0 - min0 ? 0 : 1);
  const [min, max] = axis === 0 ? [min0, max0] : [min1, max1];
  const cuts = [min];

  for (let index = 1; index < parts; index += 1) {
    cuts.push(cutAtArea(points, axis, (total * index) / parts));
  }
  cuts.push(max);

  const pieces = [];
  for (let index = 0; index < parts; index += 1) {
    const piece = clipBand(points, axis, cuts[index], cuts[index + 1]);
    if (localArea(piece) > MIN_AREA) pieces.push(piece);
  }
  return pieces;
}

/**
 * Cut an area into near-square or rectangular pieces.
 * Rows get a share of the parts, then each row is cut into that many cells.
 */
function gridPiecesLocal(points, parts) {
  const total = localArea(points);
  if (total <= MIN_AREA) return [];
  const [min0, max0] = bounds(points, 0);
  const [min1, max1] = bounds(points, 1);
  const width = max1 - min1;
  const height = max0 - min0;
  if (width <= 0 || height <= 0) return [];

  const aspect = width / height;
  const rows = Math.max(1, Math.min(parts, Math.round(Math.sqrt(parts / Math.max(aspect, 1e-6)))));
  const base = Math.floor(parts / rows);
  const extra = parts % rows;
  const rowParts = Array.from({ length: rows }, (_, index) => base + (index < extra ? 1 : 0));

  const rowCuts = [min0];
  let used = 0;
  for (let row = 0; row < rows - 1; row += 1) {
    used += rowParts[row];
    rowCuts.push(cutAtArea(points, 0, (total * used) / parts));
  }
  rowCuts.push(max0);

  const pieces = [];
  for (let row = 0; row < rows; row += 1) {
    const band = clipBand(points, 0, rowCuts[row], rowCuts[row + 1]);
    const count = rowParts[row];
    if (!band.length) continue;
    if (count === 1) {
      pieces.push(band);
      continue;
    }

    const bandArea = localArea(band);
    const [bandMin, bandMax] = bounds(band, 1);
    const columnCuts = [bandMin];
    for (let column = 1; column < count; column += 1) {
      columnCuts.push(cutAtArea(band, 1, (bandArea * column) / count));
    }
    columnCuts.push(bandMax);
    for (let column = 0; column < count; column += 1) {
      const cell = clipBand(band, 1, columnCuts[column], columnCuts[column + 1]);
      if (localArea(cell) > MIN_AREA) pieces.push(cell);
    }
  }
  return pieces;
}

function cross(a, b, c) {
  return (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]);
}

function onSegment(a, b, point) {
  return (
    Math.min(a[0], b[0]) - EPS_DISTANCE <= point[0]
    && point[0] <= Math.max(a[0], b[0]) + EPS_DISTANCE
    && Math.min(a[1], b[1]) - EPS_DISTANCE <= point[1]
    && point[1] <= Math.max(a[1], b[1]) + EPS_DISTANCE
  );
}

/** True when a point lies on a segment, within a small distance. */
function pointOnSegment(a, b, point) {
  const length = Math.hypot(b[0] - a[0], b[1] - a[1]);
  if (length < EPS) return samePoint(a, point) || samePoint(b, point);
  if (Math.abs(cross(a, b, point)) / length > EPS_DISTANCE) return false;
  return onSegment(a, b, point);
}

function segmentsIntersect(a, b, c, d) {
  const d1 = cross(c, d, a);
  const d2 = cross(c, d, b);
  const d3 = cross(a, b, c);
  const d4 = cross(a, b, d);
  if (
    ((d1 > EPS && d2 < -EPS) || (d1 < -EPS && d2 > EPS))
    && ((d3 > EPS && d4 < -EPS) || (d3 < -EPS && d4 > EPS))
  ) {
    return true;
  }
  return pointOnSegment(c, d, a)
    || pointOnSegment(c, d, b)
    || pointOnSegment(a, b, c)
    || pointOnSegment(a, b, d);
}

function samePoint(a, b) {
  return Math.abs(a[0] - b[0]) < EPS && Math.abs(a[1] - b[1]) < EPS;
}

/** Adjacent edges may meet at one point, but they must not overlap. */
function edgesMeetAtOnePoint(a, b, c, d) {
  const shared = [];
  if (samePoint(a, c)) shared.push(a);
  if (samePoint(a, d)) shared.push(a);
  if (samePoint(b, c)) shared.push(b);
  if (samePoint(b, d)) shared.push(b);
  if (shared.length !== 1) return false;
  const point = shared[0];
  const other1 = samePoint(a, point) ? b : a;
  const other2 = samePoint(c, point) ? d : c;
  const turn = cross(point, other1, other2);
  if (Math.abs(turn) > EPS) return true;
  const dot = (other1[0] - point[0]) * (other2[0] - point[0])
    + (other1[1] - point[1]) * (other2[1] - point[1]);
  return dot < 0;
}

/** A simple polygon has no crossing, touching or overlapping edges. */
function isSimplePolygon(points) {
  const polygon = cleanPolygon(points);
  const count = polygon.length;
  if (count < 3 || localArea(polygon) <= MIN_AREA) return false;

  for (let first = 0; first < count; first += 1) {
    for (let second = first + 1; second < count; second += 1) {
      if (samePoint(polygon[first], polygon[second])) return false;
    }
  }

  for (let first = 0; first < count; first += 1) {
    const a = polygon[first];
    const b = polygon[(first + 1) % count];
    if (samePoint(a, b)) return false;
    for (let second = first + 1; second < count; second += 1) {
      const c = polygon[second];
      const d = polygon[(second + 1) % count];
      if (!segmentsIntersect(a, b, c, d)) continue;
      const adjacent = second === first + 1 || (first === 0 && second === count - 1);
      if (!adjacent || !edgesMeetAtOnePoint(a, b, c, d)) return false;
    }
  }
  return true;
}

function validSplit(pieces, total, parts, areaFn, checkShape) {
  if (pieces.length !== parts) return false;
  const areas = pieces.map((piece) => areaFn(piece));
  let sum = 0;
  for (let index = 0; index < pieces.length; index += 1) {
    if (checkShape && !isSimplePolygon(pieces[index])) return false;
    if (areas[index] <= MIN_AREA) return false;
    sum += areas[index];
  }
  if (Math.abs(sum - total) > Math.max(1, total * 0.005)) return false;
  const target = total / parts;
  return areas.every((area) => Math.abs(area - target) <= Math.max(1, target * 0.02));
}

/** Try angles that follow the existing boundary first, then the fixed steps. */
function splitAngles(points) {
  const list = [];
  const add = (angle) => {
    if (!list.some((other) => Math.abs(other - angle) < 1e-6)) list.push(angle);
  };
  const quarter = Math.PI / 2;
  const edgeAngles = [];
  for (let index = 0; index < points.length; index += 1) {
    const start = points[index];
    const end = points[(index + 1) % points.length];
    const dx = end[0] - start[0];
    const dy = end[1] - start[1];
    if (Math.hypot(dx, dy) < EPS) continue;
    const raw = Math.atan2(dy, dx);
    edgeAngles.push(((raw % quarter) + quarter) % quarter);
  }
  edgeAngles.sort((left, right) => left - right).forEach(add);
  ANGLES.forEach(add);
  return list;
}

/** Snap part points on the existing boundary onto the exact boundary lines. */
function snapToBoundary(pieces, polygon) {
  const snapDistance = 1e-4;
  const vertexDistance = 1e-5;
  return pieces.map((piece) => piece.map((point) => {
    const cosLat = Math.max(Math.cos((point[0] * Math.PI) / 180), 0.01);
    const distanceTo = (vertex) => Math.hypot(
      (vertex[1] - point[1]) * 111320 * cosLat,
      (vertex[0] - point[0]) * 110574,
    );
    let nearestVertex = null;
    let nearestVertexDistance = vertexDistance;
    for (const vertex of polygon) {
      const distance = distanceTo(vertex);
      if (distance <= nearestVertexDistance) {
        nearestVertexDistance = distance;
        nearestVertex = vertex;
      }
    }
    if (nearestVertex) return [nearestVertex[0], nearestVertex[1]];

    let best = null;
    for (let index = 0; index < polygon.length; index += 1) {
      const start = polygon[index];
      const end = polygon[(index + 1) % polygon.length];
      const ax = (start[1] - point[1]) * 111320 * cosLat;
      const ay = (start[0] - point[0]) * 110574;
      const bx = (end[1] - point[1]) * 111320 * cosLat;
      const by = (end[0] - point[0]) * 110574;
      const dx = bx - ax;
      const dy = by - ay;
      const lengthSq = dx * dx + dy * dy;
      if (lengthSq < EPS) continue;
      const t = Math.max(0, Math.min(1, -(ax * dx + ay * dy) / lengthSq));
      const distance = Math.hypot(ax + dx * t, ay + dy * t);
      if (distance < snapDistance && (!best || distance < best.distance)) {
        best = { start, end, t, distance };
      }
    }
    if (!best) return [point[0], point[1]];
    const t = Math.round(best.t * 1e12) / 1e12;
    return [
      best.start[0] + (best.end[0] - best.start[0]) * t,
      best.start[1] + (best.end[1] - best.start[1]) * t,
    ];
  }));
}

function findSplit(points, parts, splitLocal) {
  const frame = localFrame(points);
  const localTotal = localArea(frame.points);
  const total = polygonAreaSqm(points);
  for (const angle of splitAngles(frame.points)) {
    const local = splitLocal(rotate(frame.points, angle), parts);
    if (!local.length || !validSplit(local, localTotal, parts, localArea, true)) continue;
    const pieces = snapToBoundary(
      local.map((piece) => toWorld(piece, angle, frame.toLatLng)),
      points,
    );
    if (validSplit(pieces, total, parts, polygonAreaSqm, false)) return pieces;
  }
  return [];
}

/**
 * Divide a polygon into equal-area parts.
 * style: "grid" makes compact rectangles; "strips" makes parallel strips.
 * Returns [points, ...] for each part. It does not change the original.
 */
export function dividePolygon(points, { parts = 2, style = 'grid' } = {}) {
  const polygon = cleanPolygon(points);
  const count = Math.max(1, Math.min(MAX_PARTS, Math.round(Number(parts) || 0)));
  if (polygon.length < 3 || count < 2) return [];
  return findSplit(polygon, count, style === 'strips' ? stripPiecesLocal : gridPiecesLocal);
}

/**
 * Divide a polygon into equal-area strips that run along a compass bearing.
 * bearing is degrees clockwise from north: 0 makes north-south cut lines.
 * It does not change the original area.
 */
export function dividePolygonAlongBearing(points, { parts = 2, bearing = 0 } = {}) {
  const polygon = cleanPolygon(points);
  const count = Math.max(1, Math.min(MAX_PARTS, Math.round(Number(parts) || 0)));
  if (polygon.length < 3 || count < 2) return [];
  const frame = localFrame(polygon);
  const degrees = Number(bearing);
  if (!Number.isFinite(degrees)) return [];
  // Turn the points so the cut lines run along the bearing, then cut across them.
  const angle = -(((((degrees % 360) + 360) % 360) * Math.PI) / 180);
  const localTotal = localArea(frame.points);
  const total = polygonAreaSqm(polygon);
  const local = stripPiecesLocal(rotate(frame.points, angle), count, 0);
  if (!local.length || !validSplit(local, localTotal, count, localArea, true)) return [];
  const pieces = snapToBoundary(
    local.map((piece) => toWorld(piece, angle, frame.toLatLng)),
    polygon,
  );
  return validSplit(pieces, total, count, polygonAreaSqm, false) ? pieces : [];
}

/** Closed perimeter length in metres for [lat, lng] points. */
function perimeterMetres(points) {
  if (!Array.isArray(points) || points.length < 3) return 0;
  return polylineLengthM([...points, points[0]]);
}

/**
 * The parts that are thinner than minWidth metres, measured as 2 × area ÷ perimeter.
 * A long, thin strip has a small measure; a square does not.
 */
export function narrowParts(pieces, minWidth = 1.5) {
  const list = Array.isArray(pieces) ? pieces : [];
  const limit = Math.max(0.01, Number(minWidth) || 1.5);
  return list.filter((piece) => {
    const area = polygonAreaSqm(piece);
    const perimeter = perimeterMetres(piece);
    if (!(area > 0) || !(perimeter > 0)) return false;
    return (2 * area) / perimeter < limit;
  });
}

export function divisionCount(totalSqm, targetSqm) {
  if (!Number.isFinite(totalSqm) || !Number.isFinite(targetSqm) || totalSqm <= 0 || targetSqm <= 0) return 0;
  return Math.max(1, Math.min(MAX_PARTS, Math.round(totalSqm / targetSqm)));
}

export { MAX_PARTS };
