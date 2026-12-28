import { polygonAreaSqm } from './geo.js';

// Points closer than this are the same place (about 0.5 m).
const NEAR = 5e-6;
// Working tolerance in metres for splitting edges and matching shared edges.
const EDGE_TOL = 0.05;
const POINT_TOL = 0.02;

const sameLatLng = (a, b) => Math.abs(a[0] - b[0]) < NEAR && Math.abs(a[1] - b[1]) < NEAR;

function clean(points) {
  const out = [];
  for (const point of points || []) {
    if (!Array.isArray(point) || point.length < 2) continue;
    const lat = Number(point[0]);
    const lng = Number(point[1]);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
    const last = out[out.length - 1];
    if (last && sameLatLng(last, [lat, lng])) continue;
    out.push([lat, lng]);
  }
  if (out.length > 2 && sameLatLng(out[0], out[out.length - 1])) out.pop();
  return out;
}

function planeFor(rings) {
  const lat0 = rings[0][0][0];
  const lng0 = rings[0][0][1];
  const perLng = 111320 * Math.max(Math.cos((lat0 * Math.PI) / 180), 0.01);
  const perLat = 110574;
  return {
    toXY: ([lat, lng]) => [(lng - lng0) * perLng, (lat - lat0) * perLat],
    toLatLng: ([x, y]) => [lat0 + y / perLat, lng0 + x / perLng],
  };
}

const closeXy = (a, b, tol = POINT_TOL) => Math.hypot(a[0] - b[0], a[1] - b[1]) <= tol;

function closestOnSegment(point, a, b) {
  const dx = b[0] - a[0];
  const dy = b[1] - a[1];
  const len2 = dx * dx + dy * dy;
  if (len2 < 1e-12) return { point: [a[0], a[1]], t: 0, dist: Math.hypot(point[0] - a[0], point[1] - a[1]) };
  const t = Math.max(0, Math.min(1, ((point[0] - a[0]) * dx + (point[1] - a[1]) * dy) / len2));
  const q = [a[0] + dx * t, a[1] + dy * t];
  return { point: q, t, dist: Math.hypot(point[0] - q[0], point[1] - q[1]) };
}

/** Move nearby vertices onto the other area so a small gap closes before the join. */
function closeGaps(rings, gapMetres) {
  if (gapMetres <= 0) return rings;
  const targets = rings.map((ring) => ring.map(() => null));
  rings.forEach((ring, ringIndex) => {
    ring.forEach((point, pointIndex) => {
      let best = null;
      rings.forEach((other, otherIndex) => {
        if (otherIndex === ringIndex) return;
        for (let i = 0; i < other.length; i += 1) {
          const hit = closestOnSegment(point, other[i], other[(i + 1) % other.length]);
          if (hit.dist > 0 && hit.dist <= gapMetres && (!best || hit.dist < best.dist)) {
            best = { point: hit.point, dist: hit.dist };
          }
        }
      });
      if (best) targets[ringIndex][pointIndex] = best.point;
    });
  });
  // Two corners that face each other across the gap meet halfway.
  rings.forEach((ring, ringIndex) => {
    ring.forEach((point, pointIndex) => {
      rings.forEach((other, otherIndex) => {
        if (otherIndex === ringIndex) return;
        other.forEach((otherPoint, otherIndex2) => {
          const dist = Math.hypot(point[0] - otherPoint[0], point[1] - otherPoint[1]);
          if (dist > 0.001 && dist <= gapMetres) {
            const mid = [(point[0] + otherPoint[0]) / 2, (point[1] + otherPoint[1]) / 2];
            targets[ringIndex][pointIndex] = mid;
            targets[otherIndex][otherIndex2] = mid;
          }
        });
      });
    });
  });
  return rings.map((ring, ringIndex) => ring.map((point, pointIndex) => targets[ringIndex][pointIndex] || point));
}

/** Split each edge where a vertex of another area lies on it. */
function splitEdges(rings) {
  return rings.map((ring, ringIndex) => {
    const out = [];
    for (let i = 0; i < ring.length; i += 1) {
      const a = ring[i];
      const b = ring[(i + 1) % ring.length];
      out.push(a);
      const hits = [];
      rings.forEach((other, otherIndex) => {
        if (otherIndex === ringIndex) return;
        other.forEach((point) => {
          const dx = b[0] - a[0];
          const dy = b[1] - a[1];
          const len2 = dx * dx + dy * dy;
          if (len2 < 1e-12) return;
          const t = ((point[0] - a[0]) * dx + (point[1] - a[1]) * dy) / len2;
          if (t <= 0.02 || t >= 0.98) return;
          const dist = Math.hypot(point[0] - (a[0] + dx * t), point[1] - (a[1] + dy * t));
          if (dist <= EDGE_TOL) hits.push({ t, point });
        });
      });
      hits.sort((left, right) => left.t - right.t);
      for (const hit of hits) {
        const last = out[out.length - 1];
        if (last && closeXy(last, hit.point, 0.001)) continue;
        out.push([hit.point[0], hit.point[1]]);
      }
    }
    return out;
  });
}

function dedupeRing(ring) {
  const out = [];
  for (const point of ring) {
    const last = out[out.length - 1];
    if (last && closeXy(last, point, 0.002)) continue;
    out.push(point);
  }
  if (out.length > 1 && closeXy(out[0], out[out.length - 1], 0.002)) out.pop();
  return out;
}

/**
 * Join two or more areas that touch along an edge or part of an edge.
 * A gap up to `gap` metres can be closed first.
 * The shared edges are removed and the other edges become one ring.
 * It returns { points } or { error }.
 */
export function mergePolygons(...args) {
  let options = {};
  if (args.length && !Array.isArray(args[args.length - 1])) {
    options = args.pop() || {};
  }
  const gap = Math.max(0, Math.min(5, Number(options.gap) || 0));
  const rings = args.map(clean);
  if (rings.length < 2 || rings.some((ring) => ring.length < 3)) {
    return { error: 'Each area needs a shape to merge.' };
  }

  const plane = planeFor(rings);
  let xy = rings.map((ring) => ring.map(plane.toXY));
  xy = closeGaps(xy, gap);
  xy = xy.map((ring, index) => (closeXy(ring[0], ring[ring.length - 1], 0.002) && ring.length > 3 ? ring.slice(0, -1) : ring));
  xy = splitEdges(xy);

  const edges = [];
  xy.forEach((ring, ringIndex) => {
    ring.forEach((point, index) => {
      edges.push([ringIndex, point, ring[(index + 1) % ring.length]]);
    });
  });
  const used = edges.map(() => false);
  const kept = [];
  for (let i = 0; i < edges.length; i += 1) {
    if (used[i]) continue;
    const [ringIndex, start, end] = edges[i];
    let match = -1;
    for (let j = 0; j < edges.length; j += 1) {
      if (used[j] || j === i) continue;
      const [otherRing, otherStart, otherEnd] = edges[j];
      if (otherRing === ringIndex) continue;
      if (closeXy(start, otherEnd) && closeXy(end, otherStart)) {
        match = j;
        break;
      }
    }
    if (match >= 0) {
      used[i] = true;
      used[match] = true;
      continue;
    }
    // Two edges in the same direction from different areas mean overlap.
    for (let j = 0; j < edges.length; j += 1) {
      if (used[j] || j === i) continue;
      const [otherRing, otherStart, otherEnd] = edges[j];
      if (otherRing !== ringIndex && closeXy(start, otherStart) && closeXy(end, otherEnd)) {
        return { error: 'These areas overlap. Move a point so they only touch, then merge.' };
      }
    }
    kept.push([start, end]);
  }

  if (!kept.length || kept.length === edges.length) {
    const hint = gap > 0
      ? 'These areas do not touch. Increase the gap to close, or move a point so they share an edge.'
      : 'These areas do not share an edge. Increase the gap to close, or move a point so they touch.';
    return { error: hint };
  }

  const ring = [];
  const [firstStart, firstEnd] = kept.shift();
  ring.push(firstStart, firstEnd);
  let guard = 0;
  while (kept.length && guard < edges.length + 2) {
    guard += 1;
    const end = ring[ring.length - 1];
    const next = kept.findIndex(([start]) => closeXy(start, end));
    if (next < 0) {
      return { error: 'These areas do not join into one shape.' };
    }
    const [, point] = kept.splice(next, 1)[0];
    ring.push(point);
    if (closeXy(point, ring[0])) break;
  }
  if (ring.length > 1 && closeXy(ring[0], ring[ring.length - 1], 0.002)) ring.pop();
  if (kept.length || ring.length < 3) {
    if (!kept.length && ring.length < 3) {
      return { error: 'These areas only touch at a corner. Move a point so they share part of an edge.' };
    }
    return { error: 'These areas do not join into one shape.' };
  }

  const points = ring.map(plane.toLatLng);
  const total = rings.reduce((sum, entry) => sum + polygonAreaSqm(entry), 0);
  const merged = polygonAreaSqm(points);
  if (Math.abs(merged - total) > Math.max(1, total * 0.01)) {
    return { error: 'These areas overlap or leave a gap. Move a point so they share an edge, or set a gap to close.' };
  }
  return { points };
}
