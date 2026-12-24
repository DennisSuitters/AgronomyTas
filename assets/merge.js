import { polygonAreaSqm } from './geo.js';

// About half a metre, so edges drawn by hand can still join.
const NEAR = 5e-6;

const same = (a, b) => Math.abs(a[0] - b[0]) < NEAR && Math.abs(a[1] - b[1]) < NEAR;

function clean(points) {
  const out = [];
  for (const point of points || []) {
    if (!Array.isArray(point) || point.length < 2) continue;
    const lat = Number(point[0]);
    const lng = Number(point[1]);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
    const last = out[out.length - 1];
    if (last && same(last, [lat, lng])) continue;
    out.push([lat, lng]);
  }
  if (out.length > 2 && same(out[0], out[out.length - 1])) out.pop();
  return out;
}

/**
 * Join two or more areas that share a full edge.
 * The shared edges are removed and the other edges become one ring.
 * It returns { points } or { error }.
 */
export function mergePolygons(...polygons) {
  const rings = polygons.map(clean);
  if (rings.length < 2 || rings.some((ring) => ring.length < 3)) {
    return { error: 'Each area needs a shape to merge.' };
  }

  const edges = [];
  rings.forEach((ring, ringIndex) => {
    ring.forEach((point, index) => {
      edges.push([ringIndex, point, ring[(index + 1) % ring.length]]);
    });
  });

  const used = edges.map(() => false);
  const kept = [];
  edges.forEach(([ringIndex, start, end], index) => {
    if (used[index]) return;
    const match = edges.findIndex(([otherIndex, otherStart, otherEnd], other) =>
      !used[other]
      && other !== index
      && otherIndex !== ringIndex
      && same(start, otherEnd)
      && same(end, otherStart));
    if (match >= 0) {
      used[index] = true;
      used[match] = true;
    } else {
      kept.push([start, end]);
    }
  });

  if (!kept.length || kept.length === edges.length) {
    return { error: 'These areas do not share an edge. Only areas that touch along a full edge can merge.' };
  }

  const ring = [];
  const [firstStart, firstEnd] = kept.shift();
  ring.push(firstStart, firstEnd);
  while (kept.length) {
    const end = ring[ring.length - 1];
    const next = kept.findIndex(([start]) => same(start, end));
    if (next < 0) {
      return { error: 'These areas do not join into one shape.' };
    }
    const [, point] = kept.splice(next, 1)[0];
    ring.push(point);
    if (same(point, ring[0])) break;
  }
  if (ring.length > 1 && same(ring[0], ring[ring.length - 1])) ring.pop();
  if (kept.length || ring.length < 3) {
    return { error: 'These areas do not join into one shape.' };
  }

  const total = rings.reduce((sum, points) => sum + polygonAreaSqm(points), 0);
  const merged = polygonAreaSqm(ring);
  if (Math.abs(merged - total) > Math.max(1, total * 0.01)) {
    return { error: 'These areas overlap or leave a gap. Merge areas that share one edge.' };
  }

  return { points: ring };
}
