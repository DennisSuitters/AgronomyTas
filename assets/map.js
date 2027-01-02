import {
  polygonAreaSqm,
  polygonCentroid,
  polylineLengthM,
  perimeterM,
  lineMidpoint,
  pointInPolygon,
  formatArea,
  formatAreaAuto,
  formatLength,
  healthColor,
  spreadPosition,
  clamp,
  categoryLabel,
  fenceDash,
  gateGeometry,
  gateLabel,
  perimeterFractionNear,
  rotatePoints,
  shapeCheck,
  circlePoints,
  circleRadiusMetres,
  isTreeFeature,
} from './geo.js';

export const SECTION_COLORS = ['#f4e285', '#f2c14e', '#ef9a3f', '#d95f2b', '#a51c1c'];
export const SECTION_TYPE_LABELS = { pest: 'Pest', bad_soil: 'Bad soil', problem_weed: 'Problem weed' };

export function sectionPointsFor(section) {
  const lat = Number(section?.lat);
  const lng = Number(section?.lng);
  const width = Number(section?.width_m);
  const height = Number(section?.height_m);
  const rotation = Number(section?.rotation_deg) || 0;
  if (![lat, lng, width, height].every(Number.isFinite) || width <= 0 || height <= 0) {
    return Array.isArray(section?.points) ? section.points : [];
  }
  const angle = rotation * Math.PI / 180;
  const cos = Math.cos(angle);
  const sin = Math.sin(angle);
  const metresLng = 111320 * Math.max(0.01, Math.cos(lat * Math.PI / 180));
  const corners = [[-width / 2, -height / 2], [width / 2, -height / 2], [width / 2, height / 2], [-width / 2, height / 2]];
  return corners.map(([x, y]) => [
    Number((lat + (x * sin + y * cos) / 110574).toFixed(7)),
    Number((lng + (x * cos - y * sin) / metresLng).toFixed(7)),
  ]);
}

const TILE = 256;
const MIN_ZOOM = 3;
const MAX_ZOOM = 24;
const WHEEL_ZOOM_STEP = 80;
const WHEEL_ZOOM_COOLDOWN = 220;
const GRID_MAX_MPP = 0.12;
const VEIL_MAX_MPP = 0.04;
const GATE_HANDLE_RADIUS = 7;
const ROTATE_HANDLE_RADIUS = 10;
const ROTATE_HANDLE_ARROW_RADIUS = 4.2;
const ROTATE_HANDLE_GAP = 34;
const SECTION_HANDLE_RADIUS = 6.5;
const TREE_HANDLE_RADIUS = 10;
const TREE_TOUCH_RADIUS = 24;
const TREE_FOLIAGE_COLOR = '#4f8a4b';
const LABEL_PHOTO = 32;
const LABEL_PHOTO_PAD = 4;
const LABEL_PHOTO_GAP = 6;
const LABEL_PLANT_PHOTO = 24;
const LABEL_PLANT_GAP = 3;
const LABEL_PLANT_MAX = 3;
const LABEL_ACTION = 20;
const LABEL_ACTION_SPACE = LABEL_ACTION + 8;
const FONT = 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';

/* ----------------------------- equipment icons ---------------------------- */

const EQUIPMENT_COLORS = {
  tractor: '#2f8f46', implement: '#8a765d', irrigator: '#2a7f9e', harvester: '#d98a1f',
  sprayer: '#2a7f9e', vehicle: '#64748b', atv: '#b45309', trailer: '#9a6b3f',
  seeder: '#b08a4f', baler: '#ca8a04', mower: '#16a34a', other: '#475569',
  loader: '#475569', telehandler: '#52606d', skid_steer: '#64748b', forklift: '#b7791f',
  excavator: '#c2410c', dozer: '#ca8a04', grader: '#a16207',
  backhoe: '#c2410c', backhoe_attachment: '#b45309',
  slasher: '#3f8f4f', mulcher: '#15803d', plough: '#7c6f5a', cultivator: '#8b7b63',
  harrow: '#7f8c5a', rotary_hoe: '#6b8e23', ripper: '#6d5a44', roller: '#64748b',
  spreader: '#0f766e', post_hole_digger: '#78644a', post_driver: '#6b5b45',
  carry_all: '#8b5a2b', bale_wrapper: '#a16207', hay_rake: '#84a748',
  feed_mixer: '#9a6b3f', water_cart: '#2a7f9e', mobile_yards: '#64748b', auger: '#8a765d',
  chipper: '#15803d', log_splitter: '#166534', stump_grinder: '#4d7c0f',
  lucas_mill: '#8a6d3b', bandsaw_mill: '#7c5c3a', sawmill: '#6f4f2f',
};

const EQUIPMENT_ICON_ALIASES = {
  slasher: 'mower', mulcher: 'mower', spreader: 'seeder', bale_wrapper: 'baler',
  plough: 'implement', cultivator: 'implement', harrow: 'implement', rotary_hoe: 'implement',
  ripper: 'implement', roller: 'implement', post_hole_digger: 'implement', post_driver: 'implement',
  hay_rake: 'implement', auger: 'implement', chipper: 'implement', log_splitter: 'implement', stump_grinder: 'implement',
  carry_all: 'trailer', feed_mixer: 'trailer', water_cart: 'trailer', mobile_yards: 'trailer',
};

function roundRect(ctx, x, y, w, h, r) {
  const radius = Math.min(Math.abs(w), Math.abs(h), r || 0);
  ctx.beginPath();
  ctx.moveTo(x + radius, y);
  ctx.lineTo(x + w - radius, y);
  ctx.quadraticCurveTo(x + w, y, x + w, y + radius);
  ctx.lineTo(x + w, y + h - radius);
  ctx.quadraticCurveTo(x + w, y + h, x + w - radius, y + h);
  ctx.lineTo(x + radius, y + h);
  ctx.quadraticCurveTo(x, y + h, x, y + h - radius);
  ctx.lineTo(x, y + radius);
  ctx.quadraticCurveTo(x, y, x + radius, y);
  ctx.closePath();
}

function equipmentWheel(ctx, x, y, w, h) {
  ctx.save();
  ctx.fillStyle = '#1f2937';
  roundRect(ctx, x - w / 2, y - h / 2, w, h, Math.min(w, h) * 0.28);
  ctx.fill();
  ctx.fillStyle = '#f2c94c';
  roundRect(ctx, x - w * 0.22, y - h * 0.28, w * 0.44, h * 0.56, Math.min(w, h) * 0.16);
  ctx.fill();
  ctx.restore();
}

/** Draw one top-down farm machine. Local +x is the front of the machine. */
function drawEquipmentIcon(ctx, type, w, h, color) {
  const x = -w / 2;
  const y = -h / 2;
  const dark = 'rgba(17, 24, 39, 0.82)';
  const glass = '#bae6fd';
  const light = '#fde68a';
  type = EQUIPMENT_ICON_ALIASES[type] || type;
  ctx.lineJoin = 'round';
  const body = (bx, by, bw, bh, r, fill = color) => {
    ctx.fillStyle = fill; roundRect(ctx, bx, by, bw, bh, r); ctx.fill();
    ctx.strokeStyle = dark; ctx.lineWidth = Math.max(1, Math.min(w, h) * 0.035); ctx.stroke();
  };
  if (type === 'tractor') {
    // Big rear wheels and smaller front wheels sit outside the body.
    equipmentWheel(ctx, x + w * 0.74, y + h * 0.25, w * 0.32, h * 0.28);
    equipmentWheel(ctx, x + w * 0.74, y + h * 0.75, w * 0.32, h * 0.28);
    equipmentWheel(ctx, x + w * 0.22, y + h * 0.29, w * 0.24, h * 0.22);
    equipmentWheel(ctx, x + w * 0.22, y + h * 0.71, w * 0.24, h * 0.22);
    body(x + w * 0.08, y + h * 0.38, w * 0.82, h * 0.24, h * 0.06);
    body(x + w * 0.08, y + h * 0.30, w * 0.34, h * 0.40, h * 0.06, '#1d5e30');
    ctx.fillStyle = glass; roundRect(ctx, x + w * 0.12, y + h * 0.35, w * 0.22, h * 0.30, h * 0.04); ctx.fill();
    ctx.fillStyle = light; roundRect(ctx, x + w * 0.84, y + h * 0.41, w * 0.06, h * 0.18, 2); ctx.fill();
    ctx.fillStyle = dark; roundRect(ctx, x + w * 0.44, y + h * 0.35, w * 0.05, h * 0.07, 2); ctx.fill();
    ctx.strokeStyle = dark; ctx.lineWidth = Math.max(1.5, h * 0.05); ctx.beginPath(); ctx.moveTo(x + w * 0.38, y + h * 0.34); ctx.lineTo(x + w * 0.26, y + h * 0.20); ctx.stroke();
    return;
  }
  if (type === 'harvester') {
    equipmentWheel(ctx, x + w * 0.28, y + h * 0.36, w * 0.24, h * 0.24);
    equipmentWheel(ctx, x + w * 0.28, y + h * 0.64, w * 0.24, h * 0.24);
    equipmentWheel(ctx, x + w * 0.68, y + h * 0.38, w * 0.24, h * 0.18);
    equipmentWheel(ctx, x + w * 0.68, y + h * 0.62, w * 0.24, h * 0.18);
    body(x + w * 0.06, y + h * 0.28, w * 0.5, h * 0.44, h * 0.08);
    body(x + w * 0.12, y + h * 0.2, w * 0.3, h * 0.6, h * 0.06, '#9a5b0b');
    ctx.fillStyle = glass; roundRect(ctx, x + w * 0.24, y + h * 0.27, w * 0.14, h * 0.46, 2); ctx.fill();
    body(x + w * 0.54, y + h * 0.08, w * 0.18, h * 0.84, h * 0.05, '#f2b705');
    ctx.strokeStyle = dark; ctx.lineWidth = 1.5;
    for (let i = 0; i < 6; i += 1) {
      const bx = x + w * (0.58 + i * 0.022);
      ctx.beginPath(); ctx.moveTo(bx, y + h * 0.14); ctx.lineTo(bx, y + h * 0.86); ctx.stroke();
    }
    ctx.strokeStyle = '#fde68a'; ctx.lineWidth = Math.max(2, w * 0.02);
    ctx.beginPath(); ctx.moveTo(x + w * 0.61, y - h * 0.04); ctx.lineTo(x + w * 0.61, y + h * 1.04); ctx.stroke();
    return;
  }
  if (type === 'sprayer') {
    ctx.strokeStyle = '#1f2937'; ctx.lineWidth = Math.max(2, h * 0.07); ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(x + w * 0.08, y + h * 0.06); ctx.lineTo(x + w * 0.08, y + h * 0.94); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(x + w * 0.08, y - h * 0.16); ctx.lineTo(x + w * 0.08, y + h * 1.16); ctx.stroke();
    ctx.strokeStyle = '#93c5fd'; ctx.lineWidth = Math.max(1, h * 0.035);
    ctx.beginPath(); ctx.moveTo(x + w * 0.08, y - h * 0.16); ctx.lineTo(x + w * 0.08, y + h * 1.16); ctx.stroke();
    ctx.fillStyle = '#60a5fa';
    for (let i = 0; i <= 6; i += 1) { ctx.beginPath(); ctx.arc(x + w * 0.08, y - h * 0.12 + (h * 1.24 * i) / 6, Math.max(1.4, h * 0.035), 0, Math.PI * 2); ctx.fill(); }
    equipmentWheel(ctx, x + w * 0.18, y + h * 0.36, w * 0.22, h * 0.18);
    equipmentWheel(ctx, x + w * 0.18, y + h * 0.64, w * 0.22, h * 0.18);
    body(x + w * 0.08, y + h * 0.34, w * 0.82, h * 0.32, h * 0.08);
    body(x + w * 0.24, y + h * 0.26, w * 0.34, h * 0.48, h * 0.08, '#0f5a73');
    ctx.fillStyle = glass; roundRect(ctx, x + w * 0.28, y + h * 0.32, w * 0.24, h * 0.36, 2); ctx.fill();
    ctx.fillStyle = light; roundRect(ctx, x + w * 0.84, y + h * 0.37, w * 0.05, h * 0.26, 2); ctx.fill();
    return;
  }
  if (type === 'irrigator') {
    ctx.strokeStyle = '#334155'; ctx.lineWidth = Math.max(2, h * 0.06); ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(x + w * 0.04, y + h * 0.16); ctx.lineTo(x + w * 0.68, y + h * 0.66); ctx.lineTo(x + w * 0.96, y + h * 0.2); ctx.stroke();
    ctx.strokeStyle = '#7dd3fc'; ctx.lineWidth = Math.max(1, h * 0.025); ctx.stroke();
    equipmentWheel(ctx, x + w * 0.16, y + h * 0.38, w * 0.16, h * 0.22);
    equipmentWheel(ctx, x + w * 0.42, y + h * 0.58, w * 0.16, h * 0.22);
    equipmentWheel(ctx, x + w * 0.76, y + h * 0.32, w * 0.16, h * 0.22);
    ctx.fillStyle = '#0ea5e9'; roundRect(ctx, x + w * 0.0, y + h * 0.34, w * 0.2, h * 0.3, 3); ctx.fill();
    ctx.strokeStyle = '#0284c7'; ctx.lineWidth = 2;
    for (let i = 0; i < 3; i += 1) { ctx.beginPath(); ctx.arc(x + w * 0.92, y + h * 0.26, (w * 0.05) * (i + 1), -0.7, 0.9); ctx.stroke(); }
    ctx.fillStyle = '#38bdf8'; ctx.beginPath(); ctx.arc(x + w * 0.9, y + h * 0.26, Math.max(2, w * 0.035), 0, Math.PI * 2); ctx.fill();
    return;
  }
  if (type === 'trailer') {
    body(x + w * 0.08, y + h * 0.18, w * 0.76, h * 0.64, h * 0.06, color);
    ctx.strokeStyle = 'rgba(17,24,39,.55)'; ctx.lineWidth = 1;
    for (let i = 1; i < 5; i += 1) { const bx = x + w * (0.08 + i * 0.152); ctx.beginPath(); ctx.moveTo(bx, y + h * 0.2); ctx.lineTo(bx, y + h * 0.8); ctx.stroke(); }
    equipmentWheel(ctx, x + w * 0.3, y + h * 0.16, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.3, y + h * 0.84, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.58, y + h * 0.16, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.58, y + h * 0.84, w * 0.2, h * 0.16);
    ctx.strokeStyle = '#334155'; ctx.lineWidth = Math.max(2, h * 0.07);
    ctx.beginPath(); ctx.moveTo(x + w * 0.84, y + h * 0.5); ctx.lineTo(x + w * 0.98, y + h * 0.5); ctx.stroke();
    return;
  }
  if (type === 'vehicle') {
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.26, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.74, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.74, y + h * 0.26, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.74, y + h * 0.74, w * 0.2, h * 0.16);
    body(x + w * 0.08, y + h * 0.36, w * 0.84, h * 0.28, h * 0.08);
    body(x + w * 0.28, y + h * 0.28, w * 0.36, h * 0.44, h * 0.08, '#475569');
    ctx.fillStyle = glass; roundRect(ctx, x + w * 0.34, y + h * 0.33, w * 0.24, h * 0.34, 2); ctx.fill();
    ctx.fillStyle = light; roundRect(ctx, x + w * 0.86, y + h * 0.4, w * 0.05, h * 0.2, 2); ctx.fill();
    return;
  }
  if (type === 'atv') {
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.26, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.74, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.76, y + h * 0.26, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.76, y + h * 0.74, w * 0.2, h * 0.16);
    body(x + w * 0.18, y + h * 0.34, w * 0.64, h * 0.32, h * 0.12);
    body(x + w * 0.42, y + h * 0.3, w * 0.2, h * 0.4, h * 0.1, '#1f2937');
    ctx.strokeStyle = '#111827'; ctx.lineWidth = Math.max(2, h * 0.05);
    ctx.beginPath(); ctx.moveTo(x + w * 0.76, y + h * 0.26); ctx.lineTo(x + w * 0.84, y + h * 0.5); ctx.lineTo(x + w * 0.76, y + h * 0.74); ctx.stroke();
    return;
  }
  if (type === 'seeder') {
    body(x + w * 0.14, y + h * 0.2, w * 0.72, h * 0.6, h * 0.05, color);
    ctx.fillStyle = '#6b4f2a';
    for (let i = 0; i < 5; i += 1) { roundRect(ctx, x + w * (0.2 + i * 0.13), y + h * 0.28, w * 0.08, h * 0.44, 2); ctx.fill(); }
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.14, w * 0.16, h * 0.16);
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.86, w * 0.16, h * 0.16);
    equipmentWheel(ctx, x + w * 0.82, y + h * 0.14, w * 0.16, h * 0.16);
    equipmentWheel(ctx, x + w * 0.82, y + h * 0.86, w * 0.16, h * 0.16);
    ctx.fillStyle = '#334155';
    for (let i = 0; i < 5; i += 1) { ctx.beginPath(); ctx.arc(x + w * 0.66, y + h * (0.22 + i * 0.14), Math.max(1.5, h * 0.035), 0, Math.PI * 2); ctx.fill(); }
    return;
  }
  if (type === 'baler') {
    body(x + w * 0.08, y + h * 0.26, w * 0.62, h * 0.48, h * 0.08, color);
    ctx.fillStyle = '#facc15'; ctx.beginPath(); ctx.arc(x + w * 0.38, y + h * 0.5, Math.min(w, h) * 0.2, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = '#92400e'; ctx.lineWidth = 1.5; ctx.beginPath(); ctx.arc(x + w * 0.38, y + h * 0.5, Math.min(w, h) * 0.11, 0, Math.PI * 2); ctx.stroke();
    body(x + w * 0.66, y + h * 0.22, w * 0.26, h * 0.56, h * 0.06, '#eab308');
    equipmentWheel(ctx, x + w * 0.36, y + h * 0.2, w * 0.24, h * 0.18);
    equipmentWheel(ctx, x + w * 0.36, y + h * 0.8, w * 0.24, h * 0.18);
    ctx.strokeStyle = '#334155'; ctx.lineWidth = Math.max(2, h * 0.07);
    ctx.beginPath(); ctx.moveTo(x + w * 0.92, y + h * 0.5); ctx.lineTo(x + w * 1.0, y + h * 0.5); ctx.stroke();
    return;
  }
  if (type === 'mower') {
    body(x + w * 0.1, y + h * 0.2, w * 0.8, h * 0.6, h * 0.12);
    ctx.fillStyle = 'rgba(240, 253, 244, .75)'; roundRect(ctx, x + w * 0.16, y + h * 0.28, w * 0.68, h * 0.44, h * 0.08); ctx.fill();
    ctx.fillStyle = '#1f2937';
    for (const cx of [0.34, 0.66]) { ctx.beginPath(); ctx.arc(x + w * cx, y + h * 0.5, Math.min(w, h) * 0.13, 0, Math.PI * 2); ctx.fill(); }
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.16, w * 0.14, h * 0.14);
    equipmentWheel(ctx, x + w * 0.2, y + h * 0.84, w * 0.14, h * 0.14);
    equipmentWheel(ctx, x + w * 0.8, y + h * 0.16, w * 0.14, h * 0.14);
    equipmentWheel(ctx, x + w * 0.8, y + h * 0.84, w * 0.14, h * 0.14);
    return;
  }
  if (type === 'implement') {
    ctx.strokeStyle = '#334155'; ctx.lineWidth = Math.max(2, h * 0.08);
    ctx.beginPath(); ctx.moveTo(x + w * 0.98, y + h * 0.5); ctx.lineTo(x + w * 0.7, y + h * 0.5); ctx.lineTo(x + w * 0.58, y + h * 0.26); ctx.moveTo(x + w * 0.7, y + h * 0.5); ctx.lineTo(x + w * 0.58, y + h * 0.74); ctx.stroke();
    body(x + w * 0.06, y + h * 0.14, w * 0.62, h * 0.72, h * 0.05, color);
    ctx.strokeStyle = '#3f3f46'; ctx.lineWidth = Math.max(1.5, h * 0.04);
    for (let i = 0; i < 4; i += 1) { const px = x + w * (0.16 + i * 0.14); ctx.beginPath(); ctx.arc(px, y + h * 0.5, Math.min(w, h) * 0.14, 0, Math.PI * 2); ctx.stroke(); }
    equipmentWheel(ctx, x + w * 0.26, y - h * 0.0, w * 0.2, h * 0.16);
    equipmentWheel(ctx, x + w * 0.26, y + h * 1.0, w * 0.2, h * 0.16);
    return;
  }
  if (type === 'sawmill' || type === 'bandsaw_mill' || type === 'lucas_mill') {
    body(x + w * 0.06, y + h * 0.16, w * 0.88, h * 0.68, h * 0.05, color);
    ctx.fillStyle = '#c79a62'; ctx.beginPath(); ctx.arc(x + w * 0.3, y + h * 0.5, Math.min(w, h) * 0.18, 0, Math.PI * 2); ctx.fill();
    ctx.strokeStyle = '#8b5a2b'; ctx.lineWidth = 1.5; ctx.beginPath(); ctx.arc(x + w * 0.3, y + h * 0.5, Math.min(w, h) * 0.1, 0, Math.PI * 2); ctx.stroke();
    if (type === 'sawmill') {
      ctx.fillStyle = '#e5e7eb'; ctx.beginPath(); ctx.arc(x + w * 0.68, y + h * 0.5, Math.min(w, h) * 0.22, 0, Math.PI * 2); ctx.fill();
      ctx.strokeStyle = '#1f2937'; ctx.lineWidth = Math.max(1.5, h * 0.04); ctx.beginPath(); ctx.arc(x + w * 0.68, y + h * 0.5, Math.min(w, h) * 0.22, 0, Math.PI * 2); ctx.stroke();
      ctx.fillStyle = '#374151'; ctx.beginPath(); ctx.arc(x + w * 0.68, y + h * 0.5, Math.min(w, h) * 0.06, 0, Math.PI * 2); ctx.fill();
    } else if (type === 'bandsaw_mill') {
      ctx.strokeStyle = '#e5e7eb'; ctx.lineWidth = Math.max(2, h * 0.055);
      ctx.beginPath(); ctx.moveTo(x + w * 0.58, y + h * 0.2); ctx.lineTo(x + w * 0.58, y + h * 0.8); ctx.moveTo(x + w * 0.78, y + h * 0.2); ctx.lineTo(x + w * 0.78, y + h * 0.8); ctx.stroke();
      ctx.strokeStyle = '#1f2937'; ctx.lineWidth = 1.5;
      ctx.beginPath(); ctx.arc(x + w * 0.58, y + h * 0.2, Math.min(w, h) * 0.07, 0, Math.PI * 2); ctx.stroke();
      ctx.beginPath(); ctx.arc(x + w * 0.78, y + h * 0.8, Math.min(w, h) * 0.07, 0, Math.PI * 2); ctx.stroke();
    } else {
      ctx.strokeStyle = '#d1d5db'; ctx.lineWidth = Math.max(1.5, h * 0.04);
      for (const lineY of [0.34, 0.66]) { ctx.beginPath(); ctx.moveTo(x + w * 0.58, y + h * lineY); ctx.lineTo(x + w * 0.92, y + h * lineY); ctx.stroke(); }
      ctx.beginPath(); ctx.moveTo(x + w * 0.7, y + h * 0.3); ctx.lineTo(x + w * 0.7, y + h * 0.7); ctx.stroke();
      ctx.fillStyle = '#e5e7eb'; ctx.beginPath(); ctx.arc(x + w * 0.72, y + h * 0.5, Math.min(w, h) * 0.12, 0, Math.PI * 2); ctx.fill();
    }
    return;
  }
  if (type === 'backhoe' || type === 'backhoe_attachment') {
    equipmentWheel(ctx, x + w * 0.28, y + h * 0.18, w * 0.22, h * 0.16);
    equipmentWheel(ctx, x + w * 0.28, y + h * 0.82, w * 0.22, h * 0.16);
    equipmentWheel(ctx, x + w * 0.62, y + h * 0.18, w * 0.22, h * 0.16);
    equipmentWheel(ctx, x + w * 0.62, y + h * 0.82, w * 0.22, h * 0.16);
    if (type === 'backhoe') {
      body(x + w * 0.06, y + h * 0.3, w * 0.46, h * 0.4, h * 0.08, color);
      ctx.fillStyle = glass; roundRect(ctx, x + w * 0.12, y + h * 0.36, w * 0.3, h * 0.28, h * 0.05); ctx.fill();
    } else {
      body(x + w * 0.06, y + h * 0.38, w * 0.28, h * 0.24, h * 0.05, color);
      ctx.strokeStyle = '#cbd5e1'; ctx.lineWidth = Math.max(1.5, h * 0.04);
      ctx.beginPath(); ctx.moveTo(x + w * 0.08, y + h * 0.3); ctx.lineTo(x + w * 0.08, y + h * 0.7); ctx.stroke();
    }
    ctx.strokeStyle = '#d97706'; ctx.lineWidth = Math.max(2.5, h * 0.09); ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(x + w * 0.46, y + h * 0.5); ctx.lineTo(x + w * 0.68, y + h * 0.3); ctx.lineTo(x + w * 0.84, y + h * 0.52); ctx.stroke();
    body(x + w * 0.76, y + h * 0.46, w * 0.2, h * 0.28, h * 0.05, '#374151');
    return;
  }
  if (type === 'loader' || type === 'telehandler' || type === 'skid_steer' || type === 'forklift') {
    equipmentWheel(ctx, x + w * 0.24, y + h * 0.2, w * 0.22, h * 0.16);
    equipmentWheel(ctx, x + w * 0.24, y + h * 0.8, w * 0.22, h * 0.16);
    equipmentWheel(ctx, x + w * 0.64, y + h * 0.2, w * 0.22, h * 0.16);
    equipmentWheel(ctx, x + w * 0.64, y + h * 0.8, w * 0.22, h * 0.16);
    body(x + w * 0.08, y + h * 0.32, w * 0.58, h * 0.36, h * 0.08, color);
    ctx.fillStyle = glass; roundRect(ctx, x + w * 0.18, y + h * 0.37, w * 0.3, h * 0.26, h * 0.05); ctx.fill();
    ctx.strokeStyle = '#334155'; ctx.lineWidth = Math.max(2.5, h * 0.08); ctx.lineCap = 'round';
    const boomEnd = type === 'telehandler' ? 0.94 : 0.86;
    ctx.beginPath(); ctx.moveTo(x + w * 0.62, y + h * 0.42); ctx.lineTo(x + w * boomEnd, y + h * 0.4); ctx.stroke();
    ctx.beginPath(); ctx.moveTo(x + w * 0.62, y + h * 0.58); ctx.lineTo(x + w * boomEnd, y + h * 0.6); ctx.stroke();
    if (type === 'forklift') {
      ctx.strokeStyle = '#cbd5e1'; ctx.lineWidth = Math.max(2, h * 0.07);
      for (const fy of [0.38, 0.62]) { ctx.beginPath(); ctx.moveTo(x + w * 0.86, y + h * fy); ctx.lineTo(x + w * 0.99, y + h * fy); ctx.stroke(); }
    } else {
      body(x + w * 0.8, y + h * 0.28, w * 0.18, h * 0.44, h * 0.05, '#374151');
    }
    return;
  }
  if (type === 'excavator') {
    body(x + w * 0.08, y + h * 0.1, w * 0.64, h * 0.16, h * 0.06, '#1f2937');
    body(x + w * 0.08, y + h * 0.74, w * 0.64, h * 0.16, h * 0.06, '#1f2937');
    body(x + w * 0.14, y + h * 0.28, w * 0.52, h * 0.44, h * 0.08, color);
    ctx.fillStyle = glass; roundRect(ctx, x + w * 0.2, y + h * 0.34, w * 0.26, h * 0.32, h * 0.05); ctx.fill();
    ctx.strokeStyle = '#d97706'; ctx.lineWidth = Math.max(2.5, h * 0.09); ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(x + w * 0.54, y + h * 0.42); ctx.lineTo(x + w * 0.76, y + h * 0.26); ctx.lineTo(x + w * 0.88, y + h * 0.54); ctx.stroke();
    body(x + w * 0.8, y + h * 0.48, w * 0.18, h * 0.28, h * 0.05, '#374151');
    return;
  }
  if (type === 'dozer' || type === 'grader') {
    if (type === 'dozer') {
      body(x + w * 0.08, y + h * 0.1, w * 0.64, h * 0.18, h * 0.06, '#1f2937');
      body(x + w * 0.08, y + h * 0.72, w * 0.64, h * 0.18, h * 0.06, '#1f2937');
    } else {
      equipmentWheel(ctx, x + w * 0.22, y + h * 0.18, w * 0.22, h * 0.16);
      equipmentWheel(ctx, x + w * 0.22, y + h * 0.82, w * 0.22, h * 0.16);
      equipmentWheel(ctx, x + w * 0.62, y + h * 0.18, w * 0.22, h * 0.16);
      equipmentWheel(ctx, x + w * 0.62, y + h * 0.82, w * 0.22, h * 0.16);
    }
    body(x + w * 0.14, y + h * 0.32, w * 0.64, h * 0.36, h * 0.08, color);
    ctx.fillStyle = glass; roundRect(ctx, x + w * 0.22, y + h * 0.37, w * 0.26, h * 0.26, h * 0.05); ctx.fill();
    ctx.strokeStyle = '#334155'; ctx.lineWidth = Math.max(2.5, h * 0.09); ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(x + w * 0.7, y + h * 0.3); ctx.lineTo(x + w * 0.92, y + h * 0.3); ctx.moveTo(x + w * 0.7, y + h * 0.7); ctx.lineTo(x + w * 0.92, y + h * 0.7); ctx.stroke();
    body(x + w * 0.86, y + h * 0.18, w * 0.1, h * 0.64, h * 0.04, '#94a3b8');
    return;
  }
  body(x + w * 0.08, y + h * 0.22, w * 0.84, h * 0.56, h * 0.1);
  ctx.fillStyle = glass; roundRect(ctx, x + w * 0.26, y + h * 0.3, w * 0.36, h * 0.4, h * 0.06); ctx.fill();
  ctx.fillStyle = light; roundRect(ctx, x + w * 0.86, y + h * 0.38, w * 0.04, h * 0.24, 2); ctx.fill();
  equipmentWheel(ctx, x + w * 0.24, y + h * 0.18, w * 0.2, h * 0.14);
  equipmentWheel(ctx, x + w * 0.24, y + h * 0.82, w * 0.2, h * 0.14);
  equipmentWheel(ctx, x + w * 0.72, y + h * 0.18, w * 0.2, h * 0.14);
  equipmentWheel(ctx, x + w * 0.72, y + h * 0.82, w * 0.2, h * 0.14);
}

function hashSeed(value) {
  const text = String(value ?? 'tree');
  let hash = 2166136261;
  for (let index = 0; index < text.length; index += 1) {
    hash ^= text.charCodeAt(index);
    hash = Math.imul(hash, 16777619);
  }
  return (hash >>> 0) || 1;
}

function seededUnit(seed) {
  let value = seed >>> 0;
  return () => {
    value = (value + 0x6D2B79F5) >>> 0;
    let t = value;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

function parseColor(value, fallback = [79, 138, 75]) {
  const hex = String(value || '').trim();
  const short = /^#([0-9a-f]{3})$/i.exec(hex);
  if (short) return short[1].split('').map((channel) => parseInt(channel + channel, 16));
  const full = /^#([0-9a-f]{6})$/i.exec(hex);
  if (full) return [0, 2, 4].map((index) => parseInt(full[1].slice(index, index + 2), 16));
  return fallback;
}

function shadeRgb(rgb, amount) {
  const target = amount >= 0 ? 255 : 0;
  const ratio = Math.min(1, Math.abs(amount));
  return rgb.map((channel) => Math.round(channel + (target - channel) * ratio));
}

function rgbaRgb(rgb, alpha) {
  return `rgba(${rgb[0]}, ${rgb[1]}, ${rgb[2]}, ${alpha})`;
}

export const THEMES = {
  light: {
    mapBg: '#dfe6ec',
    grid: 'rgba(27, 39, 52, 0.2)',
    gridStrong: 'rgba(27, 39, 52, 0.38)',
    veil: 0.35,
    labelBg: 'rgba(255, 255, 255, 0.97)',
    labelBorder: 'rgba(26, 39, 54, 0.55)',
    labelText: '#1b2734',
    labelMuted: '#5d6b79',
    accent: '#2f5d8a',
    halo: 'rgba(255, 255, 255, 0.9)',
    vertexFill: '#ffffff',
    draft: '#2f5d8a',
    attributionBg: 'rgba(255, 255, 255, 0.88)',
    attributionText: '#405060',
    markerRing: '#ffffff',
    gate: '#a05a2c',
    gateFill: 'rgba(160, 90, 44, 0.32)',
    warning: '#b42318',
    conflictMine: '#c2410c',
    conflictServer: '#2f5d8a',
  },
  dark: {
    mapBg: '#151c24',
    grid: 'rgba(233, 238, 244, 0.24)',
    gridStrong: 'rgba(233, 238, 244, 0.46)',
    veil: 0.5,
    labelBg: 'rgba(24, 32, 41, 0.96)',
    labelBorder: 'rgba(214, 228, 242, 0.5)',
    labelText: '#e9eef4',
    labelMuted: '#9fb0bf',
    accent: '#7fb3e8',
    halo: 'rgba(10, 16, 22, 0.8)',
    vertexFill: '#151c24',
    draft: '#7fb3e8',
    attributionBg: 'rgba(18, 25, 33, 0.9)',
    attributionText: '#c3d0db',
    markerRing: '#0f151b',
    gate: '#e0a06a',
    gateFill: 'rgba(224, 160, 106, 0.34)',
    warning: '#ff8a80',
    conflictMine: '#ff9a62',
    conflictServer: '#7fb3e8',
  },
  hc: {
    mapBg: '#000000',
    grid: 'rgba(255, 255, 255, 0.42)',
    gridStrong: 'rgba(255, 255, 255, 0.8)',
    veil: 0.7,
    labelBg: '#000000',
    labelBorder: '#ffffff',
    labelText: '#ffffff',
    labelMuted: '#f2f2f2',
    accent: '#ffd400',
    halo: '#000000',
    vertexFill: '#000000',
    draft: '#ffd400',
    attributionBg: '#000000',
    attributionText: '#ffffff',
    markerRing: '#000000',
    gate: '#ffd400',
    gateFill: 'rgba(255, 212, 0, 0.42)',
    warning: '#ffd400',
    conflictMine: '#ffffff',
    conflictServer: '#ffd400',
  },
};

export const DEFAULT_BASEMAPS = {
  satellite: {
    label: 'Satellite',
    url: 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
    labelsUrl: 'https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
    attribution: 'Imagery © Esri, Maxar, Earthstar Geographics',
    maxZoom: 20,
  },
  streets: {
    label: 'Streets',
    url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    attribution: '© OpenStreetMap contributors',
    maxZoom: 19,
  },
};

const lonToX = (lng, zoom) => ((lng + 180) / 360) * 2 ** zoom * TILE;

const latToY = (lat, zoom) => {
  const sin = Math.sin((lat * Math.PI) / 180);
  return (0.5 - Math.log((1 + sin) / (1 - sin)) / (4 * Math.PI)) * 2 ** zoom * TILE;
};

const xToLon = (x, zoom) => (x / (2 ** zoom * TILE)) * 360 - 180;

const yToLat = (y, zoom) => {
  const n = Math.PI - (2 * Math.PI * y) / (2 ** zoom * TILE);
  return (180 / Math.PI) * Math.atan((Math.exp(n) - Math.exp(-n)) / 2);
};

export class MapEngine {
  constructor(canvas, options = {}, callbacks = {}) {
    this.canvas = canvas;
    this.ctx = canvas.getContext('2d');
    this.cb = callbacks;
    this.theme = THEMES[options.theme] ? options.theme : 'light';
    this.palette = THEMES[this.theme];
    this.basemaps = { ...DEFAULT_BASEMAPS, ...(options.basemaps || {}) };
    this.mapStyle = this.basemaps[options.mapStyle] ? options.mapStyle : 'satellite';

    this.state = {
      features: [],
      animals: [],
      selectedFeatureId: null,
      selectedFeatureIds: [],
      selectedGate: null,
      selectedAnimalIds: [],
      tool: 'edit',
      pendingGeometry: null,
      preview: [],
      conflictPreview: [],
      shapeEditing: false,
      removingVertex: false,
      selectedVertex: null,
      selectedVertices: [],
      visibleCategories: null,
      // hover: a label shows for the item under the pointer. always, off.
      labelMode: 'hover',
      // Show only the name of each item, in one line.
      labelNamesOnly: false,
      // The layers that show labels. Null means every layer.
      labelCategories: null,
      // Add clear hatch patterns so areas are not told apart by colour alone.
      patterns: false,
      showAnimals: true,
      snapCorners: true,
      straightGuides: false,
      groupPick: false,
      keepSquare: false,
      userLocation: null,
      mapPhotos: [],
      // Photos of each item, keyed as feature:<id> and animal:<id>.
      itemPhotos: {},
      // The plants in each garden or crop bed, keyed by feature id.
      bedPlants: {},
      // True when a click on a bed label can add or remove plantings.
      bedPlantsEditable: false,
      areaSections: [],
      equipment: [],
      sensors: [],
      selectedEquipmentId: null,
      equipmentEditable: false,
      equipmentPlacing: false,
      soilTests: [],
      selectedSectionId: null,
      sectionPlacing: null,
      sectionsEditable: false,
      sectionLabelMode: 'all',
    mapIssues: [],
    };
    this.view = { lat: -37.654, lng: 144.754, zoom: 15 };
    this.size = { w: 0, h: 0, dpr: 1 };
    this.tiles = new Map();
    this.emptyTiles = new Set();
    this.photoImages = new Map();
    this.labelHits = [];
    this.draft = [];
    this.cursor = null;
    this.pointer = null;
    // The item that the last draw named, so a small move need not draw again.
    this.hoverId = null;
    this.hoverAnimalId = null;
    this.hoverCheck = 0;
    this.screenCache = new Map();
    this.longPressTimer = 0;
    this.longPressStart = null;
    this.longPressShown = false;
    this.liveGeometry = null;
    this.liveSection = null;
    this.liveEquipment = null;
    this.editFeatureId = null;
    this.snapMark = null;
    this.guide = null;
    this.touchDrag = null;
    this.drag = null;
    this.marquee = null;
    this.rect = null;
    this.placing = null;
    this.measure = [];
    this.tapVertex = null;
    this.selectBox = false;
    this.moveDelta = null;
    this.dragPositions = new Map();
    this.touchPoints = new Map();
    this.pinch = null;
    this.wheel = { delta: 0, at: -Infinity, last: -Infinity };
    this.zooming = false;
    this.zoomTimer = 0;
    this.labelMeasureCache = new Map();
    this.hiddenLabelCount = 0;
    this.raf = 0;
    this.lastViewKey = '';
    this.fontScale = 1;

    this.onPointerDown = this.onPointerDown.bind(this);
    this.onPointerMove = this.onPointerMove.bind(this);
    this.onPointerUp = this.onPointerUp.bind(this);
    this.onPointerLeave = this.onPointerLeave.bind(this);
    this.onWheel = this.onWheel.bind(this);
    this.onDoubleClick = this.onDoubleClick.bind(this);
    this.onKeyDown = this.onKeyDown.bind(this);
    this.onContextMenu = this.onContextMenu.bind(this);
    this.resize = this.resize.bind(this);

    canvas.addEventListener('pointerdown', this.onPointerDown);
    window.addEventListener('pointermove', this.onPointerMove);
    window.addEventListener('pointerup', this.onPointerUp);
    window.addEventListener('pointercancel', this.onPointerUp);
    canvas.addEventListener('pointerleave', this.onPointerLeave);
    canvas.addEventListener('wheel', this.onWheel, { passive: false });
    canvas.addEventListener('dblclick', this.onDoubleClick);
    canvas.addEventListener('keydown', this.onKeyDown);
    canvas.addEventListener('contextmenu', this.onContextMenu);

    this.resizeObserver = new ResizeObserver(this.resize);
    if (canvas.parentElement) this.resizeObserver.observe(canvas.parentElement);
    this.resize();
  }

  destroy() {
    this.canvas.removeEventListener('pointerdown', this.onPointerDown);
    window.removeEventListener('pointermove', this.onPointerMove);
    window.removeEventListener('pointerup', this.onPointerUp);
    window.removeEventListener('pointercancel', this.onPointerUp);
    this.canvas.removeEventListener('pointerleave', this.onPointerLeave);
    this.canvas.removeEventListener('wheel', this.onWheel);
    this.canvas.removeEventListener('dblclick', this.onDoubleClick);
    this.canvas.removeEventListener('keydown', this.onKeyDown);
    this.canvas.removeEventListener('contextmenu', this.onContextMenu);
    this.resizeObserver.disconnect();
    this.touchPoints.clear();
    this.pinch = null;
    cancelAnimationFrame(this.raf);
    if (this.hoverCheck) cancelAnimationFrame(this.hoverCheck);
    if (this.zoomTimer) clearTimeout(this.zoomTimer);
    this.cancelLongPress();
  }

  setTheme(theme) {
    this.theme = THEMES[theme] ? theme : 'light';
    this.palette = THEMES[this.theme];
    this.requestDraw();
  }

  /** Set the map text scale from the browser font size. */
  setFontScale(scale) {
    const next = clamp(Number(scale) || 1, 1, 2);
    if (next === this.fontScale) return;
    this.fontScale = next;
    this.labelMeasureCache.clear();
    this.requestDraw();
  }

  /** Set a canvas font with the current map text scale. */
  setFont(ctx, weight, size) {
    const scaled = Math.round(size * this.fontScale * 10) / 10;
    ctx.font = `${weight} ${scaled}px ${FONT}`;
  }

  /** Turn the colour-blind and print-safe map patterns on or off. */
  setPatterns(on) {
    const next = Boolean(on);
    if (this.state.patterns === next) return;
    this.state.patterns = next;
    this.requestDraw();
  }

  /** A dark pattern stroke that stays clear in light, dark and high-contrast themes. */
  patternStroke() {
    if (this.theme === 'hc') return 'rgba(255, 255, 255, 0.62)';
    if (this.theme === 'dark') return 'rgba(255, 255, 255, 0.38)';
    return 'rgba(0, 0, 0, 0.3)';
  }

  setMapStyle(style) {
    if (!this.basemaps[style]) return;
    this.mapStyle = style;
    this.requestDraw();
  }

  /** With the box mode on, a plain drag selects several items, without the Shift key. */
  setSelectBox(value) {
    this.selectBox = Boolean(value);
    this.updateCursor();
  }

  /** True when a point is on the part of the map you can see. */
  isPointInView(point) {
    if (!Array.isArray(point)) return false;
    const { x, y } = this.toScreen(point);
    return x >= 0 && x <= this.size.w && y >= 0 && y <= this.size.h;
  }

  /** The change in latitude and longitude for a movement in screen pixels. */
  latLngDelta(dxPixels, dyPixels) {
    const zoom = this.view.zoom;
    return [
      yToLat(latToY(this.view.lat, zoom) + dyPixels, zoom) - this.view.lat,
      xToLon(lonToX(this.view.lng, zoom) + dxPixels, zoom) - this.view.lng,
    ];
  }

  setState(patch) {
    const previous = this.state;
    this.state = { ...this.state, ...patch };

    const selectionChanged =
      'selectedFeatureId' in patch && patch.selectedFeatureId !== previous.selectedFeatureId;
    if (selectionChanged || this.state.selectedFeatureIds.join(',') !== previous.selectedFeatureIds.join(',')) {
      this.editFeatureId = null;
    }
    const featuresChanged = 'features' in patch && !(this.drag && this.drag.type === 'vertex');
    const labelModeChanged = 'labelMode' in patch && patch.labelMode !== previous.labelMode;
    const pointEditingOff = selectionChanged || Boolean(patch.removingVertex)
      || patch.shapeEditing === false || ('tool' in patch && patch.tool !== 'edit');
    if (pointEditingOff) {
      this.tapVertex = null;
      this.snapMark = null;
      this.guide = null;
      this.touchDrag = null;
      this.state.selectedVertex = null;
      this.state.selectedVertices = [];
    } else if ('selectedVertices' in patch || 'selectedVertex' in patch) {
      const raw = 'selectedVertices' in patch
        ? (Array.isArray(patch.selectedVertices) ? patch.selectedVertices : [])
        : (Number.isInteger(patch.selectedVertex) ? [patch.selectedVertex] : []);
      const valid = [];
      for (const index of raw) {
        if (Number.isInteger(index) && !valid.includes(index)) valid.push(index);
      }
      this.state.selectedVertices = valid;
      this.state.selectedVertex = valid.length ? valid[valid.length - 1] : null;
    }
    if (('selectedSectionId' in patch && Number(patch.selectedSectionId) !== Number(previous.selectedSectionId)) && !this.drag) {
      this.liveSection = null;
    }
    if (('selectedEquipmentId' in patch && Number(patch.selectedEquipmentId) !== Number(previous.selectedEquipmentId)) && !this.drag) {
      this.liveEquipment = null;
    }
    if (selectionChanged || featuresChanged) this.syncLiveGeometry();
    this.state.selectedVertices = this.state.selectedVertices.filter((index) => this.liveGeometry
      && index >= 0 && index < this.liveGeometry.length);
    if (!this.state.selectedVertices.includes(this.state.selectedVertex)) {
      this.state.selectedVertex = this.state.selectedVertices.length
        ? this.state.selectedVertices[this.state.selectedVertices.length - 1] : null;
    }

    if (labelModeChanged || (this.state.labelMode !== 'off' && (featuresChanged || 'animals' in patch))) {
      this.checkHover();
    }

    if ('groupPick' in patch && patch.groupPick) {
      this.tapVertex = null;
      this.touchDrag = null;
    }

    if ('tool' in patch && patch.tool !== previous.tool) {
      this.draft = [];
      this.cursor = null;
      this.measure = [];
      this.tapVertex = null;
      this.cb.onDraftChange?.(0);
    }

    if (!(this.drag && (this.drag.type === 'animals' || this.drag.type === 'features'))) {
      this.dragPositions.clear();
    }

    this.updateCursor();
    this.requestDraw();
  }

  updateCursor() {
    if (this.marquee) this.canvas.style.cursor = 'crosshair';
    else if (this.drag) this.canvas.style.cursor = ['features', 'section-move'].includes(this.drag.type) ? 'move' : 'grabbing';
    else if (this.placing || this.gatePreview || this.state.sectionPlacing || this.state.equipmentPlacing) this.canvas.style.cursor = 'crosshair';
    else if (this.drawMode() || this.rectMode() || this.measureMode() || this.state.shapeEditing) this.canvas.style.cursor = 'crosshair';
    else this.canvas.style.cursor = 'grab';
  }

  drawMode() {
    return this.state.tool === 'area';
  }

  /** The rectangle tool makes an area with one drag. */
  rectMode() {
    return this.state.tool === 'rect';
  }

  /** The measure tool reads the distance between two places. */
  measureMode() {
    return this.state.tool === 'measure';
  }

  /** A shape that follows the pointer until the next click, such as a copy. */
  setPlacing(placing) {
    if (!placing) {
      this.placing = null;
    } else {
      this.placing = {
        points: placing.points,
        closed: placing.closed !== false,
        at: null,
        category: placing.category || '',
        color: placing.color || '',
        seed: placing.seed || '',
      };
    }
    this.updateCursor();
    this.requestDraw();
  }

  /** A gate that follows the pointer along the boundary, before it is placed. */
  setGatePreview(gate) {
    this.gatePreview = gate || null;
    this.updateCursor();
    this.requestDraw();
  }

  clearMeasure() {
    if (!this.measure.length) return;
    this.measure = [];
    this.requestDraw();
  }

  metresPerPixel() {
    return (156543.03392 * Math.cos((this.view.lat * Math.PI) / 180)) / 2 ** this.view.zoom;
  }

  categoryVisible(feature) {
    const visible = this.state.visibleCategories;
    if (!Array.isArray(visible) || visible.length === 0) return true;
    return visible.includes(feature.category);
  }

  /** The selected feature whose points are in hand. */
  activeFeatureId() {
    if (this.state.selectedFeatureId !== null) return this.state.selectedFeatureId;
    const ids = this.state.selectedFeatureIds;
    return this.editFeatureId !== null && ids.includes(this.editFeatureId) ? this.editFeatureId : null;
  }

  /** The selected features that show point handles in the edit tool. */
  handleIds() {
    if (this.state.tool !== 'edit') return [];
    const ids = this.state.selectedFeatureId !== null
      ? [this.state.selectedFeatureId]
      : (this.state.selectedFeatureIds.length > 1 ? [...this.state.selectedFeatureIds] : []);
    return ids.filter((id) => {
      const feature = this.state.features.find((item) => item.id === id);
      return !isTreeFeature(feature);
    });
  }

  /** The points to draw for a feature's handles, including a live drag. */
  handlePoints(feature) {
    if (this.liveGeometry && feature.id === this.activeFeatureId()) return this.liveGeometry;
    return feature.points;
  }

  /** The selected area that can turn with its drag handle, or null. */
  rotateTarget() {
    if (this.state.tool !== 'edit' || this.state.removingVertex || this.state.groupPick) return null;
    if (this.placing || this.rect || this.measure.length) return null;
    const ids = this.handleIds();
    if (ids.length !== 1) return null;
    const feature = this.state.features.find((item) => item.id === ids[0]);
    if (!feature || feature.geometry_type === 'line' || !feature.points || feature.points.length < 2) return null;
    return { feature, points: this.handlePoints(feature) };
  }

  /** The screen place of the rotate handle, above the selected area. */
  rotateHandle(points) {
    const centre = polygonCentroid(points);
    const centreScreen = this.toScreen(centre);
    let top = Infinity;
    for (const point of points) {
      const screen = this.toScreen(point);
      if (screen.y < top) top = screen.y;
    }
    return {
      x: clamp(centreScreen.x, 12, Math.max(12, this.size.w - 12)),
      y: clamp(top - ROTATE_HANDLE_GAP, 14, Math.max(14, this.size.h - 14)),
      centre,
      centreScreen,
    };
  }

  /** The rotate handle under the pointer, if any. */
  rotateHandleAt(x, y, reach = 14) {
    const target = this.rotateTarget();
    if (!target) return null;
    const handle = this.rotateHandle(target.points);
    if (Math.hypot(handle.x - x, handle.y - y) >= reach) return null;
    return { ...handle, featureId: target.feature.id, points: target.points };
  }

  /** The one selected tree or shrub that can be edited, or null. */
  selectedTreeFeature() {
    if (this.state.tool !== 'edit' || this.state.removingVertex || this.state.groupPick) return null;
    if (this.placing || this.rect || this.measure.length) return null;
    let feature = null;
    if (this.state.selectedFeatureId !== null) {
      feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId) || null;
    } else if (this.state.selectedFeatureIds.length === 1) {
      feature = this.state.features.find((item) => item.id === this.state.selectedFeatureIds[0]) || null;
    }
    return isTreeFeature(feature) && feature.points && feature.points.length >= 3 ? feature : null;
  }

  /** The selected tree or shrub with one round resize handle, or null. */
  treeResizeTarget() {
    const feature = this.selectedTreeFeature();
    if (!feature) return null;
    const base = this.handlePoints(feature);
    const shift = this.featureMoveShift(feature);
    const points = shift ? base.map((point) => [point[0] + shift[0], point[1] + shift[1]]) : base;
    return { feature, points };
  }

  /** The selected tree or shrub under the pointer, for a drag inside its canopy. */
  treeMoveAt(x, y, touch = false) {
    const feature = this.selectedTreeFeature();
    if (!feature) return null;
    const points = this.handlePoints(feature);
    const latLng = this.latLngAt(x, y);
    if (pointInPolygon(latLng[0], latLng[1], points)) return feature;
    if (!touch) return null;
    const centre = this.toScreen(polygonCentroid(points));
    return Math.hypot(centre.x - x, centre.y - y) <= TREE_TOUCH_RADIUS ? feature : null;
  }

  /** The screen place of the tree or shrub resize handle, on the east edge of the canopy. */
  treeResizeHandle(points) {
    const centre = polygonCentroid(points);
    const centreScreen = this.toScreen(centre);
    const radius = circleRadiusMetres(points);
    const cosLat = Math.max(Math.cos((centre[0] * Math.PI) / 180), 0.01);
    const east = this.toScreen([centre[0], centre[1] + radius / (111320 * cosLat)]);
    return {
      x: east.x,
      y: centreScreen.y,
      centre,
      centreScreen,
      radiusMetres: radius,
    };
  }

  /** The tree or shrub resize handle under the pointer, if any. */
  treeResizeHandleAt(x, y, touch = false) {
    const target = this.treeResizeTarget();
    if (!target) return null;
    const handle = this.treeResizeHandle(target.points);
    const handleDistance = Math.hypot(handle.x - x, handle.y - y);
    if (handleDistance >= (touch ? TREE_TOUCH_RADIUS : TREE_HANDLE_RADIUS)) return null;
    const centreDistance = Math.hypot(handle.centreScreen.x - x, handle.centreScreen.y - y);
    const canopyRadius = Math.hypot(handle.x - handle.centreScreen.x, handle.y - handle.centreScreen.y);
    // Near the canopy, the closer target wins so a small tree can still move.
    const moveReach = Math.max(canopyRadius, touch ? TREE_TOUCH_RADIUS : 0);
    if (centreDistance <= moveReach && centreDistance < handleDistance) return null;
    return { ...handle, featureId: target.feature.id, points: target.points };
  }

  /** Other visible shapes with a corner at each point, within 5 cm. */
  sharedCornerOwners(feature, points = feature.points) {
    if (!feature || !points?.length) return [];
    const others = this.state.features.filter((item) => item.id !== feature.id
      && item.points?.length && this.categoryVisible(item));
    return points.map((point) => {
      const cosLat = Math.max(Math.cos((point[0] * Math.PI) / 180), 0.01);
      const dLat = 0.05 / 110574;
      const dLng = 0.05 / (111320 * cosLat);
      return others
        .filter((other) => other.points.some((corner) => Math.abs(corner[0] - point[0]) <= dLat
          && Math.abs(corner[1] - point[1]) <= dLng))
        .map((other) => other.id);
    });
  }

  syncLiveGeometry() {
    const id = this.activeFeatureId();
    const feature = id === null ? null : this.state.features.find((item) => item.id === id);
    this.liveGeometry = feature ? feature.points.map((point) => [point[0], point[1]]) : null;
    this.screenCache.clear();
  }

  mapPoints() {
    const points = [];
    for (const feature of this.state.features) points.push(...feature.points);
    for (const animal of this.state.animals) {
      if (typeof animal.lat === 'number' && typeof animal.lng === 'number') {
        points.push([animal.lat, animal.lng]);
      }
    }
    return points;
  }

  hasPoints() {
    return this.mapPoints().length > 0;
  }

  fitAll() {
    const points = this.mapPoints();
    if (!points.length) return false;
    this.fitPoints(points);
    return true;
  }

  fitFeature(feature) {
    if (feature?.points?.length) this.fitPoints(feature.points);
  }

  fitPoints(points) {
    const { w, h } = this.size;
    if (!points.length || w < 20 || h < 20) return;
    const padding = clamp(Math.min(w, h) * 0.16, 40, 110);
    let chosen = null;

    for (let zoom = MAX_ZOOM; zoom >= MIN_ZOOM; zoom -= 1) {
      let minX = Infinity;
      let minY = Infinity;
      let maxX = -Infinity;
      let maxY = -Infinity;
      for (const [lat, lng] of points) {
        const x = lonToX(lng, zoom);
        const y = latToY(lat, zoom);
        minX = Math.min(minX, x);
        minY = Math.min(minY, y);
        maxX = Math.max(maxX, x);
        maxY = Math.max(maxY, y);
      }
      if (maxX - minX <= w - padding * 2 && maxY - minY <= h - padding * 2) {
        chosen = { zoom, minX, minY, maxX, maxY };
        break;
      }
    }

    if (!chosen) {
      let minX = Infinity;
      let minY = Infinity;
      let maxX = -Infinity;
      let maxY = -Infinity;
      for (const [lat, lng] of points) {
        const x = lonToX(lng, MIN_ZOOM);
        const y = latToY(lat, MIN_ZOOM);
        minX = Math.min(minX, x);
        minY = Math.min(minY, y);
        maxX = Math.max(maxX, x);
        maxY = Math.max(maxY, y);
      }
      chosen = { zoom: MIN_ZOOM, minX, minY, maxX, maxY };
    }

    this.view.zoom = chosen.zoom;
    this.view.lng = xToLon((chosen.minX + chosen.maxX) / 2, chosen.zoom);
    this.view.lat = yToLat((chosen.minY + chosen.maxY) / 2, chosen.zoom);
    this.clearHover();
    this.requestDraw();
  }

  zoomBy(delta) {
    this.zoomAt(this.size.w / 2, this.size.h / 2, delta);
  }

  getCenter() {
    return [this.view.lat, this.view.lng];
  }

  finishDraft() {
    if (!this.drawMode() || this.draft.length === 0) return;
    const cleaned = [];
    for (const point of this.draft) {
      if (!cleaned.length || this.screenDistance(cleaned[cleaned.length - 1], point) > 4) {
        cleaned.push(point);
      }
    }
    while (cleaned.length > 1 && this.screenDistance(cleaned[cleaned.length - 1], cleaned[0]) < 4) {
      cleaned.pop();
    }

    if (cleaned.length < 3) {
      this.cb.onDraftError?.('Add at least 3 corners to make an area.');
      return;
    }

    this.draft = [];
    this.cursor = null;
    this.cb.onDraftChange?.(0);
    this.cb.onDraftFinished?.({ points: cleaned });
    this.requestDraw();
  }

  cancelDraft() {
    if (!this.draft.length) return;
    this.draft = [];
    this.cursor = null;
    this.cb.onDraftChange?.(0);
    this.requestDraw();
  }

  /** Add one corner to the area in hand, or close it on the first point. */
  addDraftPoint(latLng, closeRadius = 8) {
    if (!this.drawMode() || !Array.isArray(latLng)) return false;
    const point = [Number(latLng[0]), Number(latLng[1])];
    if (!Number.isFinite(point[0]) || !Number.isFinite(point[1])) return false;
    if (this.draft.length >= 3 && this.screenDistance(this.draft[0], point) <= closeRadius) {
      this.finishDraft();
      return true;
    }
    const last = this.draft[this.draft.length - 1];
    if (last && this.screenDistance(last, point) <= 4) return false;
    this.draft.push(point);
    this.cb.onDraftChange?.(this.draft.length, this.draft.map((item) => [item[0], item[1]]));
    this.requestDraw();
    return true;
  }

  /** Add a corner at the current map centre, for keyboard use. */
  addDraftPointAtCenter() {
    return this.addDraftPoint([this.view.lat, this.view.lng]);
  }

  /* ------------------------------- geometry ------------------------------- */

  resize() {
    const host = this.canvas.parentElement;
    if (!host) return;
    const rect = host.getBoundingClientRect();
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    const w = Math.max(1, Math.round(rect.width));
    const h = Math.max(1, Math.round(rect.height));
    this.size = { w, h, dpr };
    this.canvas.width = Math.round(w * dpr);
    this.canvas.height = Math.round(h * dpr);
    this.canvas.style.width = `${w}px`;
    this.canvas.style.height = `${h}px`;
    this.requestDraw();
  }

  toScreen(point) {
    const { lat, lng, zoom } = this.view;
    return {
      x: lonToX(point[1], zoom) - lonToX(lng, zoom) + this.size.w / 2,
      y: latToY(point[0], zoom) - latToY(lat, zoom) + this.size.h / 2,
    };
  }

  latLngAt(x, y) {
    const { lat, lng, zoom } = this.view;
    const worldX = lonToX(lng, zoom) + x - this.size.w / 2;
    const worldY = latToY(lat, zoom) + y - this.size.h / 2;
    return [clamp(yToLat(worldY, zoom), -85, 85), xToLon(worldX, zoom)];
  }

  screenDistance(a, b) {
    const first = this.toScreen(a);
    const second = this.toScreen(b);
    return Math.hypot(first.x - second.x, first.y - second.y);
  }

  localPoint(event) {
    const rect = this.canvas.getBoundingClientRect();
    return { x: event.clientX - rect.left, y: event.clientY - rect.top };
  }

  animalPoint(animal) {
    const override = this.dragPositions.get(animal.id);
    if (override) return override;
    if (typeof animal.lat === 'number' && typeof animal.lng === 'number') {
      return [animal.lat, animal.lng];
    }
    const area = this.state.features.find((item) => item.id === animal.area_id);
    if (!area || area.geometry_type === 'line') return null;
    const herd = this.state.animals.filter((item) => item.area_id === area.id);
    const index = Math.max(0, herd.findIndex((item) => item.id === animal.id));
    return spreadPosition(polygonCentroid(area.points), index, herd.length, 16);
  }

  /** The point on a screen line nearest to another point. */
  projectOnSegment(point, start, end) {
    const dx = end.x - start.x;
    const dy = end.y - start.y;
    const length = dx * dx + dy * dy;
    if (!length) return { x: start.x, y: start.y };
    const t = clamp(((point.x - start.x) * dx + (point.y - start.y) * dy) / length, 0, 1);
    return { x: start.x + t * dx, y: start.y + t * dy };
  }

  segmentDistance(point, start, end) {
    const near = this.projectOnSegment(point, start, end);
    return Math.hypot(point.x - near.x, point.y - near.y);
  }

  /** The screen positions and box of a feature, kept for the current view. */
  screenGeometryFor(feature) {
    const viewKey = `${this.view.lat}|${this.view.lng}|${this.view.zoom}|${this.size.w}|${this.size.h}`;
    const live = this.liveGeometry && feature.id === this.activeFeatureId()
      ? this.liveGeometry
      : null;
    let points = live || feature.points;
    const shift = this.featureMoveShift(feature);
    if (shift) points = points.map((point) => [point[0] + shift[0], point[1] + shift[1]]);
    const box = (source) => {
      const screen = source.map((point) => this.toScreen(point));
      let minX = Infinity;
      let minY = Infinity;
      let maxX = -Infinity;
      let maxY = -Infinity;
      for (const point of screen) {
        if (point.x < minX) minX = point.x;
        if (point.x > maxX) maxX = point.x;
        if (point.y < minY) minY = point.y;
        if (point.y > maxY) maxY = point.y;
      }
      return { viewKey, points: source, screen, minX, minY, maxX, maxY };
    };
    // The shape in hand changes as it is edited, so it is never cached.
    if (live || shift) return box(points);
    const cached = this.screenCache.get(feature.id);
    if (cached && cached.viewKey === viewKey && cached.points === feature.points) return cached;
    const entry = box(points);
    this.screenCache.set(feature.id, entry);
    return entry;
  }

  featureAt(lat, lng) {
    const point = this.toScreen([lat, lng]);
    let lineHit = null;
    let areaHit = null;
    const reach = 10;

    for (let index = this.state.features.length - 1; index >= 0; index -= 1) {
      const feature = this.state.features[index];
      if (!feature.points?.length) continue;
      if (!this.categoryVisible(feature)) continue;
      if (feature.geometry_type === 'line') {
        if (lineHit) continue;
        const geo = this.screenGeometryFor(feature);
        if (point.x < geo.minX - reach || point.x > geo.maxX + reach
          || point.y < geo.minY - reach || point.y > geo.maxY + reach) continue;
        for (let i = 1; i < geo.screen.length; i += 1) {
          if (this.segmentDistance(point, geo.screen[i - 1], geo.screen[i]) <= reach) {
            lineHit = feature;
            break;
          }
        }
      } else if (!areaHit) {
        const geo = this.screenGeometryFor(feature);
        if (point.x < geo.minX - reach || point.x > geo.maxX + reach
          || point.y < geo.minY - reach || point.y > geo.maxY + reach) continue;
        if (pointInPolygon(lat, lng, geo.points)) areaHit = feature;
      }
    }

    return lineHit || areaHit;
  }

  sectionAt(lat, lng) {
    const sections = Array.isArray(this.state.areaSections) ? this.state.areaSections : [];
    for (let index = sections.length - 1; index >= 0; index -= 1) {
      const section = sections[index];
      const points = sectionPointsFor(this.sectionDisplayGeometry(section));
      if (points.length < 3) continue;
      if (pointInPolygon(lat, lng, points)) return section;
    }
    return null;
  }

  /** The section record with live drag geometry applied, when it is the one in hand. */
  sectionDisplayGeometry(section) {
    if (this.liveSection && Number(this.liveSection.id) === Number(section.id)) {
      return { ...section, ...this.liveSection };
    }
    return section;
  }

  /** The selected section when it can show edit handles, or null. */
  selectedSection() {
    if (!this.state.sectionsEditable || this.state.tool !== 'edit' || this.state.shapeEditing
      || this.state.removingVertex || this.state.groupPick) return null;
    if (this.placing || this.rect || this.measure.length || this.state.sectionPlacing) return null;
    const id = Number(this.state.selectedSectionId);
    if (!Number.isFinite(id)) return null;
    const sections = Array.isArray(this.state.areaSections) ? this.state.areaSections : [];
    return sections.find((row) => Number(row.id) === id) || null;
  }

  selectedSectionTarget() {
    const section = this.selectedSection();
    if (!section) return null;
    const geometry = this.sectionDisplayGeometry(section);
    const points = sectionPointsFor(geometry);
    if (points.length < 3) return null;
    return { section, geometry, points };
  }

  sectionCornerAt(x, y, touch = false) {
    const target = this.selectedSectionTarget();
    if (!target) return null;
    const reach = touch ? 24 : 14;
    let best = null;
    target.points.forEach((point, index) => {
      const screen = this.toScreen(point);
      const distance = Math.hypot(screen.x - x, screen.y - y);
      if (distance <= reach && (!best || distance < best.distance)) {
        best = { index, x: screen.x, y: screen.y, distance };
      }
    });
    return best ? { ...best, section: target.section, geometry: target.geometry, points: target.points } : null;
  }

  sectionRotateAt(x, y, touch = false) {
    const target = this.selectedSectionTarget();
    if (!target) return null;
    const handle = this.rotateHandle(target.points);
    if (Math.hypot(handle.x - x, handle.y - y) > (touch ? 26 : 16)) return null;
    return { ...handle, section: target.section, geometry: target.geometry, points: target.points };
  }

  animalAreaAt(lat, lng) {
    for (let index = this.state.features.length - 1; index >= 0; index -= 1) {
      const feature = this.state.features[index];
      if (!this.categoryVisible(feature)) continue;
      if (feature.geometry_type === 'line') continue;
      if (!['pasture', 'crop', 'garden', 'other'].includes(feature.category)) continue;
      if (pointInPolygon(lat, lng, feature.points)) return feature;
    }
    return null;
  }

  hitAnimal(x, y) {
    if (!this.state.showAnimals) return null;
    let found = null;
    let best = 13 * 13;
    for (const animal of this.state.animals) {
      const position = this.animalPoint(animal);
      if (!position) continue;
      const point = this.toScreen(position);
      const distance = (point.x - x) ** 2 + (point.y - y) ** 2;
      if (distance < best) {
        best = distance;
        found = animal;
      }
    }
    return found;
  }

  hitIssue(x, y, reach = 14) {
    const issues = Array.isArray(this.state.mapIssues) ? this.state.mapIssues : [];
    let found = null;
    let best = reach * reach;
    for (const issue of issues) {
      const lat = Number(issue?.lat);
      const lng = Number(issue?.lng);
      if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
      const point = this.toScreen([lat, lng]);
      const distance = (point.x - x) ** 2 + (point.y - y) ** 2;
      if (distance < best) {
        best = distance;
        found = issue;
      }
    }
    return found;
  }

  /** The nearest point of the shape in hand and its distance from the pointer. */
  vertexAt(x, y, reach = 11) {
    if (this.state.tool !== 'edit' || this.state.selectedFeatureId === null || !this.liveGeometry) {
      return null;
    }
    let found = null;
    let best = reach;
    for (let index = 0; index < this.liveGeometry.length; index += 1) {
      const point = this.toScreen(this.liveGeometry[index]);
      const distance = Math.hypot(point.x - x, point.y - y);
      if (distance < best) {
        best = distance;
        found = { index, distance };
      }
    }
    return found;
  }

  /** The nearest point handle of a selected shape. */
  handleAt(x, y, reach = 11) {
    let found = null;
    let best = reach;
    for (const id of this.handleIds()) {
      const feature = this.state.features.find((item) => item.id === id);
      if (!feature?.points?.length) continue;
      const points = this.handlePoints(feature);
      for (let index = 0; index < points.length; index += 1) {
        const point = this.toScreen(points[index]);
        const distance = Math.hypot(point.x - x, point.y - y);
        if (distance < best) {
          best = distance;
          found = { featureId: id, index, distance };
        }
      }
    }
    return found;
  }

  hitVertex(x, y, reach = 11) {
    return this.vertexAt(x, y, reach)?.index ?? null;
  }

  /** Choose a point of the shape in hand, or clear the choice. */
  selectVertex(index, notify = true) {
    this.tapVertex = null;
    this.setSelectedVertex(index, notify);
  }

  setSelectedVertex(index, notify = true) {
    this.setSelectedVertices(Number.isInteger(index) ? [index] : [], notify);
  }

  /** Choose several points of the shape in hand. The last one is the main point. */
  setSelectedVertices(indexes, notify = true) {
    const count = this.liveGeometry ? this.liveGeometry.length : 0;
    const valid = [];
    for (const index of Array.isArray(indexes) ? indexes : []) {
      if (Number.isInteger(index) && index >= 0 && index < count && !valid.includes(index)) {
        valid.push(index);
      }
    }
    const primary = valid.length ? valid[valid.length - 1] : null;
    const same = this.state.selectedVertex === primary
      && valid.length === this.state.selectedVertices.length
      && valid.every((index, at) => this.state.selectedVertices[at] === index);
    if (same) return;
    this.state.selectedVertices = valid;
    this.state.selectedVertex = primary;
    if (notify) this.cb.onVertexSelected?.(primary, [...valid]);
    this.requestDraw();
  }

  hitSegment(x, y) {
    if (!this.liveGeometry || this.liveGeometry.length < 2) return null;
    const points = this.liveGeometry.map((point) => this.toScreen(point));
    const feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
    const closed = feature?.geometry_type !== 'line';
    const total = closed ? points.length : points.length - 1;
    let best = 9;
    let index = null;
    for (let i = 0; i < total; i += 1) {
      const start = points[i];
      const end = points[(i + 1) % points.length];
      const distance = this.segmentDistance({ x, y }, start, end);
      if (distance <= best) {
        best = distance;
        index = i;
      }
    }
    return index;
  }

  /** A point on one edge of the selected shape, at the place nearest the pointer. */
  segmentLatLng(index, x, y) {
    if (!this.liveGeometry || this.liveGeometry.length < 2) return this.latLngAt(x, y);
    const points = this.liveGeometry.map((point) => this.toScreen(point));
    const feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
    const closed = feature?.geometry_type !== 'line';
    const start = points[clamp(index, 0, points.length - 1)];
    const end = closed ? points[(index + 1) % points.length] : points[clamp(index + 1, 0, points.length - 1)];
    const near = this.projectOnSegment({ x, y }, start, end);
    return this.latLngAt(near.x, near.y);
  }

  /** Snap a dragged point to a corner of another area, within a few pixels. */
  snapToCorner(latLng) {
    const target = this.toScreen(latLng);
    let best = 11;
    let found = null;
    for (const feature of this.state.features) {
      if (feature.id === this.activeFeatureId()) continue;
      if (!feature.points?.length || !this.categoryVisible(feature)) continue;
      for (const corner of feature.points) {
        const point = this.toScreen(corner);
        const distance = Math.hypot(point.x - target.x, point.y - target.y);
        if (distance < best) {
          best = distance;
          found = corner;
        }
      }
    }
    return found ? [found[0], found[1]] : latLng;
  }

  /** How a point will snap, and where it will land. */
  snapInfo(latLng) {
    if (this.state.snapCorners === false) return { point: latLng, kind: null };
    const corner = this.snapToCorner(latLng);
    if (corner !== latLng) return { point: corner, kind: 'corner' };
    const edge = this.snapToEdge(latLng);
    if (edge) return { point: edge, kind: 'edge' };
    const grid = this.snapToGrid(latLng);
    if (grid) return { point: grid, kind: 'grid' };
    return { point: latLng, kind: null };
  }

  /** Snap to a corner, then to an edge, then to the metre grid. */
  snapPoint(latLng) {
    return this.snapInfo(latLng).point;
  }

  /** Snap to the nearest point on an edge of another area, within a few pixels. */
  snapToEdge(latLng) {
    const target = this.toScreen(latLng);
    let best = 9;
    let found = null;
    for (const feature of this.state.features) {
      if (feature.id === this.activeFeatureId()) continue;
      if (!feature.points?.length || !this.categoryVisible(feature)) continue;
      const screenPoints = feature.points.map((point) => this.toScreen(point));
      const closed = feature.geometry_type !== 'line';
      const total = closed ? screenPoints.length : screenPoints.length - 1;
      for (let index = 0; index < total; index += 1) {
        const near = this.projectOnSegment(
          target,
          screenPoints[index],
          screenPoints[(index + 1) % screenPoints.length],
        );
        const distance = Math.hypot(target.x - near.x, target.y - near.y);
        if (distance < best) {
          best = distance;
          found = this.latLngAt(near.x, near.y);
        }
      }
    }
    return found;
  }

  /** Snap a dragged point to a line through the shape corners or along an old edge. */
  guideSnap(latLng, drag) {
    if (!drag?.base || !Array.isArray(drag.indexes) || drag.indexes.length !== 1) return null;
    const raw = this.toScreen(latLng);
    const threshold = 7;
    let bestLat = null;
    let bestLng = null;
    let bestLatDistance = threshold + 1;
    let bestLngDistance = threshold + 1;
    drag.base.forEach((point) => {
      if (!point) return;
      const screen = this.toScreen(point);
      const dy = Math.abs(raw.y - screen.y);
      if (dy <= threshold && dy < bestLatDistance) {
        bestLatDistance = dy;
        bestLat = point[0];
      }
      const dx = Math.abs(raw.x - screen.x);
      if (dx <= threshold && dx < bestLngDistance) {
        bestLngDistance = dx;
        bestLng = point[1];
      }
    });
    const axisDistance = Math.min(bestLatDistance, bestLngDistance);
    let bestLineDistance = threshold + 1;
    let bestLinePoint = null;
    let bestLine = null;
    const count = drag.base.length;
    const feature = this.state.features.find((item) => item.id === this.activeFeatureId());
    const ring = feature?.geometry_type !== 'line';
    const total = ring ? count : count - 1;
    for (let index = 0; index < total; index += 1) {
      const a = drag.base[index];
      const b = drag.base[(index + 1) % count];
      if (!a || !b) continue;
      const start = this.toScreen(a);
      const end = this.toScreen(b);
      const dx = end.x - start.x;
      const dy = end.y - start.y;
      const lengthSq = dx * dx + dy * dy;
      if (lengthSq < 1) continue;
      const t = ((raw.x - start.x) * dx + (raw.y - start.y) * dy) / lengthSq;
      const x = start.x + dx * t;
      const y = start.y + dy * t;
      const distance = Math.hypot(raw.x - x, raw.y - y);
      if (distance <= threshold && distance < bestLineDistance) {
        bestLineDistance = distance;
        bestLinePoint = this.latLngAt(x, y);
        bestLine = { kind: 'line', a, b };
      }
    }
    if (bestLine && bestLineDistance <= axisDistance) {
      return { point: bestLinePoint, guide: bestLine };
    }
    if (bestLat !== null || bestLng !== null) {
      return {
        point: [bestLat ?? latLng[0], bestLng ?? latLng[1]],
        guide: { kind: 'axis', lat: bestLat, lng: bestLng },
      };
    }
    return null;
  }

  /** Snap to a whole metre on the grid that is drawn for close work. */
  snapToGrid(latLng) {
    const mpp = this.metresPerPixel();
    if (mpp > GRID_MAX_MPP) return null;
    const zoom = this.view.zoom;
    const step = mpp < 0.02 ? 1 : 2;
    const gap = step / mpp;
    const x = Math.round(lonToX(latLng[1], zoom) / gap) * gap;
    const y = Math.round(latToY(latLng[0], zoom) / gap) * gap;
    return [clamp(yToLat(y, zoom), -85, 85), xToLon(x, zoom)];
  }

  /** A copy of the shape at the start of a point drag, for the square rule. */
  baseGeometry() {
    return this.liveGeometry ? this.liveGeometry.map((point) => [point[0], point[1]]) : null;
  }

  /**
   * Keep a four corner area a rectangle while one corner moves.
   * The corner moves with the pointer, the corner across from it stays put,
   * and the other two follow, so every corner stays square.
   */
  keepSquareFrom(index, base) {
    const points = this.liveGeometry;
    if (!points || points.length !== 4 || !base || base.length !== 4) return;
    const far = (index + 2) % 4;
    const next = (index + 1) % 4;
    const prev = (index + 3) % 4;
    const screen = points.map((point) => this.toScreen(point));
    const baseScreen = base.map((point) => this.toScreen(point));
    const opposite = screen[far];
    const dragged = screen[index];
    const centre = { x: (opposite.x + dragged.x) / 2, y: (opposite.y + dragged.y) / 2 };
    const half = { x: dragged.x - centre.x, y: dragged.y - centre.y };
    const baseCentre = {
      x: (baseScreen[index].x + baseScreen[far].x) / 2,
      y: (baseScreen[index].y + baseScreen[far].y) / 2,
    };
    const side = -half.y * (baseScreen[next].x - baseCentre.x) + half.x * (baseScreen[next].y - baseCentre.y) < 0 ? -1 : 1;
    const perp = { x: -half.y * side, y: half.x * side };
    points[next] = this.latLngAt(centre.x + perp.x, centre.y + perp.y);
    points[prev] = this.latLngAt(centre.x - perp.x, centre.y - perp.y);
  }

  /** True when the pointer is inside the selected area, so a drag moves the whole area. */
  hitInsideSelected(x, y) {
    if (!this.state.shapeEditing || this.state.tool !== 'edit') return false;
    if (this.state.selectedFeatureId === null || !this.liveGeometry) return false;
    const feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
    if (!feature || feature.geometry_type === 'line' || this.liveGeometry.length < 3) return false;
    const latLng = this.latLngAt(x, y);
    return pointInPolygon(latLng[0], latLng[1], this.liveGeometry);
  }

  insertVertex(index, point) {
    if (!this.liveGeometry) return null;
    const target = clamp(index + 1, 0, this.liveGeometry.length);
    this.liveGeometry.splice(target, 0, [point[0], point[1]]);
    this.requestDraw();
    return this.liveGeometry.map((item) => [item[0], item[1]]);
  }

  removeVertex(index) {
    if (!this.liveGeometry) return null;
    const feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
    const minimum = feature?.geometry_type === 'line' ? 2 : 3;
    if (this.liveGeometry.length <= minimum) return null;
    if (index < 0 || index >= this.liveGeometry.length) return null;
    this.liveGeometry.splice(index, 1);
    this.requestDraw();
    return this.liveGeometry.map((item) => [item[0], item[1]]);
  }

  /** Remove the chosen points of the selected shape and tell the editor. */
  removeVerticesAt(indexes, x, y) {
    if (!this.liveGeometry) return null;
    const feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
    const minimum = feature?.geometry_type === 'line' ? 2 : 3;
    const chosen = [...new Set(indexes)]
      .filter((index) => Number.isInteger(index) && index >= 0 && index < this.liveGeometry.length)
      .sort((a, b) => b - a);
    if (!chosen.length || this.liveGeometry.length - chosen.length < minimum) {
      this.cb.onDraftError?.(
        feature?.geometry_type === 'line' ? 'A fence needs at least 2 points.' : 'An area needs at least 3 points.',
      );
      return null;
    }
    chosen.forEach((index) => this.liveGeometry.splice(index, 1));
    this.tapVertex = null;
    this.setSelectedVertices([]);
    this.requestDraw();
    const points = this.liveGeometry.map((item) => [item[0], item[1]]);
    this.cb.onFeatureGeometry?.(this.state.selectedFeatureId, points, 'remove');
    this.refreshHoverAt(x, y);
    return points;
  }

  /** Remove one point of the selected shape and tell the editor. */
  removeVertexAt(index, x, y) {
    return this.removeVerticesAt([index], x, y);
  }

  /** Move the chosen points by a distance in metres. */
  nudgeVertex(dxMetres, dyMetres) {
    if (!this.liveGeometry || !this.state.selectedVertices.length) return;
    const mpp = this.metresPerPixel();
    const [dLat, dLng] = this.latLngDelta(dxMetres / mpp, -dyMetres / mpp);
    this.state.selectedVertices.forEach((at) => {
      const point = this.liveGeometry[at];
      if (point) this.liveGeometry[at] = [clamp(point[0] + dLat, -85, 85), point[1] + dLng];
    });
    this.requestDraw();
    this.cb.onFeatureGeometry?.(
      this.state.selectedFeatureId,
      this.liveGeometry.map((item) => [item[0], item[1]]),
      'nudge',
    );
  }

  /* ------------------------------ rendering ------------------------------ */

  notifyViewChange() {
    const view = this.getView();
    const key = `${view.lat}|${view.lng}|${view.zoom}`;
    if (key === this.lastViewKey) return;
    this.lastViewKey = key;
    this.cb.onViewChange?.(view);
  }

  requestDraw() {
    this.notifyViewChange();
    if (this.raf) return;
    this.raf = requestAnimationFrame(() => {
      this.raf = 0;
      this.draw();
    });
  }

  draw() {
    const ctx = this.ctx;
    const { w, h, dpr } = this.size;
    if (!ctx || !w || !h) return;

    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, w, h);
    ctx.fillStyle = this.palette.mapBg;
    ctx.fillRect(0, 0, w, h);

    if (!this.skipTiles) this.drawTiles(ctx);
    this.drawGrid(ctx);
    this.gateLabelRects = [];
    this.gateLabelJobs = [];
    this.placedLabelRects = [];
    this.sectionLabelRects = [];
    this.labelHits = [];
    const animalDraws = this.animalDraws();
    const markerRects = animalDraws.map(({ point }) => ({
      left: point.x - 10, top: point.y - 10, width: 20, height: 20,
    }));
    this.drawFeatures(ctx, animalDraws, markerRects);
    this.drawSectionPreview(ctx);
    this.drawGuides(ctx);
    this.drawSnapMark(ctx);
    this.drawMarquee(ctx);
    this.drawPreview(ctx);
    this.drawConflictPreview(ctx);
    this.drawPending(ctx);
    this.drawDraft(ctx);
    this.drawRect(ctx);
    this.drawMeasure(ctx);
    this.drawPlacing(ctx);
    this.drawGatePreview(ctx);
    this.flushGateLabels(ctx);
    this.drawAnimals(ctx, animalDraws, markerRects);
    this.drawPhotoMarkers(ctx);
    this.drawIssueMarkers(ctx);
    this.drawUserLocation(ctx);
    this.drawHiddenLabelNotice(ctx);
    this.drawEditMeasure(ctx);
    this.drawShapeIssue(ctx);
    this.drawScale(ctx);
    this.drawAttribution(ctx);
  }

  /** A metre grid for close work, where the stretched picture is soft. */
  drawGrid(ctx) {
    const { w, h } = this.size;
    const { lat, lng, zoom } = this.view;
    const mpp = this.metresPerPixel();
    if (mpp > GRID_MAX_MPP) return;
    const step = mpp < 0.02 ? 1 : 2;
    const gap = step / mpp;
    const left = lonToX(lng, zoom) - w / 2;
    const top = latToY(lat, zoom) - h / 2;
    ctx.save();
    if (mpp < VEIL_MAX_MPP) {
      ctx.globalAlpha = this.palette.veil ?? 0.35;
      ctx.fillStyle = this.palette.mapBg;
      ctx.fillRect(0, 0, w, h);
      ctx.globalAlpha = 1;
    }
    ctx.lineWidth = 1;
    const line = (strong, x1, y1, x2, y2) => {
      ctx.strokeStyle = strong ? this.palette.gridStrong : this.palette.grid;
      ctx.beginPath();
      ctx.moveTo(x1, y1);
      ctx.lineTo(x2, y2);
      ctx.stroke();
    };
    for (let x = Math.ceil(left / gap) * gap - left; x < w; x += gap) {
      const at = Math.round(x) + 0.5;
      line(Math.round((x + left) / gap) % 5 === 0, at, 0, at, h);
    }
    for (let y = Math.ceil(top / gap) * gap - top; y < h; y += gap) {
      const at = Math.round(y) + 0.5;
      line(Math.round((y + top) / gap) % 5 === 0, 0, at, w, at);
    }
    ctx.restore();
  }

  /** Live area and length while the shape in hand is edited. */
  drawEditMeasure(ctx) {
    if (!this.state.shapeEditing || this.state.tool !== 'edit'
      || this.state.selectedFeatureId === null || !this.liveGeometry || this.liveGeometry.length < 2) return;
    const feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
    if (!feature) return;
    const text = feature.geometry_type === 'line'
      ? `Length ${formatLength(polylineLengthM(this.liveGeometry))}`
      : `Area ${formatAreaAuto(polygonAreaSqm(this.liveGeometry))} · Perimeter ${formatLength(perimeterM(this.liveGeometry))}`;
    ctx.save();
    this.setFont(ctx, 600, 10.5);
    const width = ctx.measureText(text).width + 18;
    ctx.restore();
    const left = clamp(this.size.w - width - 6, 6, 10);
    this.drawLabelBox(ctx, { left, top: 10, width, height: 22 }, text, this.palette.labelBorder, 1.25, 6);
  }

  /** Show a shape problem and its crossing edges while a point is dragged. */
  drawShapeIssue(ctx) {
    if (this.drag?.type !== 'vertex' || (!this.state.shapeEditing && this.editFeatureId === null)
      || this.activeFeatureId() === null || !this.liveGeometry) return;
    const feature = this.state.features.find((item) => item.id === this.activeFeatureId());
    if (!feature) return;
    const ring = feature.geometry_type !== 'line';
    const check = shapeCheck(this.liveGeometry, ring);
    if (check.crossingEdges.length) {
      ctx.save();
      ctx.strokeStyle = this.palette.warning;
      ctx.lineWidth = 4;
      ctx.lineCap = 'round';
      ctx.lineJoin = 'round';
      check.crossingEdges.forEach((index) => {
        const a = this.toScreen(this.liveGeometry[index]);
        const b = this.toScreen(this.liveGeometry[(index + 1) % this.liveGeometry.length]);
        ctx.beginPath();
        ctx.moveTo(a.x, a.y);
        ctx.lineTo(b.x, b.y);
        ctx.stroke();
      });
      ctx.restore();
    }
    if (!check.problem) return;
    ctx.save();
    this.setFont(ctx, 600, 10.5);
    const width = ctx.measureText(check.problem).width + 18;
    ctx.restore();
    const left = Math.max(6, (this.size.w - width) / 2);
    this.drawLabelBox(ctx, { left, top: 38, width, height: 22 }, check.problem, this.palette.warning, 1.5, 6);
  }

  /** Dashed guide lines while a point drag uses straight guides. */
  drawGuides(ctx) {
    if (!this.guide || !this.state.straightGuides || this.drag?.type !== 'vertex'
      || (!this.state.shapeEditing && this.editFeatureId === null) || this.state.tool !== 'edit') return;
    const { w, h } = this.size;
    ctx.save();
    ctx.strokeStyle = this.palette.accent;
    ctx.lineWidth = 1;
    ctx.globalAlpha = 0.85;
    ctx.setLineDash([5, 5]);
    ctx.beginPath();
    if (this.guide.kind === 'axis') {
      if (Number.isFinite(this.guide.lat)) {
        const y = this.toScreen([this.guide.lat, this.view.lng]).y;
        ctx.moveTo(0, y);
        ctx.lineTo(w, y);
      }
      if (Number.isFinite(this.guide.lng)) {
        const x = this.toScreen([this.view.lat, this.guide.lng]).x;
        ctx.moveTo(x, 0);
        ctx.lineTo(x, h);
      }
    } else if (this.guide.kind === 'line') {
      const a = this.toScreen(this.guide.a);
      const b = this.toScreen(this.guide.b);
      const dx = b.x - a.x;
      const dy = b.y - a.y;
      const length = Math.hypot(dx, dy) || 1;
      const ux = dx / length;
      const uy = dy / length;
      const reach = Math.hypot(w, h);
      ctx.moveTo(a.x - ux * reach, a.y - uy * reach);
      ctx.lineTo(a.x + ux * reach, a.y + uy * reach);
    }
    ctx.stroke();
    ctx.restore();
  }

  /** Show the corner, edge or metre line that a dragged point will snap to. */
  drawSnapMark(ctx) {
    if (!this.snapMark || this.drag?.type !== 'vertex' || (!this.state.shapeEditing && this.editFeatureId === null)
      || this.state.tool !== 'edit') return;
    const point = this.toScreen(this.snapMark.point);
    ctx.save();
    ctx.beginPath();
    ctx.arc(point.x, point.y, 9, 0, Math.PI * 2);
    ctx.lineWidth = 5;
    ctx.strokeStyle = this.palette.halo;
    ctx.stroke();
    ctx.beginPath();
    ctx.arc(point.x, point.y, 9, 0, Math.PI * 2);
    ctx.lineWidth = 2;
    ctx.strokeStyle = this.palette.accent;
    ctx.stroke();
    ctx.beginPath();
    if (this.snapMark.kind === 'corner') {
      ctx.rect(point.x - 4, point.y - 4, 8, 8);
    } else if (this.snapMark.kind === 'edge' || this.snapMark.kind === 'guide') {
      ctx.moveTo(point.x, point.y - 5);
      ctx.lineTo(point.x + 5, point.y);
      ctx.lineTo(point.x, point.y + 5);
      ctx.lineTo(point.x - 5, point.y);
      ctx.closePath();
    } else {
      ctx.moveTo(point.x - 5, point.y);
      ctx.lineTo(point.x + 5, point.y);
      ctx.moveTo(point.x, point.y - 5);
      ctx.lineTo(point.x, point.y + 5);
    }
    ctx.fillStyle = this.palette.vertexFill;
    ctx.fill();
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = this.palette.accent;
    ctx.stroke();
    ctx.restore();
  }

  /** A scale bar in the chosen distance unit. */
  drawScale(ctx) {
    const { w, h } = this.size;
    if (w < 260 || h < 200) return;
    const mpp = this.metresPerPixel();
    const steps = [0.1, 0.25, 0.5, 1, 2, 5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000, 10000];
    let metres = steps[0];
    for (const step of steps) {
      metres = step;
      if (step / mpp >= 60) break;
    }
    const width = clamp(metres / mpp, 30, 170);
    const label = formatLength(metres);
    const x = 14;
    const y = h - 44;
    ctx.save();
    this.setFont(ctx, 600, 10.5);
    const boxWidth = Math.max(width, ctx.measureText(label).width) + 12;
    ctx.fillStyle = this.palette.attributionBg;
    ctx.fillRect(x, y, boxWidth, 30);
    ctx.strokeStyle = this.palette.labelBorder;
    ctx.lineWidth = 1;
    ctx.strokeRect(x + 0.5, y + 0.5, boxWidth - 1, 29);
    ctx.fillStyle = this.palette.attributionText;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText(label, x + 6, y + 9);
    ctx.strokeStyle = this.palette.attributionText;
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.moveTo(x + 6, y + 22);
    ctx.lineTo(x + 6 + width, y + 22);
    ctx.stroke();
    ctx.restore();
  }

  tileUrl(template, x, y, z) {
    return template
      .replace(/\{z\}/g, String(z))
      .replace(/\{x\}/g, String(x))
      .replace(/\{y\}/g, String(y));
  }

  getTile(key, url, checkEmpty = false) {
    let image = this.tiles.get(key);
    if (!image) {
      image = new Image();
      image.decoding = 'async';
      let retried = false;
      // The default tile hosts allow CORS, so the page can read the pixels of a tile.
      if (checkEmpty) image.crossOrigin = 'anonymous';
      if (this.emptyTiles.has(key)) image.__auroraEmpty = true;
      image.onload = () => {
        if (checkEmpty && this.isEmptyTile(image)) {
          image.__auroraEmpty = true;
          this.emptyTiles.add(key);
          if (this.emptyTiles.size > 700) {
            this.emptyTiles.delete(this.emptyTiles.values().next().value);
          }
        }
        this.requestDraw();
      };
      image.onerror = () => {
        // A host without CORS cannot be read back. Load it again without CORS.
        if (checkEmpty && !retried) {
          retried = true;
          image.removeAttribute('crossorigin');
          image.src = url;
        }
      };
      image.src = url;
      this.tiles.set(key, image);
      if (this.tiles.size > 700) {
        const oldest = this.tiles.keys().next().value;
        if (oldest) this.tiles.delete(oldest);
      }
    }
    return image;
  }

  /** An image tile that the map can draw now. */
  tileReady(image) {
    return Boolean(image) && image.complete && image.naturalWidth > 0 && !image.__auroraEmpty;
  }

  /**
   * Esri answers a tile that has no picture for an area with a 200 OK
   * "Map data not yet available" box: a flat grey tile with white text.
   * Treat it as missing, so a lower zoom level can fill the place.
   */
  isEmptyTile(image) {
    try {
      const probe = document.createElement('canvas');
      probe.width = 16;
      probe.height = 16;
      const ctx = probe.getContext('2d', { willReadFrequently: true });
      ctx.drawImage(image, 0, 0, 16, 16);
      const data = ctx.getImageData(0, 0, 16, 16).data;
      let flat = 0;
      let count = 0;
      for (let i = 0; i < data.length; i += 4) {
        if (data[i + 3] < 16) continue;
        count += 1;
        const r = data[i];
        const g = data[i + 1];
        const b = data[i + 2];
        const low = Math.min(r, g, b);
        const high = Math.max(r, g, b);
        // A light neutral grey, with text or noise that the small probe blurs.
        if (high - low <= 8 && low >= 140 && low <= 250) flat += 1;
      }
      return count > 0 && flat / count > 0.65;
    } catch {
      // The browser does not let the page read the pixels of this image.
      return false;
    }
  }

  /** The current tile grid: style, zoom and the range of visible tiles. */
  tileGrid() {
    const style = this.basemaps[this.mapStyle] || this.basemaps.satellite;
    const { w, h } = this.size;
    const { lat, lng, zoom } = this.view;
    const tileZoom = Math.min(zoom, style.maxZoom || MAX_ZOOM);
    const scale = 2 ** (zoom - tileZoom);
    const size = TILE * scale;
    const max = 2 ** tileZoom;
    const left = lonToX(lng, tileZoom) * scale - w / 2;
    const top = latToY(lat, tileZoom) * scale - h / 2;
    return {
      style, tileZoom, size, max, left, top,
      startX: Math.floor(left / size),
      endX: Math.floor((left + w) / size),
      startY: Math.max(0, Math.floor(top / size)),
      endY: Math.min(max - 1, Math.floor((top + h) / size)),
    };
  }

  /** The tile URLs for the current view, so the browser can save them for offline use. */
  visibleTileUrls() {
    if (!this.size.w || !this.size.h) return [];
    const { style, tileZoom, max, startX, endX, startY, endY } = this.tileGrid();
    const urls = new Set();
    for (let y = startY; y <= endY; y += 1) {
      for (let x = startX; x <= endX; x += 1) {
        const wrappedX = ((x % max) + max) % max;
        if (style.url) urls.add(this.tileUrl(style.url, wrappedX, y, tileZoom));
        if (style.labelsUrl) urls.add(this.tileUrl(style.labelsUrl, wrappedX, y, tileZoom));
      }
    }
    return [...urls];
  }

  /** The latitude and longitude box of the current view. */
  viewBounds() {
    if (Number(this.size.w) > 0 && Number(this.size.h) > 0) {
      const [north, west] = this.latLngAt(0, 0);
      const [south, east] = this.latLngAt(this.size.w, this.size.h);
      return {
        north: Math.max(north, south), south: Math.min(north, south),
        west: Math.min(west, east), east: Math.max(west, east),
      };
    }
    const span = 0.01;
    return { north: this.view.lat + span / 2, south: this.view.lat - span / 2, west: this.view.lng - span / 2, east: this.view.lng + span / 2 };
  }

  /** Tile URLs for a map box and zoom range, up to a tile limit. */
  tileUrlsForBounds(bounds, minZoom, maxZoom, limit = 1600) {
    const north = Number(bounds?.north);
    const south = Number(bounds?.south);
    const west = Number(bounds?.west);
    const east = Number(bounds?.east);
    if (![north, south, west, east, minZoom, maxZoom].every(Number.isFinite)) return null;
    if (south >= north || west >= east || north > 85 || south < -85 || west < -180 || east > 180) return null;
    const style = this.basemaps[this.mapStyle] || this.basemaps.satellite;
    const topZoom = Math.min(style.maxZoom || MAX_ZOOM, 19);
    const low = clamp(Math.round(Number(minZoom)), 1, topZoom);
    const high = clamp(Math.round(Number(maxZoom)), low, topZoom);
    const urls = new Set();
    let count = 0;
    for (let z = low; z <= high; z += 1) {
      const max = 2 ** z;
      const xMin = Math.floor(lonToX(west, z) / TILE);
      const xMax = Math.floor(lonToX(east, z) / TILE);
      const yMin = clamp(Math.floor(latToY(north, z) / TILE), 0, max - 1);
      const yMax = clamp(Math.floor(latToY(south, z) / TILE), 0, max - 1);
      for (let y = yMin; y <= yMax; y += 1) {
        for (let x = xMin; x <= xMax; x += 1) {
          count += 1;
          if (count > limit) return { urls: [], count, limit, overLimit: true, low, high };
          const wrappedX = ((x % max) + max) % max;
          if (style.url) urls.add(this.tileUrl(style.url, wrappedX, y, z));
          if (style.labelsUrl) urls.add(this.tileUrl(style.labelsUrl, wrappedX, y, z));
        }
      }
    }
    return { urls: [...urls], count: urls.size, limit, overLimit: false, low, high };
  }

  drawUserLocation(ctx) {
    const location = this.state.userLocation;
    if (!location || !Number.isFinite(location.lat) || !Number.isFinite(location.lng)) return;
    const { x, y } = this.toScreen([location.lat, location.lng]);
    if (x < -40 || y < -40 || x > this.size.w + 40 || y > this.size.h + 40) return;
    ctx.save();
    const accuracy = Number(location.accuracy) || 0;
    if (accuracy > 0) {
      const radius = clamp(accuracy / Math.max(this.metresPerPixel(), 0.001), 6, Math.max(this.size.w, this.size.h));
      ctx.beginPath();
      ctx.arc(x, y, radius, 0, Math.PI * 2);
      ctx.fillStyle = 'rgba(47, 93, 138, 0.16)';
      ctx.fill();
      ctx.strokeStyle = 'rgba(47, 93, 138, 0.55)';
      ctx.lineWidth = 1;
      ctx.stroke();
    }
    ctx.beginPath();
    ctx.arc(x, y, 9, 0, Math.PI * 2);
    ctx.fillStyle = '#ffffff';
    ctx.fill();
    ctx.beginPath();
    ctx.arc(x, y, 6.5, 0, Math.PI * 2);
    ctx.fillStyle = '#2f5d8a';
    ctx.fill();
    ctx.beginPath();
    ctx.arc(x, y, 2.5, 0, Math.PI * 2);
    ctx.fillStyle = '#ffffff';
    ctx.fill();
    ctx.restore();
  }

  drawTiles(ctx) {
    // Close-up views go past the deepest tile level. Stretch the last level of tiles.
    const { style, tileZoom, size, max, left, top, startX, endX, startY, endY } = this.tileGrid();
    for (let y = startY; y <= endY; y += 1) {
      for (let x = startX; x <= endX; x += 1) {
        const wrappedX = ((x % max) + max) % max;
        const leftPx = Math.round(x * size - left);
        const topPx = Math.round(y * size - top);
        const tilePx = size + 1;
        if (style.url) {
          const image = this.getTile(
            `${this.mapStyle}|base|${tileZoom}/${wrappedX}/${y}`,
            this.tileUrl(style.url, wrappedX, y, tileZoom),
            true,
          );
          if (this.tileReady(image)) {
            ctx.drawImage(image, leftPx, topPx, tilePx, tilePx);
          } else if (image.complete || typeof navigator === 'undefined' || navigator.onLine !== false) {
            // The tile is still loading, or it does not exist at this level.
            // Offline, wait for a loading tile instead of asking for uncached lower levels.
            this.drawStretchedParent(ctx, style, wrappedX, y, tileZoom, leftPx, topPx, tilePx);
          }
        }
        if (style.labelsUrl) {
          const labels = this.getTile(
            `${this.mapStyle}|labels|${tileZoom}/${wrappedX}/${y}`,
            this.tileUrl(style.labelsUrl, wrappedX, y, tileZoom),
            true,
          );
          if (this.tileReady(labels)) {
            ctx.drawImage(labels, leftPx, topPx, tilePx, tilePx);
          }
        }
      }
    }
  }

  /**
   * Draw a lower level tile over the ground of a missing tile.
   * A level 20 tile that does not exist then shows the level 19 picture, stretched.
   */
  drawStretchedParent(ctx, style, x, y, z, leftPx, topPx, tilePx) {
    if (!style.url) return false;
    for (let up = 1; up <= 4; up += 1) {
      const parentZoom = z - up;
      if (parentZoom < MIN_ZOOM) return false;
      const factor = 2 ** up;
      const parentX = Math.floor(x / factor);
      const parentY = Math.floor(y / factor);
      const parentMax = 2 ** parentZoom;
      if (parentX < 0 || parentY < 0 || parentX >= parentMax || parentY >= parentMax) return false;
      const image = this.getTile(
        `${this.mapStyle}|base|${parentZoom}/${parentX}/${parentY}`,
        this.tileUrl(style.url, parentX, parentY, parentZoom),
        true,
      );
      if (!this.tileReady(image)) continue;
      const partWidth = image.naturalWidth / factor;
      const partHeight = image.naturalHeight / factor;
      const sx = (x - parentX * factor) * partWidth;
      const sy = (y - parentY * factor) * partHeight;
      ctx.drawImage(image, sx, sy, partWidth, partHeight, leftPx, topPx, tilePx, tilePx);
      return true;
    }
    return false;
  }

  roundRect(ctx, x, y, width, height, radius) {
    const r = Math.min(radius, width / 2, height / 2);
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.lineTo(x + width - r, y);
    ctx.quadraticCurveTo(x + width, y, x + width, y + r);
    ctx.lineTo(x + width, y + height - r);
    ctx.quadraticCurveTo(x + width, y + height, x + width - r, y + height);
    ctx.lineTo(x + r, y + height);
    ctx.quadraticCurveTo(x, y + height, x, y + height - r);
    ctx.lineTo(x, y + r);
    ctx.quadraticCurveTo(x, y, x + r, y);
    ctx.closePath();
  }

  /** The latitude and longitude shift of a feature that moves with the pointer. */
  featureMoveShift(feature) {
    if (this.drag?.type !== 'features' || !this.moveDelta) return null;
    return this.drag.ids.includes(feature.id) ? this.moveDelta : null;
  }

  featureScreenPoints(feature) {
    const base = this.liveGeometry && feature.id === this.activeFeatureId()
      ? this.liveGeometry
      : feature.points;
    const shift = this.featureMoveShift(feature);
    const points = shift
      ? base.map((point) => [point[0] + shift[0], point[1] + shift[1]])
      : base;
    return points.map((point) => this.toScreen(point));
  }

  drawFeatures(ctx, animalDraws, markerRects) {
    const selectedId = this.state.selectedFeatureId;
    const selectedIds = new Set(this.state.selectedFeatureIds);
    if (selectedId !== null) selectedIds.add(selectedId);
    const ordered = [...this.state.features].sort((a, b) => {
      const rank = (feature) => {
        if (selectedIds.has(feature.id)) return 100;
        if (feature.geometry_type === 'line') return 50;
        if (feature.category === 'building') return 40;
        if (feature.category === 'road') return 30;
        return 10;
      };
      return rank(a) - rank(b);
    });
    const labels = [];
    const labelMode = this.state.labelMode;
    const compact = this.state.labelNamesOnly;
    // The item under the pointer names itself, under On hover and Always.
    const hoveredId = labelMode === 'off' ? null : this.hoverId;
    const hoveredAnimalId = labelMode === 'off' ? null : this.hoverAnimalId;
    // Labels wait while the map moves, so they do not jump about.
    const labelsHidden = this.labelsHidden();
    let hiddenLabels = 0;

    for (const feature of ordered) {
      if (!feature.points?.length) continue;
      if (!this.categoryVisible(feature)) continue;
      const selected = selectedIds.has(feature.id);
      const isHovered = hoveredId === feature.id;
      const screenPoints = this.featureScreenPoints(feature);
      const allowed = this.state.labelCategories;
      const showNames = !labelsHidden && labelMode !== 'off'
        && (!Array.isArray(allowed) || allowed.includes(feature.category));
      // Gate widths show for the hovered or selected item under On hover,
      // for every item under Always, and for the gate in hand.
      if (feature.gates?.length) {
        const showWidths = !labelsHidden && labelMode !== 'off' && (labelMode === 'always' || selected || isHovered);
        this.drawFeatureGates(ctx, feature, showWidths);
      }

      if (feature.geometry_type === 'line') {
        this.drawFence(ctx, feature, screenPoints, selected);
        const length = this.polylineScreenLength(screenPoints);
        if (showNames && (selected || isHovered || (labelMode === 'always' && length > 55))) {
          const mid = this.lineScreenMidpoint(screenPoints);
          labels.push({ kind: 'feature', item: feature, selected, hovered: isHovered, cx: mid.x, cy: mid.y, size: length });
        }
      } else {
        this.drawPolygon(ctx, feature, screenPoints, selected);
        const xs = screenPoints.map((p) => p.x);
        const ys = screenPoints.map((p) => p.y);
        const minX = Math.min(...xs);
        const maxX = Math.max(...xs);
        const minY = Math.min(...ys);
        const maxY = Math.max(...ys);
        if (showNames && (selected || isHovered
          || (labelMode === 'always' && maxX - minX >= 52 && maxY - minY >= 34))) {
          const shift = this.featureMoveShift(feature) || [0, 0];
          const base = polygonCentroid(this.handlePoints(feature));
          const centre = this.toScreen([base[0] + shift[0], base[1] + shift[1]]);
          labels.push({
            kind: 'feature',
            item: feature,
            selected,
            hovered: isHovered,
            cx: centre.x,
            cy: centre.y,
            size: (maxX - minX) * (maxY - minY),
            tree: isTreeFeature(feature),
            bounds: { left: minX, top: minY, right: maxX, bottom: maxY },
          });
        }
      }
    }

    this.drawAreaSections(ctx);
    this.drawSoilTests(ctx);
    this.drawEquipment(ctx);
    this.drawSensors(ctx);

    // Markers go over the shapes, then the name labels go over the markers.
    // A label also moves clear of a marker, so the marker stays in view.
    this.drawAnimalMarkers(ctx, animalDraws);
    if (!labelsHidden && hoveredAnimalId !== null) {
      const draw = animalDraws.find((item) => item.animal.id === hoveredAnimalId);
      const name = draw && (draw.animal.name || draw.animal.eid);
      if (name) {
        const detail = compact ? '' : this.mapDetail(draw.animal);
        const metrics = this.measureFeatureLabel(ctx, name, detail);
        labels.push({
          kind: 'animal',
          item: draw.animal,
          selected: draw.selected,
          hovered: true,
          cx: draw.point.x,
          cy: draw.point.y + 16 + metrics.height / 2,
          size: 0,
        });
      }
    }

    // The hovered label comes first, so another label never hides it.
    // A label that would sit on another one moves up or down a little.
    labels.sort((a, b) => Number(b.hovered) - Number(a.hovered)
      || Number(b.selected) - Number(a.selected)
      || b.size - a.size);
    const placed = [];
    const labelDraws = [];
    const edge = 6;
    for (const label of labels) {
      const name = label.item.name || label.item.eid || '';
      const text = compact ? '' : this.mapDetail(label.item);
      const plants = compact ? [] : this.bedLabelPlants(label.item);
      const action = !compact && Boolean(this.state.bedPlantsEditable)
        && label.kind === 'feature' && ['garden', 'crop'].includes(label.item.category)
        && label.item.geometry_type !== 'line';
      const photos = !plants.length && (label.selected || label.hovered)
        ? this.labelPhotos(label.kind, label.item)
        : null;
      const photo = photos ? photos[0] : null;
      const metrics = this.measureFeatureLabel(ctx, name, text, Boolean(photo), plants.length, action);
      const down = metrics.height + 6;
      const side = metrics.width + 6;
      const treeBox = label.tree && label.bounds
        ? {
          left: label.bounds.left,
          top: label.bounds.top,
          width: label.bounds.right - label.bounds.left,
          height: label.bounds.bottom - label.bounds.top,
        }
        : null;
      const spots = treeBox
        ? [
          { x: label.cx, y: label.bounds.top - 6 - metrics.height / 2 },
          { x: label.cx, y: label.bounds.bottom + 6 + metrics.height / 2 },
          { x: label.bounds.left - 6 - metrics.width / 2, y: label.cy },
          { x: label.bounds.right + 6 + metrics.width / 2, y: label.cy },
        ]
        : [[0, 0], [0, -down], [0, down], [-side, 0], [side, 0]]
          .map(([dx, dy]) => ({ x: label.cx + dx, y: label.cy + dy }));
      let spot = null;
      for (const candidate of spots) {
        const left = clamp(
          candidate.x - metrics.width / 2,
          edge,
          Math.max(edge, this.size.w - metrics.width - edge),
        );
        const top = clamp(
          candidate.y - metrics.height / 2,
          edge,
          Math.max(edge, this.size.h - metrics.height - edge),
        );
        const rect = { left, top, width: metrics.width, height: metrics.height };
        const blocked = (treeBox && this.rectsOverlap(rect, treeBox, 2))
          || placed.some((other) => this.rectsOverlap(rect, other, 4))
          || this.gateLabelRects.some((other) => this.rectsOverlap(rect, other, 4))
          || this.sectionLabelRects.some((other) => this.rectsOverlap(rect, other, 4))
          || markerRects.some((other) => this.rectsOverlap(rect, other, 4));
        if (!blocked) {
          spot = rect;
          break;
        }
      }
      if (!spot) {
        hiddenLabels += 1;
        continue;
      }
      placed.push(spot);
      labelDraws.push({ label, name, text, rect: spot, photo, plants, action });
    }
    this.placedLabelRects = placed;
    this.hiddenLabelCount = labelMode === 'always' && !labelsHidden ? hiddenLabels : 0;

    // Edge lengths go under the name labels, and stay clear of them.
    if (this.state.shapeEditing && selectedId !== null && this.liveGeometry && this.state.tool === 'edit') {
      const edgeFeature = this.state.features.find((item) => item.id === selectedId);
      if (edgeFeature && edgeFeature.geometry_type !== 'line') {
        const shift = this.featureMoveShift(edgeFeature) || [0, 0];
        this.drawEdgeLengths(
          ctx,
          this.liveGeometry.map((item) => this.toScreen([item[0] + shift[0], item[1] + shift[1]])),
          placed,
        );
      }
    }

    for (const draw of labelDraws) {
      const x = draw.rect.left + draw.rect.width / 2;
      const y = draw.rect.top + draw.rect.height / 2;
      this.drawFeatureLabel(ctx, x, y, draw.name, draw.text, draw.label.selected, draw.photo, draw.plants, draw.action);
      if (draw.action) this.addLabelActionHit(draw.label.kind, draw.label.item, draw.rect);
      if (draw.plants.length) this.addLabelPlantHits(draw.label.kind, draw.label.item, draw.rect, draw.plants.length);
      else if (draw.photo) this.addLabelPhotoHit(draw.label.kind, draw.label.item, draw.rect);
    }
    this.flushGateLabels(ctx);

    const handleIds = this.handleIds();
    const selectedNow = new Set(this.state.selectedFeatureIds);
    if (this.state.selectedFeatureId !== null) selectedNow.add(this.state.selectedFeatureId);
    handleIds.forEach((id) => {
      const handleFeature = this.state.features.find((item) => item.id === id);
      if (!handleFeature?.points?.length) return;
      const shift = this.featureMoveShift(handleFeature) || [0, 0];
      const sourcePoints = this.handlePoints(handleFeature);
      const owners = this.sharedCornerOwners(handleFeature, sourcePoints);
      const handlePoints = sourcePoints
        .map((item) => this.toScreen([item[0] + shift[0], item[1] + shift[1]]));
      const single = handleIds.length === 1;
      handlePoints.forEach((point, index) => {
        const chosen = single && this.state.selectedVertices.includes(index);
        ctx.beginPath();
        ctx.arc(point.x, point.y, chosen ? 7 : 6, 0, Math.PI * 2);
        ctx.fillStyle = this.palette.vertexFill;
        ctx.fill();
        ctx.lineWidth = chosen ? 2.5 : 2;
        ctx.strokeStyle = this.palette.accent;
        ctx.stroke();
        if (chosen) {
          ctx.beginPath();
          ctx.arc(point.x, point.y, 11, 0, Math.PI * 2);
          ctx.lineWidth = 2;
          ctx.strokeStyle = this.palette.accent;
          ctx.stroke();
        }
        // A small link mark shows a corner that another area shares.
        const sharedOwners = owners[index] || [];
        if (sharedOwners.length) {
          const linked = sharedOwners.some((owner) => selectedNow.has(owner));
          ctx.save();
          ctx.strokeStyle = linked ? this.palette.accent : this.palette.labelBorder;
          ctx.lineWidth = 1.6;
          ctx.fillStyle = this.palette.vertexFill;
          [10, 14.5].forEach((dx) => {
            ctx.beginPath();
            ctx.arc(point.x + dx, point.y + 11, 2.6, 0, Math.PI * 2);
            ctx.fill();
            ctx.stroke();
          });
          ctx.restore();
        }
      });
      if (!single) return;
      const line = handleFeature.geometry_type === 'line';
      const edgeCount = line ? handlePoints.length - 1 : handlePoints.length;
      for (let index = 0; !this.state.removingVertex && index < edgeCount; index += 1) {
        const a = handlePoints[index];
        const b = handlePoints[(index + 1) % handlePoints.length];
        if (Math.hypot(b.x - a.x, b.y - a.y) < 16) continue;
        ctx.beginPath();
        ctx.arc((a.x + b.x) / 2, (a.y + b.y) / 2, 3, 0, Math.PI * 2);
        ctx.fillStyle = this.palette.vertexFill;
        ctx.fill();
        ctx.lineWidth = 1.25;
        ctx.strokeStyle = this.palette.accent;
        ctx.stroke();
      }
      ctx.save();
      this.setFont(ctx, 700, 10);
      ctx.textAlign = 'left';
      ctx.textBaseline = 'bottom';
      handlePoints.forEach((point, index) => {
        const text = String(index + 1);
        ctx.lineWidth = 3;
        ctx.strokeStyle = this.palette.halo;
        ctx.strokeText(text, point.x + 7, point.y - 5);
        ctx.fillStyle = this.palette.accent;
        ctx.fillText(text, point.x + 7, point.y - 5);
      });
      ctx.restore();
    });

    // A tree or shrub has one round resize handle on the edge of its canopy.
    const treeResize = this.treeResizeTarget();
    if (treeResize) {
      const handle = this.treeResizeHandle(treeResize.points);
      ctx.save();
      ctx.beginPath();
      ctx.arc(handle.x, handle.y, TREE_HANDLE_RADIUS, 0, Math.PI * 2);
      ctx.fillStyle = this.palette.vertexFill;
      ctx.fill();
      ctx.lineWidth = 2.4;
      ctx.strokeStyle = this.palette.accent;
      ctx.stroke();
      ctx.beginPath();
      ctx.moveTo(handle.x - 4.5, handle.y + 3);
      ctx.lineTo(handle.x + 4.5, handle.y - 3);
      ctx.moveTo(handle.x - 4.5, handle.y - 3);
      ctx.lineTo(handle.x - 1.5, handle.y - 3);
      ctx.moveTo(handle.x - 4.5, handle.y - 3);
      ctx.lineTo(handle.x - 4.5, handle.y);
      ctx.moveTo(handle.x + 4.5, handle.y + 3);
      ctx.lineTo(handle.x + 1.5, handle.y + 3);
      ctx.moveTo(handle.x + 4.5, handle.y + 3);
      ctx.lineTo(handle.x + 4.5, handle.y);
      ctx.lineWidth = 1.8;
      ctx.stroke();
      ctx.restore();
    }

    // The rotate handle sits above the selected area. Drag it to turn the shape.
    const rotate = this.rotateTarget();
    if (rotate) {
      const handle = this.rotateHandle(rotate.points);
      ctx.save();
      ctx.beginPath();
      ctx.moveTo(handle.centreScreen.x, handle.centreScreen.y);
      ctx.lineTo(handle.x, handle.y);
      ctx.setLineDash([4, 4]);
      ctx.lineWidth = 1.5;
      ctx.strokeStyle = this.palette.accent;
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.beginPath();
      ctx.arc(handle.x, handle.y, ROTATE_HANDLE_RADIUS, 0, Math.PI * 2);
      ctx.fillStyle = this.palette.vertexFill;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = this.palette.accent;
      ctx.stroke();
      ctx.beginPath();
      ctx.arc(handle.x, handle.y, ROTATE_HANDLE_ARROW_RADIUS, -Math.PI * 0.75, Math.PI * 0.3);
      ctx.lineWidth = 1.8;
      ctx.stroke();
      ctx.restore();
    }

    this.drawSectionHandles(ctx);
  }

  /** Corner resize handles and a rotation handle for the selected monitoring section. */
  drawSectionHandles(ctx) {
    const target = this.selectedSectionTarget();
    if (!target) return;
    const screenPoints = target.points.map((point) => this.toScreen(point));
    ctx.save();
    screenPoints.forEach((point) => {
      ctx.beginPath();
      ctx.arc(point.x, point.y, SECTION_HANDLE_RADIUS, 0, Math.PI * 2);
      ctx.fillStyle = this.palette.vertexFill;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = this.palette.accent;
      ctx.stroke();
    });
    const handle = this.rotateHandle(target.points);
    ctx.beginPath();
    ctx.moveTo(handle.centreScreen.x, handle.centreScreen.y);
    ctx.lineTo(handle.x, handle.y);
    ctx.setLineDash([4, 4]);
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = this.palette.accent;
    ctx.stroke();
    ctx.setLineDash([]);
    ctx.beginPath();
    ctx.arc(handle.x, handle.y, ROTATE_HANDLE_RADIUS, 0, Math.PI * 2);
    ctx.fillStyle = this.palette.vertexFill;
    ctx.fill();
    ctx.lineWidth = 2;
    ctx.strokeStyle = this.palette.accent;
    ctx.stroke();
    ctx.beginPath();
    ctx.arc(handle.x, handle.y, ROTATE_HANDLE_ARROW_RADIUS, -Math.PI * 0.75, Math.PI * 0.3);
    ctx.lineWidth = 1.8;
    ctx.stroke();
    ctx.restore();
  }


  /** Drop the hover. A true result means the map must draw again. */
  clearHover() {
    if (this.hoverCheck) {
      cancelAnimationFrame(this.hoverCheck);
      this.hoverCheck = 0;
    }
    if (this.hoverId === null && this.hoverAnimalId === null) return false;
    this.hoverId = null;
    this.hoverAnimalId = null;
    this.cb.onHoverLabel?.(null);
    return true;
  }

  /** True while the map or an item moves, so labels do not sit over the map or item. */
  labelsHidden() {
    const drag = this.drag?.type;
    return drag === 'pan' || drag === 'features' || drag === 'rotate' || drag === 'tree-resize'
      || drag === 'section-move' || drag === 'section-rotate' || drag === 'section-resize' || this.zooming;
  }

  /** Look once under the pointer. Draw only when the named item changes. */
  checkHover() {
    const active = this.state.labelMode !== 'off' && this.pointer;
    const point = active ? this.toScreen(this.pointer) : null;
    let animal = active ? this.hitAnimal(point.x, point.y) : null;
    let feature = active && !animal ? this.featureAt(this.pointer[0], this.pointer[1]) : null;
    // Keep a label open while the pointer moves onto its photo.
    if (active && !animal && !feature) {
      const hit = this.labelPhotoAt(point.x, point.y);
      if (hit) {
        if (hit.kind === 'animal') animal = this.state.animals.find((item) => item.id === hit.id) || null;
        else feature = this.state.features.find((item) => item.id === hit.id) || null;
      }
    }
    const featureId = feature ? feature.id : null;
    const animalId = animal ? animal.id : null;
    if (featureId === this.hoverId && animalId === this.hoverAnimalId) return;
    this.hoverId = featureId;
    this.hoverAnimalId = animalId;
    this.cb.onHoverLabel?.(animal || feature || null);
    this.requestDraw();
  }

  /** A long press on a touch screen shows the name of the item under the finger. */
  startLongPress(x, y) {
    this.cancelLongPress();
    this.longPressStart = { x, y };
    this.longPressTimer = setTimeout(() => {
      this.longPressTimer = 0;
      if (!this.longPressStart || this.state.labelMode === 'off') return;
      const latLng = this.latLngAt(x, y);
      const animal = this.hitAnimal(x, y);
      const feature = animal ? null : this.featureAt(latLng[0], latLng[1]);
      const item = animal || feature;
      if (!item) return;
      this.pointer = latLng;
      this.hoverId = feature ? feature.id : null;
      this.hoverAnimalId = animal ? animal.id : null;
      this.longPressShown = true;
      this.cb.onHoverLabel?.(item);
      this.requestDraw();
    }, 550);
  }

  cancelLongPress() {
    if (this.longPressTimer) clearTimeout(this.longPressTimer);
    this.longPressTimer = 0;
    this.longPressStart = null;
  }

  /** End the long press. A true result means the named item must be dropped. */
  endLongPress() {
    this.cancelLongPress();
    if (!this.longPressShown) return false;
    this.longPressShown = false;
    return true;
  }

  /** Ask for a hover check. Many moves in one frame cost one lookup. */
  updateHover() {
    if (this.hoverCheck) return;
    this.hoverCheck = requestAnimationFrame(() => {
      this.hoverCheck = 0;
      this.checkHover();
    });
  }

  /** Look up the hover again at a screen point after an edit. */
  refreshHoverAt(x, y) {
    this.screenCache.clear();
    this.pointer = this.latLngAt(x, y);
    if (this.state.labelMode !== 'off') this.checkHover();
  }

  /** The gate near this screen point, if there is one. */
  gateAt(x, y, reach = 9) {
    let best = null;
    const handleReach = reach + 4;
    this.state.features.forEach((feature) => {
      if (!feature.gates?.length) return;
      const ring = feature.geometry_type !== 'line';
      const points = this.liveGeometry && feature.id === this.activeFeatureId()
        ? this.liveGeometry
        : feature.points;
      feature.gates.forEach((gate, index) => {
        const shape = gateGeometry(points, gate, { ring });
        if (!shape) return;
        const [start, end] = shape.opening.map((point) => this.toScreen(point));
        const handle = this.toScreen(shape.centre);
        const lineDistance = this.segmentDistance({ x, y }, start, end);
        const handleDistance = Math.hypot(x - handle.x, y - handle.y);
        const onHandle = handleDistance <= handleReach;
        if (!onHandle && lineDistance > reach) return;
        const distance = onHandle ? handleDistance : lineDistance;
        if (!best || distance < best.distance) {
          best = {
            featureId: feature.id,
            index,
            at: gate.at,
            distance,
            handle: onHandle,
          };
        }
      });
    });
    return best;
  }

  /** The gates of one area or fence line, with the swing area of each leaf. */
  drawFeatureGates(ctx, feature, showWidths = true) {
    const points = this.handlePoints(feature);
    const ring = feature.geometry_type !== 'line';
    const shift = this.featureMoveShift(feature) || [0, 0];
    const moved = shift[0] || shift[1]
      ? points.map(([lat, lng]) => [lat + shift[0], lng + shift[1]])
      : points;
    const drag = this.gateDrag;
    const picked = this.state.selectedGate;
    const selectedIndex = picked && Number(picked.featureId) === Number(feature.id)
      ? Number(picked.index) : -1;
    feature.gates.forEach((gate, index) => {
      const active = Boolean(drag && drag.featureId === feature.id && drag.index === index);
      const selected = index === selectedIndex;
      const at = active ? drag.at : gate.at;
      this.drawGate(ctx, moved, { ...gate, at }, 1, ring, showWidths || active || selected, selected, index);
    });
  }

  drawGate(ctx, points, gate, alpha = 1, ring = true, showWidth = true, selected = false, index = -1) {
    const shape = gateGeometry(points, gate, { ring });
    if (!shape) return;
    ctx.save();
    ctx.globalAlpha = alpha;
    const leaf = shape.leaf;
    const sector = leaf.sector.map((point) => this.toScreen(point));
    ctx.beginPath();
    sector.forEach((point, index) => (index ? ctx.lineTo(point.x, point.y) : ctx.moveTo(point.x, point.y)));
    ctx.closePath();
    ctx.fillStyle = this.palette.gateFill;
    ctx.fill();
    ctx.lineWidth = 1;
    ctx.strokeStyle = this.palette.gate;
    ctx.stroke();

    const arc = leaf.arc.map((point) => this.toScreen(point));
    ctx.beginPath();
    arc.forEach((point, index) => (index ? ctx.lineTo(point.x, point.y) : ctx.moveTo(point.x, point.y)));
    ctx.setLineDash([5, 4]);
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = this.palette.gate;
    ctx.stroke();
    ctx.setLineDash([]);

    const hinge = this.toScreen(leaf.hinge);
    const tip = this.toScreen(leaf.tip);
    ctx.beginPath();
    ctx.moveTo(hinge.x, hinge.y);
    ctx.lineTo(tip.x, tip.y);
    ctx.lineWidth = 3;
    ctx.strokeStyle = this.palette.gate;
    ctx.stroke();
    ctx.beginPath();
    ctx.arc(hinge.x, hinge.y, 2.5, 0, Math.PI * 2);
    ctx.fillStyle = this.palette.gate;
    ctx.fill();

    const [first, second] = shape.opening.map((point) => this.toScreen(point));
    ctx.beginPath();
    ctx.moveTo(first.x, first.y);
    ctx.lineTo(second.x, second.y);
    ctx.lineWidth = 5;
    ctx.strokeStyle = this.palette.gate;
    ctx.stroke();
    // A round handle in the middle of the opening is easy to see and grab.
    const handle = this.toScreen(shape.centre);
    if (selected) {
      ctx.beginPath();
      ctx.arc(handle.x, handle.y, GATE_HANDLE_RADIUS + 6, 0, Math.PI * 2);
      ctx.lineWidth = 2.5;
      ctx.strokeStyle = this.palette.accent;
      ctx.stroke();
    }
    ctx.beginPath();
    ctx.arc(handle.x, handle.y, GATE_HANDLE_RADIUS, 0, Math.PI * 2);
    ctx.fillStyle = this.palette.gate;
    ctx.fill();
    ctx.lineWidth = 2;
    ctx.strokeStyle = selected ? this.palette.accent : this.palette.vertexFill;
    ctx.stroke();
    ctx.beginPath();
    ctx.arc(handle.x, handle.y, 2.2, 0, Math.PI * 2);
    ctx.fillStyle = this.palette.vertexFill;
    ctx.fill();
    if (selected && index >= 0) this.drawGateSelectedTag(ctx, points, handle, index, ring, gate);
    if (showWidth) this.drawGateLabel(ctx, points, shape, gate);
    ctx.restore();
  }

  /** A small Gate N or gate name tag on the inside of the selected gate, clear of its width box. */
  drawGateSelectedTag(ctx, points, handle, index, ring = true, gate = null) {
    const rawName = String(gate?.name || '').trim();
    const text = rawName ? (rawName.length > 24 ? `${rawName.slice(0, 23)}…` : rawName) : `Gate ${index + 1}`;
    ctx.save();
    this.setFont(ctx, 700, 10.5);
    const width = ctx.measureText(text).width + 12;
    ctx.restore();
    const height = 16;
    let x = handle.x;
    let y = handle.y - GATE_HANDLE_RADIUS - height / 2 - 8;
    if (ring) {
      const centre = this.toScreen(polygonCentroid(points));
      const dx = handle.x - centre.x;
      const dy = handle.y - centre.y;
      const length = Math.hypot(dx, dy);
      if (length > 1) {
        x = handle.x - (dx / length) * 36;
        y = handle.y - (dy / length) * 36;
      }
    }
    const left = clamp(x - width / 2, 4, Math.max(4, this.size.w - width - 4));
    const top = clamp(y - height / 2, 4, Math.max(4, this.size.h - height - 4));
    const rect = { left, top, width, height };
    this.gateLabelRects.push(rect);
    this.drawLabelBox(ctx, rect, text, this.palette.accent, 2, 6);
  }

  /**
   * The width of a gate, in a small box beside the opening.
   * The box is left out when the opening is too small for it, or when it would
   * land on the box of another gate. The box waits for the name labels, so the
   * two never cover each other.
   */
  drawGateLabel(ctx, points, shape, gate) {
    const [first, second] = shape.opening.map((point) => this.toScreen(point));
    const mid = { x: (first.x + second.x) / 2, y: (first.y + second.y) / 2 };
    const centre = this.toScreen(polygonCentroid(points));
    let nx = mid.x - centre.x;
    let ny = mid.y - centre.y;
    const length = Math.hypot(nx, ny) || 1;
    nx /= length;
    ny /= length;

    const gateName = String(gate.name || '').trim();
    const text = gateName ? `${gateName.slice(0, 18)} · ${gateLabel(gate.width)}` : gateLabel(gate.width);
    ctx.save();
    this.setFont(ctx, 600, 10.5);
    const textWidth = ctx.measureText(text).width;
    ctx.restore();
    const width = textWidth + 10;
    const height = 15;
    if (Math.hypot(second.x - first.x, second.y - first.y) < 14) return;
    const x = mid.x + nx * 15;
    const y = mid.y + ny * 15;
    const rect = { left: x - width / 2, top: y - height / 2, width, height };
    if (this.gateLabelRects.some((other) => this.rectsOverlap(rect, other, 3))) return;
    this.gateLabelRects.push(rect);
    this.gateLabelJobs.push({ x, y, text, rect });
  }

  /** Draw the gate width boxes that stay clear of the name labels. */
  flushGateLabels(ctx) {
    if (!this.gateLabelJobs.length) return;
    const jobs = this.gateLabelJobs;
    this.gateLabelJobs = [];
    for (const job of jobs) {
      if (this.placedLabelRects.some((other) => this.rectsOverlap(job.rect, other, 4))
        || this.sectionLabelRects.some((other) => this.rectsOverlap(job.rect, other, 4))) continue;
      this.drawLabelBox(ctx, job.rect, job.text, this.palette.gate);
    }
  }

  /** Show the next gate on the boundary, or fence line, nearest the pointer. */
  drawGatePreview(ctx) {
    if (!this.gatePreview || this.state.selectedFeatureId === null) return;
    const feature = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
    if (!feature) return;
    const ring = feature.geometry_type !== 'line';
    const points = this.liveGeometry || feature.points;
    const at = this.pointer ? perimeterFractionNear(points, this.pointer, ring) : 0;
    this.drawGate(ctx, points, { ...this.gatePreview, at }, 0.75, ring);
  }

  /** Stable random seed for the foliage of a tree or shrub. */
  treeFoliageSeed(feature, seed = '') {
    if (seed !== '' && seed !== null && seed !== undefined) return hashSeed(`tree:${seed}`);
    const id = Number(feature?.id);
    const key = Number.isFinite(id) && id !== 0 ? `id:${id}` : `name:${feature?.name || 'preview'}`;
    return hashSeed(`tree:${key}`);
  }

  /** Draw a tree or shrub canopy as layered, seeded foliage inside its area. */
  drawTreeCanopy(ctx, feature, screenPoints, selected, options = {}) {
    if (!screenPoints.length) return;
    let centreX = 0;
    let centreY = 0;
    for (const point of screenPoints) {
      centreX += point.x;
      centreY += point.y;
    }
    centreX /= screenPoints.length;
    centreY /= screenPoints.length;
    let radius = 0;
    for (const point of screenPoints) {
      radius += Math.hypot(point.x - centreX, point.y - centreY);
    }
    radius /= screenPoints.length;
    if (!Number.isFinite(radius) || radius < 1) return;

    const base = parseColor(options.color || feature?.color || TREE_FOLIAGE_COLOR);
    const dark = shadeRgb(base, -0.42);
    const light = shadeRgb(base, 0.24);
    const bright = shadeRgb(base, 0.48);
    const random = seededUnit(this.treeFoliageSeed(feature, options.seed));
    const preview = Boolean(options.preview);
    const clusters = [];

    // A ring of overlapping leaf clumps gives an organic, scalloped canopy edge.
    const outerCount = 11;
    for (let index = 0; index < outerCount; index += 1) {
      const angle = (index / outerCount) * Math.PI * 2 + (random() - 0.5) * 0.34;
      const distance = radius * (0.5 + random() * 0.09);
      const size = radius * (0.31 + random() * 0.09);
      clusters.push({
        x: centreX + Math.cos(angle) * distance,
        y: centreY + Math.sin(angle) * distance,
        r: Math.min(size, Math.max(1.2, radius - distance)),
      });
    }
    // Centre clumps fill the middle of the crown.
    for (let index = 0; index < 5; index += 1) {
      const angle = random() * Math.PI * 2;
      const distance = random() * radius * 0.28;
      clusters.push({
        x: centreX + Math.cos(angle) * distance,
        y: centreY + Math.sin(angle) * distance,
        r: radius * (0.34 + random() * 0.16),
      });
    }

    ctx.save();
    ctx.globalAlpha = preview ? 0.72 : 1;
    ctx.beginPath();
    ctx.ellipse(centreX + radius * 0.04, centreY + radius * 0.09, radius * 0.9, radius * 0.84, 0, 0, Math.PI * 2);
    ctx.fillStyle = rgbaRgb(dark, preview ? 0.2 : 0.28);
    ctx.fill();

    // Draw a dark silhouette first so the crown keeps an edge over the map.
    for (const cluster of clusters) {
      ctx.beginPath();
      ctx.arc(cluster.x, cluster.y, cluster.r, 0, Math.PI * 2);
      ctx.fillStyle = rgbaRgb(dark, preview ? 0.36 : 0.9);
      ctx.fill();
    }
    for (const cluster of clusters) {
      ctx.beginPath();
      ctx.arc(cluster.x, cluster.y, Math.max(0.5, cluster.r - Math.max(1.1, radius * 0.025)), 0, Math.PI * 2);
      ctx.fillStyle = rgbaRgb(base, preview ? 0.44 : 0.78);
      ctx.fill();
    }

    // Lighter inner clumps give the crown depth.
    for (let index = 0; index < 6; index += 1) {
      const angle = random() * Math.PI * 2;
      const distance = random() * radius * 0.42;
      const size = radius * (0.2 + random() * 0.16);
      ctx.beginPath();
      ctx.arc(centreX + Math.cos(angle) * distance, centreY + Math.sin(angle) * distance, size, 0, Math.PI * 2);
      ctx.fillStyle = rgbaRgb(light, preview ? 0.28 : 0.42);
      ctx.fill();
    }

    // Small leaf flecks give each tree its own random foliage.
    const flecks = Math.max(8, Math.round(radius * 0.35));
    for (let index = 0; index < flecks; index += 1) {
      const angle = random() * Math.PI * 2;
      const distance = Math.sqrt(random()) * radius * 0.72;
      const size = Math.max(1.2, radius * (0.045 + random() * 0.035));
      ctx.save();
      ctx.translate(centreX + Math.cos(angle) * distance, centreY + Math.sin(angle) * distance);
      ctx.rotate(random() * Math.PI);
      ctx.beginPath();
      ctx.ellipse(0, 0, size * 1.8, size * 0.75, 0, 0, Math.PI * 2);
      ctx.fillStyle = rgbaRgb(index % 3 === 0 ? bright : light, preview ? 0.38 : 0.56);
      ctx.fill();
      ctx.restore();
    }

    if (selected) {
      ctx.beginPath();
      ctx.arc(centreX, centreY, radius + Math.max(3, radius * 0.06), 0, Math.PI * 2);
      ctx.strokeStyle = this.palette.halo;
      ctx.lineWidth = 7;
      ctx.stroke();
      ctx.strokeStyle = this.palette.accent;
      ctx.lineWidth = 2.5;
      ctx.stroke();
    }
    ctx.restore();
  }


  /** Screen rectangle, size and angle of one equipment map icon. */
  equipmentScreen(item) {
    if (!item || item.lat === null || item.lng === null || item.lat === undefined || item.lng === undefined) return null;
    if (!Number.isFinite(Number(item.lat)) || !Number.isFinite(Number(item.lng))) return null;
    const p = this.toScreen([Number(item.lat), Number(item.lng)]);
    const mpp = Math.max(this.metresPerPixel(), 0.01);
    let w = Math.max(0.5, Number(item.width_m) || 6) / mpp;
    let h = Math.max(0.5, Number(item.height_m) || 3) / mpp;
    w = Math.max(w, 26);
    h = Math.max(h, 18);
    const shrink = Math.min(1, 190 / Math.max(w, h));
    w *= shrink; h *= shrink;
    return { x: p.x, y: p.y, w, h, angle: ((Number(item.rotation_deg) || 0) * Math.PI) / 180 };
  }

  /** The equipment icon under a screen point. Touch screens get a larger hit area. */
  equipmentAtScreen(x, y, touch = false) {
    const padding = touch ? 18 : 5;
    const rows = Array.isArray(this.state.equipment) ? this.state.equipment : [];
    for (let index = rows.length - 1; index >= 0; index -= 1) {
      const item = rows[index];
      const box = this.equipmentScreen(item);
      if (!box) continue;
      const dx = x - box.x;
      const dy = y - box.y;
      const cos = Math.cos(-box.angle);
      const sin = Math.sin(-box.angle);
      const lx = dx * cos - dy * sin;
      const ly = dx * sin + dy * cos;
      if (Math.abs(lx) <= box.w / 2 + padding && Math.abs(ly) <= box.h / 2 + padding) return item;
    }
    return null;
  }

  /** The rotate handle on the side of a selected equipment icon. */
  equipmentRotateHandle(item) {
    const box = this.equipmentScreen(item);
    if (!box) return null;
    const distance = box.w / 2 + 22;
    return {
      x: box.x + Math.cos(box.angle) * distance,
      y: box.y + Math.sin(box.angle) * distance,
      box,
    };
  }

  /** The rotate handle under a screen point, for the selected equipment. */
  equipmentRotateAt(x, y, touch = false) {
    if (!this.state.equipmentEditable) return null;
    const id = Number(this.state.selectedEquipmentId) || 0;
    if (!id) return null;
    const item = (Array.isArray(this.state.equipment) ? this.state.equipment : [])
      .find((row) => Number(row.id) === id);
    if (!item) return null;
    const handle = this.equipmentRotateHandle(item);
    if (!handle) return null;
    if (Math.hypot(handle.x - x, handle.y - y) > (touch ? 34 : 18)) return null;
    return { ...handle, item };
  }

  drawEquipment(ctx) {
    const rows = Array.isArray(this.state.equipment) ? this.state.equipment : [];
    if (!rows.length) return;
    for (const item of rows) {
      const source = this.liveEquipment && Number(this.liveEquipment.id) === Number(item.id) ? { ...item, ...this.liveEquipment } : item;
      const box = this.equipmentScreen(source);
      if (!box) continue;
      if (box.x < -220 || box.y < -220 || box.x > this.size.w + 220 || box.y > this.size.h + 220) continue;
      const selected = Number(item.id) === Number(this.state.selectedEquipmentId);
      const color = EQUIPMENT_COLORS[item.equipment_type] || EQUIPMENT_COLORS.other;
      ctx.save();
      ctx.translate(box.x, box.y);
      if (selected) {
        ctx.save();
        ctx.rotate(box.angle);
        ctx.strokeStyle = this.palette.halo || 'rgba(255,255,255,.9)';
        ctx.lineWidth = 6;
        roundRect(ctx, -box.w / 2 - 3, -box.h / 2 - 3, box.w + 6, box.h + 6, Math.min(box.w, box.h) * 0.16);
        ctx.stroke();
        ctx.strokeStyle = this.palette.accent || '#2563eb';
        ctx.lineWidth = 2.5;
        roundRect(ctx, -box.w / 2 - 3, -box.h / 2 - 3, box.w + 6, box.h + 6, Math.min(box.w, box.h) * 0.16);
        ctx.stroke();
        ctx.restore();
      }
      ctx.save();
      ctx.rotate(box.angle);
      ctx.shadowColor = 'rgba(0, 0, 0, 0.35)';
      ctx.shadowBlur = 4;
      ctx.shadowOffsetY = 1;
      drawEquipmentIcon(ctx, source.equipment_type, box.w, box.h, color);
      ctx.restore();
      ctx.restore();
      if (selected) {
        const label = source.name || 'Equipment';
        ctx.font = `600 ${Math.round(12 * this.fontScale)}px ${FONT}`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        const tw = ctx.measureText(label).width;
        const bw = Math.max(44, tw + 14);
        const bh = Math.max(20, Math.round(20 * this.fontScale));
        const bx = clamp(box.x - bw / 2, 4, Math.max(4, this.size.w - bw - 4));
        const by = clamp(box.y - box.h / 2 - bh - 8, 4, Math.max(4, this.size.h - bh - 4));
        ctx.fillStyle = 'rgba(17, 24, 39, 0.9)';
        ctx.fillRect(bx, by, bw, bh);
        ctx.strokeStyle = 'rgba(255, 255, 255, 0.55)';
        ctx.lineWidth = 1;
        ctx.strokeRect(bx + 0.5, by + 0.5, bw - 1, bh - 1);
        ctx.fillStyle = '#ffffff';
        ctx.fillText(label, bx + bw / 2, by + bh / 2);
      }
      if (selected && this.state.equipmentEditable) {
        const handle = this.equipmentRotateHandle(source);
        if (handle) {
          const edgeX = box.x + Math.cos(box.angle) * (box.w / 2);
          const edgeY = box.y + Math.sin(box.angle) * (box.h / 2);
          ctx.strokeStyle = this.palette.accent || '#2563eb';
          ctx.lineWidth = 2;
          ctx.beginPath();
          ctx.moveTo(edgeX, edgeY);
          ctx.lineTo(handle.x, handle.y);
          ctx.stroke();
          ctx.beginPath();
          ctx.arc(handle.x, handle.y, 7, 0, Math.PI * 2);
          ctx.fillStyle = this.palette.accent || '#2563eb';
          ctx.fill();
          ctx.lineWidth = 2;
          ctx.strokeStyle = this.palette.halo || '#ffffff';
          ctx.stroke();
          ctx.beginPath();
          ctx.arc(handle.x, handle.y, 2.2, 0, Math.PI * 2);
          ctx.fillStyle = '#ffffff';
          ctx.fill();
        }
      }
    }
  }

  /** Draw sensor markers at their own position, or at the centre of their linked area. */
  drawSensors(ctx) {
    const rows = Array.isArray(this.state.sensors) ? this.state.sensors : [];
    if (!rows.length) return;
    for (const sensor of rows) {
      let lat = Number(sensor.lat);
      let lng = Number(sensor.lng);
      if (sensor.lat === null || sensor.lat === undefined || sensor.lng === null || sensor.lng === undefined
        || !Number.isFinite(lat) || !Number.isFinite(lng)) {
        const feature = (this.state.features || []).find((item) => Number(item.id) === Number(sensor.feature_id));
        if (!feature || !Array.isArray(feature.points) || !feature.points.length) continue;
        const centre = feature.geometry_type === 'line' ? lineMidpoint(feature.points) : polygonCentroid(feature.points);
        lat = Number(centre[0]);
        lng = Number(centre[1]);
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
      }
      const point = this.toScreen([lat, lng]);
      if (point.x < -30 || point.y < -30 || point.x > this.size.w + 30 || point.y > this.size.h + 30) continue;
      const open = Number(sensor.open_alerts) > 0;
      const health = String(sensor.health_status || 'ok');
      const inactive = String(sensor.status || 'active') !== 'active';
      const color = open || health === 'stale' ? '#dc2626' : health === 'warning' ? '#d97706' : inactive ? '#64748b' : '#2563eb';
      ctx.save();
      ctx.beginPath();
      ctx.arc(point.x, point.y, 9, 0, Math.PI * 2);
      ctx.fillStyle = this.palette.halo || 'rgba(255,255,255,.92)';
      ctx.fill();
      ctx.beginPath();
      ctx.arc(point.x, point.y, 6.5, 0, Math.PI * 2);
      ctx.fillStyle = color;
      ctx.fill();
      ctx.strokeStyle = 'rgba(17, 24, 39, 0.75)';
      ctx.lineWidth = 1.2;
      ctx.stroke();
      ctx.fillStyle = '#ffffff';
      ctx.font = `700 8px ${FONT}`;
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText('S', point.x, point.y + 0.5);
      if (open || health !== 'ok' || inactive) {
        const label = sensor.name || sensor.device_id || 'Sensor';
        ctx.font = `600 ${Math.round(11 * this.fontScale)}px ${FONT}`;
        const tw = ctx.measureText(label).width;
        const bw = Math.max(40, tw + 12);
        const bh = Math.max(18, Math.round(18 * this.fontScale));
        const bx = clamp(point.x - bw / 2, 4, Math.max(4, this.size.w - bw - 4));
        const by = clamp(point.y - 24, 4, Math.max(4, this.size.h - bh - 4));
        ctx.fillStyle = 'rgba(17, 24, 39, 0.9)';
        ctx.fillRect(bx, by, bw, bh);
        ctx.fillStyle = '#ffffff';
        ctx.fillText(label, bx + bw / 2, by + bh / 2);
      }
      ctx.restore();
    }
  }

  /** Draw cross-hatched monitoring sections inside areas, graded from mild to severe. */
  drawAreaSections(ctx) {
    const sections = Array.isArray(this.state.areaSections) ? this.state.areaSections : [];
    if (!sections.length) return;
    const labels = [];
    for (const section of sections) {
      const geometry = this.sectionDisplayGeometry(section);
      const sectionPoints = sectionPointsFor(geometry);
      if (sectionPoints.length < 3) continue;
      const selected = Number(section.id) === Number(this.state.selectedSectionId);
      const points = sectionPoints.map((point) => this.toScreen(point));
      const xs = points.map((point) => point.x);
      const ys = points.map((point) => point.y);
      const minX = Math.min(...xs);
      const maxX = Math.max(...xs);
      const minY = Math.min(...ys);
      const maxY = Math.max(...ys);
      if (maxX < -40 || maxY < -40 || minX > this.size.w + 40 || minY > this.size.h + 40) continue;
      const color = SECTION_COLORS[Math.max(0, Math.min(4, (Number(section.severity) || 3) - 1))];
      const trace = () => {
        ctx.beginPath();
        points.forEach((point, index) => {
          if (index === 0) ctx.moveTo(point.x, point.y);
          else ctx.lineTo(point.x, point.y);
        });
        ctx.closePath();
      };
      ctx.save();
      trace();
      ctx.globalAlpha = 0.34;
      ctx.fillStyle = color;
      ctx.fill();
      ctx.globalAlpha = 1;
      ctx.clip();
      const width = maxX - minX;
      const height = maxY - minY;
      const spacing = 9;
      ctx.strokeStyle = 'rgba(0, 0, 0, 0.5)';
      ctx.lineWidth = 1.1;
      ctx.beginPath();
      for (let offset = -height; offset <= width + height + spacing; offset += spacing) {
        ctx.moveTo(minX + offset, minY);
        ctx.lineTo(minX + offset - height, maxY);
        ctx.moveTo(minX + offset, maxY);
        ctx.lineTo(minX + offset - height, minY);
      }
      ctx.stroke();
      ctx.restore();
      trace();
      ctx.lineJoin = 'round';
      if (selected) {
        ctx.strokeStyle = this.palette.halo;
        ctx.lineWidth = 6;
        ctx.stroke();
        trace();
        ctx.strokeStyle = this.palette.accent;
        ctx.lineWidth = 3;
        ctx.stroke();
      } else {
        ctx.strokeStyle = color;
        ctx.lineWidth = 2;
        ctx.stroke();
      }
      const labelMode = this.state.sectionLabelMode || 'all';
      const showLabel = labelMode === 'all'
        || (labelMode === 'selected' && selected)
        || (labelMode === 'auto' && (selected || (width >= 42 && height >= 24)));
      if (!showLabel) continue;
      const centre = polygonCentroid(sectionPoints);
      const screen = this.toScreen(centre);
      labels.push({
        label: `${geometry.name || SECTION_TYPE_LABELS[geometry.section_type] || 'Section'} · ${Number(geometry.severity) || 3}/5`,
        screen, minX, minY, maxY, width, height, selected,
      });
    }

    // Draw all labels last so a small section gets a readable callout on top of the map.
    const occupied = [];
    const overlaps = (x, y, w, h) => occupied.some((rect) => x < rect.x + rect.w + 4 && x + w + 4 > rect.x
      && y < rect.y + rect.h + 4 && y + h + 4 > rect.y);
    for (const item of labels) {
      ctx.save();
      this.setFont(ctx, 600, 11.5);
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      const textWidth = ctx.measureText(item.label).width;
      const boxWidth = Math.max(40, textWidth + 14);
      const boxHeight = Math.max(20, Math.round(20 * this.fontScale));
      const fitsInside = boxWidth <= item.width - 6 && boxHeight <= item.height - 6;
      let boxX = item.screen.x - boxWidth / 2;
      let boxY = item.screen.y - boxHeight / 2;
      let leader = null;
      if (!fitsInside) {
        // A small section gets a full-width label outside it, clear of its handles.
        const gapAbove = item.selected ? ROTATE_HANDLE_GAP + ROTATE_HANDLE_RADIUS + 6 : 8;
        const gapBelow = item.selected ? ROTATE_HANDLE_RADIUS + 8 : 8;
        const maxX = Math.max(4, this.size.w - boxWidth - 4);
        const maxY = Math.max(4, this.size.h - boxHeight - 4);
        const baseX = clamp(item.screen.x - boxWidth / 2, 4, maxX);
        const above = item.minY - gapAbove - boxHeight;
        const below = item.maxY + gapBelow;
        const candidates = [];
        const addSpot = (y) => {
          if (y >= 4 && y <= maxY) candidates.push({ x: baseX, y });
        };
        addSpot(above);
        addSpot(below);
        for (let step = 1; step <= 4; step += 1) {
          const shift = step * (boxHeight + 4);
          addSpot(above - shift);
          addSpot(below + shift);
        }
        const spot = candidates.find((candidate) => !overlaps(candidate.x, candidate.y, boxWidth, boxHeight))
          || candidates[0] || { x: baseX, y: clamp(below <= maxY ? below : above, 4, maxY) };
        boxX = spot.x;
        boxY = spot.y;
        leader = {
          x: clamp(item.screen.x, boxX + 8, boxX + boxWidth - 8),
          y: item.screen.y < boxY ? boxY : boxY + boxHeight,
        };
      }
      occupied.push({ x: boxX, y: boxY, w: boxWidth, h: boxHeight });
      if (leader) {
        ctx.beginPath();
        ctx.moveTo(item.screen.x, item.screen.y);
        ctx.lineTo(leader.x, leader.y);
        ctx.lineWidth = 3.5;
        ctx.strokeStyle = 'rgba(17, 24, 39, 0.75)';
        ctx.stroke();
        ctx.lineWidth = 1.2;
        ctx.strokeStyle = '#ffffff';
        ctx.stroke();
      }
      ctx.fillStyle = 'rgba(17, 24, 39, 0.9)';
      ctx.fillRect(boxX, boxY, boxWidth, boxHeight);
      ctx.strokeStyle = 'rgba(255, 255, 255, 0.55)';
      ctx.lineWidth = 1;
      ctx.strokeRect(boxX + 0.5, boxY + 0.5, boxWidth - 1, boxHeight - 1);
      ctx.fillStyle = '#ffffff';
      ctx.fillText(item.label, boxX + boxWidth / 2, boxY + boxHeight / 2);
      ctx.restore();
    }
    this.sectionLabelRects = occupied.map((rect) => ({
      left: rect.x, top: rect.y, width: rect.w, height: rect.h,
    }));
  }

  /** Small pH markers for soil lab tests with a map point or linked section. */
  drawSoilTests(ctx) {
    const tests = Array.isArray(this.state.soilTests) ? this.state.soilTests : [];
    if (!tests.length) return;
    const sections = Array.isArray(this.state.areaSections) ? this.state.areaSections : [];
    ctx.save();
    for (const test of tests) {
      const hasPoint = test.lat !== null && test.lat !== undefined && test.lat !== ''
        && test.lng !== null && test.lng !== undefined && test.lng !== '';
      let lat = hasPoint ? Number(test.lat) : NaN;
      let lng = hasPoint ? Number(test.lng) : NaN;
      if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
        const section = sections.find((row) => Number(row.id) === Number(test.section_id));
        if (!section) continue;
        lat = Number(section.lat);
        lng = Number(section.lng);
      }
      if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
      const point = this.toScreen([lat, lng]);
      if (point.x < -30 || point.y < -30 || point.x > this.size.w + 30 || point.y > this.size.h + 30) continue;
      const depths = Array.isArray(test.depths) ? test.depths : [];
      const depth = depths.find((row) => row.ph !== null && row.ph !== undefined);
      const ph = depth ? Number(depth.ph) : null;
      const color = ph === null ? '#2f6f8f' : ph < 5.5 ? '#c0392b' : ph < 6.5 ? '#d68910' : '#2e7d32';
      const label = ph === null ? 'Soil test' : `pH ${ph}`;
      ctx.beginPath();
      ctx.arc(point.x, point.y, 6, 0, Math.PI * 2);
      ctx.fillStyle = color;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = '#ffffff';
      ctx.stroke();
      this.setFont(ctx, 600, 9.5);
      const textWidth = ctx.measureText(label).width;
      const boxX = clamp(point.x - (textWidth + 10) / 2, 4, Math.max(4, this.size.w - textWidth - 14));
      const boxY = clamp(point.y - 26, 4, Math.max(4, this.size.h - 18));
      ctx.fillStyle = 'rgba(17, 24, 39, 0.82)';
      ctx.fillRect(boxX, boxY, textWidth + 10, 16);
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(label, boxX + (textWidth + 10) / 2, boxY + 8);
    }
    ctx.restore();
  }

  /** A crosshair while the next map click places a monitoring section. */
  drawSectionPreview(ctx) {
    if (!this.state.sectionPlacing || !this.pointer) return;
    const point = this.toScreen(this.pointer);
    ctx.save();
    ctx.strokeStyle = this.palette.halo;
    ctx.lineWidth = 5;
    ctx.beginPath();
    ctx.arc(point.x, point.y, 9, 0, Math.PI * 2);
    ctx.stroke();
    ctx.strokeStyle = this.palette.accent;
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.arc(point.x, point.y, 9, 0, Math.PI * 2);
    ctx.moveTo(point.x - 14, point.y);
    ctx.lineTo(point.x + 14, point.y);
    ctx.moveTo(point.x, point.y - 14);
    ctx.lineTo(point.x, point.y + 14);
    ctx.stroke();
    ctx.restore();
  }

  drawPolygon(ctx, feature, screenPoints, selected) {
    if (isTreeFeature(feature)) {
      this.drawTreeCanopy(ctx, feature, screenPoints, selected);
      return;
    }
    ctx.beginPath();
    screenPoints.forEach((point, index) => {
      if (index === 0) ctx.moveTo(point.x, point.y);
      else ctx.lineTo(point.x, point.y);
    });
    ctx.closePath();

    const alpha =
      feature.category === 'building' ? 0.55 : feature.category === 'road' ? 0.45 : feature.category === 'garden' ? 0.38 : 0.24;
    ctx.globalAlpha = alpha;
    ctx.fillStyle = feature.color;
    ctx.fill();
    ctx.globalAlpha = 1;
    if (this.state.patterns) {
      this.drawPolygonPattern(ctx, feature, screenPoints);
      ctx.beginPath();
      screenPoints.forEach((point, index) => {
        if (index === 0) ctx.moveTo(point.x, point.y);
        else ctx.lineTo(point.x, point.y);
      });
      ctx.closePath();
    }

    ctx.lineJoin = 'round';
    if (selected) {
      ctx.strokeStyle = this.palette.halo;
      ctx.lineWidth = 7;
      ctx.stroke();
      ctx.strokeStyle = this.palette.accent;
      ctx.lineWidth = 3;
      ctx.stroke();
    } else {
      ctx.strokeStyle = feature.color;
      ctx.lineWidth = feature.category === 'building' ? 2.5 : 2;
      ctx.stroke();
    }
  }

  /** The length of each edge, in the chosen distance unit, clear of the name labels. */
  drawEdgeLengths(ctx, screenPoints, avoid = []) {
    ctx.save();
    this.setFont(ctx, 600, 10.5);
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    const taken = avoid.map((rect) => ({ ...rect }));
    const height = 16;
    const centre = {
      x: screenPoints.reduce((sum, point) => sum + point.x, 0) / screenPoints.length,
      y: screenPoints.reduce((sum, point) => sum + point.y, 0) / screenPoints.length,
    };

    for (let index = 0; index < screenPoints.length; index += 1) {
      const a = screenPoints[index];
      const b = screenPoints[(index + 1) % screenPoints.length];
      if (Math.hypot(b.x - a.x, b.y - a.y) < 34) continue;
      const metres = polylineLengthM([this.latLngAt(a.x, a.y), this.latLngAt(b.x, b.y)]);
      const text = formatLength(metres);
      const width = ctx.measureText(text).width + 12;
      const mid = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
      const out = { x: -(b.y - a.y), y: b.x - a.x };
      const outLength = Math.hypot(out.x, out.y) || 1;
      const away = (mid.x - centre.x) * out.x + (mid.y - centre.y) * out.y < 0 ? -1 : 1;

      // The middle of the edge first, then nearer a corner, then just outside the bed.
      const spots = [
        mid,
        { x: a.x + (b.x - a.x) * 0.3, y: a.y + (b.y - a.y) * 0.3 },
        { x: a.x + (b.x - a.x) * 0.7, y: a.y + (b.y - a.y) * 0.7 },
        { x: mid.x + (out.x / outLength) * away * 20, y: mid.y + (out.y / outLength) * away * 20 },
      ];

      let spot = null;
      for (const candidate of spots) {
        const rect = { left: candidate.x - width / 2, top: candidate.y - height / 2, width, height };
        const clear = taken.every(
          (other) => rect.left > other.left + other.width + 4
            || rect.left + rect.width + 4 < other.left
            || rect.top > other.top + other.height + 4
            || rect.top + rect.height + 4 < other.top,
        );
        if (clear) {
          spot = { ...candidate, rect };
          break;
        }
      }
      if (!spot) continue;

      taken.push(spot.rect);
      this.drawLabelBox(ctx, spot.rect, text);
    }
    ctx.restore();
  }

  /** Draw a cheap hatch or dot pattern clipped to one polygon. */
  drawPolygonPattern(ctx, feature, screenPoints) {
    if (screenPoints.length < 3) return;
    const category = feature.category || 'pasture';
    if (category === 'road') return;
    let minX = Infinity;
    let minY = Infinity;
    let maxX = -Infinity;
    let maxY = -Infinity;
    for (const point of screenPoints) {
      minX = Math.min(minX, point.x);
      minY = Math.min(minY, point.y);
      maxX = Math.max(maxX, point.x);
      maxY = Math.max(maxY, point.y);
    }
    if (maxX - minX < 4 || maxY - minY < 4) return;
    const width = maxX - minX;
    const height = maxY - minY;
    const step = category === 'garden' ? 8 : category === 'irrigator' ? 10 : 11;
    ctx.save();
    ctx.beginPath();
    screenPoints.forEach((point, index) => {
      if (index === 0) ctx.moveTo(point.x, point.y);
      else ctx.lineTo(point.x, point.y);
    });
    ctx.closePath();
    ctx.clip();
    ctx.strokeStyle = this.patternStroke();
    ctx.fillStyle = this.patternStroke();
    ctx.lineWidth = 1;
    ctx.setLineDash([]);

    if (category === 'irrigator') {
      for (let y = minY + step / 2; y <= maxY; y += step) {
        for (let x = minX + step / 2; x <= maxX; x += step) {
          ctx.beginPath();
          ctx.arc(x, y, 1.4, 0, Math.PI * 2);
          ctx.fill();
        }
      }
      ctx.restore();
      return;
    }

    const lineAt = (angle, spacing, dash = null) => {
      ctx.setLineDash(dash || []);
      ctx.beginPath();
      if (angle === 'v') {
        for (let x = minX; x <= maxX + spacing; x += spacing) {
          ctx.moveTo(x + 0.5, minY);
          ctx.lineTo(x + 0.5, maxY);
        }
      } else if (angle === 'h') {
        for (let y = minY; y <= maxY + spacing; y += spacing) {
          ctx.moveTo(minX, y + 0.5);
          ctx.lineTo(maxX, y + 0.5);
        }
      } else {
        const slant = angle === 'd1' ? 1 : -1;
        const span = width + height;
        for (let offset = -height; offset <= span + spacing; offset += spacing) {
          ctx.moveTo(minX + offset, slant > 0 ? maxY : minY);
          ctx.lineTo(minX + offset + slant * height, slant > 0 ? minY : maxY);
        }
      }
      ctx.stroke();
    };

    if (category === 'crop') {
      lineAt('d1', 12);
      lineAt('d2', 12);
    } else if (category === 'garden') {
      lineAt('v', 8);
    } else if (category === 'building' || category === 'structure') {
      lineAt('v', category === 'structure' ? 9 : 10);
      lineAt('h', category === 'structure' ? 9 : 10);
    } else if (category === 'water') {
      lineAt('h', 9, [5, 4]);
    } else if (category === 'other') {
      lineAt('v', 12, [5, 5]);
    } else if (category === 'fence') {
      lineAt('d2', 13);
    } else {
      lineAt('d1', 11);
    }
    ctx.restore();
  }

  drawFence(ctx, feature, screenPoints, selected) {
    ctx.save();
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    const paint = (colour, width) => {
      ctx.beginPath();
      screenPoints.forEach((point, index) => {
        if (index === 0) ctx.moveTo(point.x, point.y);
        else ctx.lineTo(point.x, point.y);
      });
      ctx.strokeStyle = colour;
      ctx.lineWidth = width;
      ctx.setLineDash(fenceDash(feature.fence_type));
      ctx.stroke();
    };

    paint(this.palette.halo, selected ? 9 : 7);
    if (selected) {
      paint(this.palette.accent, 5);
    } else {
      paint(feature.color, 3.5);
    }
    if (this.state.patterns) {
      ctx.strokeStyle = this.patternStroke();
      ctx.lineWidth = 1.2;
      ctx.setLineDash([1.5, 6]);
      ctx.stroke();
    }
    ctx.setLineDash([]);

    if (feature.category === 'building' || feature.category === 'road') {
      // no special handling; kept for future-focused styles
    }
    ctx.restore();
  }

  polylineScreenLength(points) {
    let total = 0;
    for (let i = 1; i < points.length; i += 1) {
      total += Math.hypot(points[i].x - points[i - 1].x, points[i].y - points[i - 1].y);
    }
    return total;
  }

  lineScreenMidpoint(points) {
    if (!points.length) return { x: 0, y: 0 };
    if (points.length === 1) return points[0];
    const mid = (points.length - 1) / 2;
    const low = Math.floor(mid);
    const high = Math.ceil(mid);
    if (low === high) return points[low];
    const t = mid - low;
    return {
      x: points[low].x + (points[high].x - points[low].x) * t,
      y: points[low].y + (points[high].y - points[low].y) * t,
    };
  }

  /** The plants in a garden or crop bed, with their images. */
  bedPlantList(item) {
    if (!item || !['garden', 'crop'].includes(item.category)) return [];
    const list = this.state.bedPlants?.[item.id];
    return Array.isArray(list) ? list.filter((plant) => plant && plant.name) : [];
  }

  /** The plants a bed label shows, in order. */
  bedLabelPlants(item) {
    return this.bedPlantList(item).slice(0, LABEL_PLANT_MAX);
  }

  mapDetail(feature, full = false) {
    if (!feature.geometry_type) return feature.species || 'Animal';
    if (feature.geometry_type === 'line') {
      return `${feature.fence_type || 'Fence'} · ${formatLength(feature.length_m)}`;
    }
    const fence = feature.fence_type ? ` · ${feature.fence_type}` : '';
    const plants = this.bedPlantList(feature);
    if (plants.length) {
      const shown = full ? plants : plants.slice(0, LABEL_PLANT_MAX);
      const names = shown
        .map((plant) => (plant.count > 0 ? `${plant.name} ×${plant.count}` : plant.name))
        .join(', ');
      const more = !full && plants.length > LABEL_PLANT_MAX ? ` +${plants.length - LABEL_PLANT_MAX}` : '';
      return `${names}${more} · ${formatAreaAuto(feature.area_sqm)}${fence}`;
    }
    if (feature.category === 'crop' || feature.category === 'garden') {
      return `${feature.crop_type || categoryLabel(feature.category)} · ${formatAreaAuto(feature.area_sqm)}${fence}`;
    }
    return `${categoryLabel(feature.category)} · ${formatAreaAuto(feature.area_sqm)}${fence}`;
  }

  measureFeatureLabel(ctx, name, detail, hasPhoto = false, plantCount = 0, hasAction = false) {
    const plants = Math.max(0, Math.min(LABEL_PLANT_MAX, Number(plantCount) || 0));
    const thumbs = plants || (hasPhoto ? 1 : 0);
    const size = plants ? LABEL_PLANT_PHOTO : LABEL_PHOTO;
    const gap = plants ? LABEL_PLANT_GAP : LABEL_PHOTO_GAP;
    const strip = thumbs ? thumbs * size + (thumbs - 1) * gap : 0;
    const key = `${name}|${detail}|${plants}:${hasPhoto ? 1 : 0}:${hasAction ? 1 : 0}`;
    const cached = this.labelMeasureCache.get(key);
    if (cached) return cached;
    ctx.save();
    this.setFont(ctx, 600, 12);
    const nameWidth = ctx.measureText(name).width;
    let detailWidth = 0;
    if (detail) {
      this.setFont(ctx, 500, 10.5);
      detailWidth = ctx.measureText(detail).width;
    }
    ctx.restore();
    const extra = thumbs ? LABEL_PHOTO_PAD + strip + LABEL_PHOTO_GAP : 0;
    const base = detail ? 36 : 22;
    const height = thumbs ? Math.max(base, size + LABEL_PHOTO_PAD * 2) : base;
    const width = Math.max(nameWidth, detailWidth) + 18 + extra + (hasAction ? LABEL_ACTION_SPACE : 0);
    const metrics = { width, height };
    if (this.labelMeasureCache.size > 500) this.labelMeasureCache.clear();
    this.labelMeasureCache.set(key, metrics);
    return metrics;
  }

  /** The photos of one feature or animal, in order. */
  labelPhotos(kind, item) {
    const groups = this.state.itemPhotos;
    if (!groups || !item) return null;
    const list = groups[`${kind}:${item.id}`];
    return Array.isArray(list) && list.length ? list : null;
  }

  /** The first photo thumbnail of a label that is ready to draw. */
  photoImage(photo) {
    const src = typeof photo === 'string' ? photo : (photo?.thumb_url || photo?.data_url || photo?.src || '');
    if (!src) return null;
    let image = this.photoImages.get(src);
    if (!image) {
      image = new Image();
      image.decoding = 'async';
      image.onload = () => this.requestDraw();
      image.onerror = () => { image.__failed = true; };
      image.src = src;
      this.photoImages.set(src, image);
      if (this.photoImages.size > 120) this.photoImages.delete(this.photoImages.keys().next().value);
    }
    return image.complete && image.naturalWidth > 0 && !image.__failed ? image : null;
  }

  /** The small square spots of a row of thumbnails in a label box. */
  labelPhotoRects(box, count, size, gap) {
    const rects = [];
    const top = box.top + (box.height - size) / 2;
    for (let index = 0; index < count; index += 1) {
      rects.push({
        left: box.left + LABEL_PHOTO_PAD + index * (size + gap),
        top,
        width: size,
        height: size,
      });
    }
    return rects;
  }

  /** The part of a label box that holds its photo thumbnail. */
  labelPhotoRect(box) {
    return this.labelPhotoRects(box, 1, LABEL_PHOTO, LABEL_PHOTO_GAP)[0];
  }

  addLabelPhotoHit(kind, item, box) {
    this.labelHits.push({ kind, id: item.id, rect: this.labelPhotoRect(box) });
  }

  /** Keep the hover open on the plant images of a bed label. */
  addLabelPlantHits(kind, item, box, count) {
    const rects = this.labelPhotoRects(box, count, LABEL_PLANT_PHOTO, LABEL_PLANT_GAP);
    for (const rect of rects) this.labelHits.push({ kind, id: item.id, rect, plant: true });
  }

  /** The small button at the end of a bed label that opens its plantings. */
  labelActionRect(box) {
    return {
      left: box.left + box.width - LABEL_ACTION - 6,
      top: box.top + (box.height - LABEL_ACTION) / 2,
      width: LABEL_ACTION,
      height: LABEL_ACTION,
    };
  }

  addLabelActionHit(kind, item, box) {
    const rect = this.labelActionRect(box);
    // Keep the drawn 20px button, but use a 28px hit area for touch.
    const touch = { left: rect.left - 4, top: rect.top - 4, width: rect.width + 8, height: rect.height + 8 };
    this.labelHits.push({ kind, id: item.id, rect: touch, drawn: rect, action: 'plantings' });
  }

  /** The shown label photo under a screen point, if there is one. */
  labelPhotoAt(x, y) {
    for (let index = this.labelHits.length - 1; index >= 0; index -= 1) {
      const rect = this.labelHits[index].rect;
      if (x >= rect.left && x <= rect.left + rect.width
        && y >= rect.top && y <= rect.top + rect.height) return this.labelHits[index];
    }
    return null;
  }

  /** Open the photo gallery for the item of a clicked label thumbnail. */
  openLabelPhotoAt(x, y) {
    const hit = this.labelPhotoAt(x, y);
    if (!hit || hit.plant || hit.action) return false;
    const item = hit.kind === 'animal'
      ? this.state.animals.find((row) => row.id === hit.id)
      : this.state.features.find((row) => row.id === hit.id);
    const photos = item ? this.labelPhotos(hit.kind, item) : null;
    if (!photos) return false;
    this.cancelLongPress();
    this.cb.onOpenItemPhotos?.({ kind: hit.kind, id: hit.id, photos, trigger: this.canvas });
    return true;
  }

  /** Open the plantings panel for a clicked bed label button. */
  openBedPlantingsAt(x, y) {
    const hit = this.labelPhotoAt(x, y);
    const plantTap = Boolean(hit?.plant && this.state.bedPlantsEditable);
    if (!hit || (hit.action !== 'plantings' && !plantTap)) return false;
    const feature = this.state.features.find((row) => row.id === hit.id);
    if (!feature) return false;
    this.cancelLongPress();
    const box = this.canvas.getBoundingClientRect();
    this.cb.onOpenBedPlantings?.({
      id: hit.id,
      clientX: box.left + hit.rect.left + hit.rect.width / 2,
      clientY: box.top + hit.rect.top + hit.rect.height / 2,
    });
    return true;
  }

  drawLabelPhoto(ctx, rect, image) {
    ctx.save();
    this.roundRect(ctx, rect.left, rect.top, rect.width, rect.height, 4);
    ctx.clip();
    if (image) {
      const scale = Math.max(rect.width / image.naturalWidth, rect.height / image.naturalHeight);
      const width = image.naturalWidth * scale;
      const height = image.naturalHeight * scale;
      ctx.drawImage(image, rect.left + (rect.width - width) / 2, rect.top + (rect.height - height) / 2, width, height);
    } else {
      ctx.fillStyle = this.palette.gateFill;
      ctx.fillRect(rect.left, rect.top, rect.width, rect.height);
    }
    ctx.restore();
    ctx.save();
    this.roundRect(ctx, rect.left, rect.top, rect.width, rect.height, 4);
    ctx.strokeStyle = this.palette.labelBorder;
    ctx.lineWidth = 1;
    ctx.stroke();
    ctx.restore();
  }

  /** True when two boxes touch or sit closer than the gap. */
  rectsOverlap(a, b, gap = 0) {
    return a.left < b.left + b.width + gap
      && a.left + a.width + gap > b.left
      && a.top < b.top + b.height + gap
      && a.top + a.height + gap > b.top;
  }

  /** A small rounded box with one centered line, used by map labels. */
  drawLabelBox(ctx, rect, text, color = this.palette.labelBorder, lineWidth = 1, radius = 5) {
    ctx.save();
    this.roundRect(ctx, rect.left, rect.top, rect.width, rect.height, radius);
    ctx.fillStyle = this.palette.labelBg;
    ctx.fill();
    ctx.strokeStyle = color;
    ctx.lineWidth = lineWidth;
    ctx.stroke();
    ctx.fillStyle = this.palette.labelText;
    this.setFont(ctx, 600, 10.5);
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(text, rect.left + rect.width / 2, rect.top + rect.height / 2 + 0.5);
    ctx.restore();
  }

  drawFeatureLabel(ctx, x, y, name, detail, selected, photo = null, plants = [], action = false) {
    const plantList = plants.slice(0, LABEL_PLANT_MAX);
    const hasPlants = plantList.length > 0;
    const hasPhoto = Boolean(photo);
    const { width, height } = this.measureFeatureLabel(ctx, name, detail, hasPhoto, plantList.length, action);
    const left = x - width / 2;
    const top = y - height / 2;
    ctx.save();
    this.roundRect(ctx, left, top, width, height, 8);
    ctx.fillStyle = this.palette.labelBg;
    ctx.fill();
    ctx.strokeStyle = selected ? this.palette.accent : this.palette.labelBorder;
    ctx.lineWidth = selected ? 1.75 : 1.25;
    ctx.stroke();
    if (hasPlants) {
      const rects = this.labelPhotoRects({ left, top, width, height }, plantList.length, LABEL_PLANT_PHOTO, LABEL_PLANT_GAP);
      plantList.forEach((plant, index) => this.drawLabelPhoto(ctx, rects[index], this.photoImage(plant)));
    } else if (hasPhoto) {
      this.drawLabelPhoto(ctx, this.labelPhotoRect({ left, top, width, height }), this.photoImage(photo));
    }
    const strip = hasPlants
      ? plantList.length * LABEL_PLANT_PHOTO + (plantList.length - 1) * LABEL_PLANT_GAP
      : LABEL_PHOTO;
    const offset = hasPlants || hasPhoto ? LABEL_PHOTO_PAD + strip + LABEL_PHOTO_GAP : 0;
    const textWidth = width - (action ? LABEL_ACTION_SPACE : 0);
    const textX = left + offset + (textWidth - offset) / 2;
    if (action) {
      const rect = this.labelActionRect({ left, top, width, height });
      ctx.save();
      this.roundRect(ctx, rect.left, rect.top, rect.width, rect.height, 5);
      ctx.strokeStyle = selected ? this.palette.accent : this.palette.labelBorder;
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = this.palette.labelText;
      this.setFont(ctx, 600, 14);
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText('+', rect.left + rect.width / 2, rect.top + rect.height / 2 + 0.5);
      ctx.restore();
    }
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = this.palette.labelText;
    this.setFont(ctx, 600, 12);
    if (!detail) {
      ctx.fillText(name, textX, y + 0.5);
      ctx.restore();
      return;
    }
    const nameY = hasPhoto ? top + height / 2 - 6.5 : top + 13;
    const detailY = hasPhoto ? top + height / 2 + 6.5 : top + 26;
    ctx.fillText(name, textX, nameY);
    this.setFont(ctx, 500, 10.5);
    ctx.fillStyle = this.palette.labelMuted;
    ctx.fillText(detail, textX, detailY);
    ctx.restore();
  }

  /* -------------------------------- marquee -------------------------------- */

  pointInRect(point, rect) {
    return point.x >= rect.left && point.x <= rect.right && point.y >= rect.top && point.y <= rect.bottom;
  }

  segmentsCross(a, b, c, d) {
    const cross = (p, q, r) => (q.x - p.x) * (r.y - p.y) - (q.y - p.y) * (r.x - p.x);
    const first = cross(c, d, a);
    const second = cross(c, d, b);
    const third = cross(a, b, c);
    const fourth = cross(a, b, d);
    return ((first > 0 && second < 0) || (first < 0 && second > 0))
      && ((third > 0 && fourth < 0) || (third < 0 && fourth > 0));
  }

  segmentHitsRect(a, b, rect) {
    if (this.pointInRect(a, rect) || this.pointInRect(b, rect)) return true;
    const corners = [
      { x: rect.left, y: rect.top },
      { x: rect.right, y: rect.top },
      { x: rect.right, y: rect.bottom },
      { x: rect.left, y: rect.bottom },
    ];
    for (let index = 0; index < corners.length; index += 1) {
      if (this.segmentsCross(a, b, corners[index], corners[(index + 1) % corners.length])) return true;
    }
    return false;
  }

  /** True when any part of the feature is inside the screen rectangle. */
  /** True when every point of the feature is inside the screen rectangle. */
  featureInsideRect(feature, rect) {
    const points = this.featureScreenPoints(feature);
    return points.length > 0 && points.every((point) => this.pointInRect(point, rect));
  }

  featureInRect(feature, rect) {
    const points = this.featureScreenPoints(feature);
    if (points.some((point) => this.pointInRect(point, rect))) return true;
    for (let index = 1; index < points.length; index += 1) {
      if (this.segmentHitsRect(points[index - 1], points[index], rect)) return true;
    }
    if (feature.geometry_type === 'line') return false;
    const centre = this.latLngAt((rect.left + rect.right) / 2, (rect.top + rect.bottom) / 2);
    return pointInPolygon(centre[0], centre[1], feature.points);
  }

  marqueeRect(box, end) {
    return {
      left: Math.min(box.startX, end.x),
      right: Math.max(box.startX, end.x),
      top: Math.min(box.startY, end.y),
      bottom: Math.max(box.startY, end.y),
    };
  }

  drawMarquee(ctx) {
    if (!this.marquee) return;
    const rect = this.marqueeRect(this.marquee, this.marquee);
    ctx.save();
    ctx.fillStyle = this.palette.accent;
    ctx.globalAlpha = 0.12;
    ctx.fillRect(rect.left, rect.top, rect.right - rect.left, rect.bottom - rect.top);
    ctx.globalAlpha = 1;
    ctx.setLineDash([5, 4]);
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = this.palette.accent;
    ctx.strokeRect(rect.left + 0.5, rect.top + 0.5, rect.right - rect.left - 1, rect.bottom - rect.top - 1);
    ctx.setLineDash([]);
    ctx.restore();
  }

  /** Report the visible features and animals inside the rectangle. */
  finishMarquee(box, end) {
    const rect = this.marqueeRect(box, end);
    if (rect.right - rect.left < 4 && rect.bottom - rect.top < 4) {
      const latLng = this.latLngAt(end.x, end.y);
      const feature = this.featureAt(latLng[0], latLng[1]);
      this.cb.onSelectFeature?.(feature ? feature.id : null);
      return;
    }

    // Alt keeps only the items that sit fully inside the box.
    const insideOnly = Boolean(box.insideOnly);
    const featureIds = [];
    for (const feature of this.state.features) {
      if (!feature.points?.length || !this.categoryVisible(feature)) continue;
      const hit = insideOnly ? this.featureInsideRect(feature, rect) : this.featureInRect(feature, rect);
      if (hit) featureIds.push(feature.id);
    }

    const animalIds = [];
    if (this.state.showAnimals) {
      for (const animal of this.state.animals) {
        const position = this.animalPoint(animal);
        if (!position) continue;
        if (this.pointInRect(this.toScreen(position), rect)) animalIds.push(animal.id);
      }
    }

    this.cb.onMarqueeSelect?.({ featureIds, animalIds });
  }

  /** Dashed outlines of a planned change, such as the parts of a divide. */
  drawPreview(ctx) {
    const preview = this.state.preview;
    if (!Array.isArray(preview) || !preview.length) return;
    ctx.save();
    ctx.setLineDash([6, 5]);
    ctx.lineJoin = 'round';
    ctx.lineWidth = 2;
    ctx.strokeStyle = this.palette.draft;
    ctx.fillStyle = this.palette.draft;
    preview.forEach((points, partIndex) => {
      if (!Array.isArray(points) || points.length < 3) return;
      const screenPoints = points.map((point) => this.toScreen(point));
      ctx.beginPath();
      screenPoints.forEach((point, index) => {
        if (index === 0) ctx.moveTo(point.x, point.y);
        else ctx.lineTo(point.x, point.y);
      });
      ctx.closePath();
      ctx.globalAlpha = 0.18;
      ctx.fill();
      ctx.globalAlpha = 0.85;
      ctx.stroke();

      const centre = this.toScreen(polygonCentroid(points));
      ctx.globalAlpha = 1;
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      this.setFont(ctx, 700, 13);
      ctx.fillStyle = this.palette.draft;
      ctx.fillText(String(partIndex + 1), centre.x, centre.y);
    });
    ctx.restore();
  }

  /** Solid outline for the local shape and dashed outline for the server shape. */
  drawConflictPreview(ctx) {
    const items = this.state.conflictPreview;
    if (!Array.isArray(items) || !items.length) return;
    ctx.save();
    ctx.lineJoin = 'round';
    ctx.lineWidth = 2.5;
    for (const item of items) {
      const points = item?.points;
      if (!Array.isArray(points) || points.length < 2) continue;
      const mine = item.kind === 'mine';
      const color = mine ? this.palette.conflictMine : this.palette.conflictServer;
      const ring = item.ring !== false && points.length >= 3;
      const screenPoints = points.map((point) => this.toScreen(point));
      ctx.beginPath();
      screenPoints.forEach((point, index) => {
        if (index === 0) ctx.moveTo(point.x, point.y);
        else ctx.lineTo(point.x, point.y);
      });
      if (ring) ctx.closePath();
      ctx.setLineDash(mine ? [] : [7, 5]);
      ctx.fillStyle = color;
      if (ring) {
        ctx.globalAlpha = 0.14;
        ctx.fill();
      }
      ctx.globalAlpha = 1;
      ctx.strokeStyle = color;
      ctx.stroke();
      if (item.label) {
        const centre = ring ? polygonCentroid(points) : lineMidpoint(points);
        const at = this.toScreen(centre);
        ctx.setLineDash([]);
        this.setFont(ctx, 700, 11);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.lineWidth = 3;
        ctx.strokeStyle = this.palette.halo;
        ctx.strokeText(item.label, at.x, at.y + (mine ? -9 : 9));
        ctx.fillStyle = color;
        ctx.fillText(item.label, at.x, at.y + (mine ? -9 : 9));
      }
    }
    ctx.restore();
  }

  drawPending(ctx) {
    const pending = this.state.pendingGeometry;
    if (!pending || !pending.points?.length) return;
    const screenPoints = pending.points.map((point) => this.toScreen(point));

    ctx.save();
    ctx.beginPath();
    screenPoints.forEach((point, index) => {
      if (index === 0) ctx.moveTo(point.x, point.y);
      else ctx.lineTo(point.x, point.y);
    });
    ctx.closePath();
    ctx.globalAlpha = 0.14;
    ctx.fillStyle = this.palette.accent;
    ctx.fill();
    ctx.globalAlpha = 1;
    ctx.setLineDash([8, 6]);
    ctx.lineWidth = 2.5;
    ctx.strokeStyle = this.palette.accent;
    ctx.stroke();
    ctx.setLineDash([]);
    for (const point of screenPoints) {
      ctx.beginPath();
      ctx.arc(point.x, point.y, 5, 0, Math.PI * 2);
      ctx.fillStyle = this.palette.vertexFill;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = this.palette.accent;
      ctx.stroke();
    }
    ctx.restore();
  }

  drawDraft(ctx) {
    if (!this.draft.length) return;
    const screenPoints = this.draft.map((point) => this.toScreen(point));

    ctx.save();
    ctx.beginPath();
    screenPoints.forEach((point, index) => {
      if (index === 0) ctx.moveTo(point.x, point.y);
      else ctx.lineTo(point.x, point.y);
    });
    ctx.lineWidth = 2.5;
    ctx.strokeStyle = this.palette.draft;
    ctx.stroke();

    if (this.cursor && this.drawMode()) {
      const last = screenPoints[screenPoints.length - 1];
      ctx.beginPath();
      ctx.moveTo(last.x, last.y);
      ctx.lineTo(this.cursor.x, this.cursor.y);
      if (screenPoints.length >= 2) {
        ctx.lineTo(screenPoints[0].x, screenPoints[0].y);
      }
      ctx.setLineDash([6, 5]);
      ctx.lineWidth = 1.8;
      ctx.strokeStyle = this.palette.draft;
      ctx.globalAlpha = 0.75;
      ctx.stroke();
      ctx.globalAlpha = 1;
      ctx.setLineDash([]);
    }

    screenPoints.forEach((point, index) => {
      ctx.beginPath();
      ctx.arc(point.x, point.y, index === 0 ? 6 : 5, 0, Math.PI * 2);
      ctx.fillStyle = this.palette.vertexFill;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = this.palette.draft;
      ctx.stroke();
    });
    ctx.restore();
  }

  /** A rectangle that is being dragged out with the rectangle tool. */
  drawRect(ctx) {
    if (!this.rect) return;
    const { startX, startY, x, y } = this.rect;
    const left = Math.min(startX, x);
    const top = Math.min(startY, y);
    const width = Math.abs(x - startX);
    const height = Math.abs(y - startY);

    ctx.save();
    ctx.beginPath();
    ctx.rect(left, top, width, height);
    ctx.setLineDash([6, 5]);
    ctx.lineWidth = 2;
    ctx.strokeStyle = this.palette.draft;
    ctx.stroke();
    ctx.setLineDash([]);

    if (width > 40 && height > 24) {
      const mpp = this.metresPerPixel();
      const text = `${formatLength(width * mpp)} × ${formatLength(height * mpp)}`;
      this.setFont(ctx, 600, 10.5);
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      const boxWidth = ctx.measureText(text).width + 12;
      const cx = left + width / 2;
      const cy = top + height / 2;
      this.drawLabelBox(ctx, { left: cx - boxWidth / 2, top: cy - 9, width: boxWidth, height: 18 }, text);
    }
    ctx.restore();
  }

  startRect(x, y) {
    this.rect = { startX: x, startY: y, x, y, start: this.latLngAt(x, y) };
    this.canvas.style.cursor = 'crosshair';
    this.requestDraw();
  }

  cancelRect() {
    if (!this.rect) return;
    this.rect = null;
    this.requestDraw();
  }

  /** Make a four corner area from the dragged rectangle. */
  finishRect() {
    if (!this.rect) return;
    const box = this.rect;
    this.rect = null;
    this.requestDraw();
    const end = this.latLngAt(box.x, box.y);
    if (this.screenDistance(box.start, end) < 8) {
      this.cb.onDraftError?.('Drag on the map to make a rectangle.');
      return;
    }
    this.cb.onDraftFinished?.({
      points: [
        [box.start[0], box.start[1]],
        [box.start[0], end[1]],
        [end[0], end[1]],
        [end[0], box.start[1]],
      ],
    });
  }

  /** The tape line of the measure tool. */
  drawMeasure(ctx) {
    if (!this.measure.length) return;
    ctx.save();
    ctx.lineWidth = 2;
    ctx.strokeStyle = this.palette.accent;
    ctx.fillStyle = this.palette.vertexFill;
    const points = this.measure.map((point) => this.toScreen(point));
    for (const point of points) {
      ctx.beginPath();
      ctx.arc(point.x, point.y, 4.5, 0, Math.PI * 2);
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.stroke();
      ctx.lineWidth = 2;
    }
    if (points.length === 2) {
      const [a, b] = points;
      ctx.beginPath();
      ctx.moveTo(a.x, a.y);
      ctx.lineTo(b.x, b.y);
      ctx.setLineDash([6, 5]);
      ctx.stroke();
      ctx.setLineDash([]);
      const metres = polylineLengthM(this.measure);
      const text = formatLength(metres);
      this.setFont(ctx, 600, 11);
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      const width = ctx.measureText(text).width + 12;
      const cx = (a.x + b.x) / 2;
      const cy = (a.y + b.y) / 2;
      this.roundRect(ctx, cx - width / 2, cy - 9, width, 18, 5);
      ctx.fillStyle = this.palette.labelBg;
      ctx.fill();
      ctx.strokeStyle = this.palette.labelBorder;
      ctx.lineWidth = 1;
      ctx.stroke();
      ctx.fillStyle = this.palette.labelText;
      ctx.fillText(text, cx, cy + 0.5);
    }
    ctx.restore();
  }

  /** A shape that follows the pointer, such as a copy waiting for a click. */
  drawPlacing(ctx) {
    const placing = this.placing;
    if (!placing || !placing.at || !placing.points?.length) return;
    const centre = polygonCentroid(placing.points);
    const dLat = placing.at[0] - centre[0];
    const dLng = placing.at[1] - centre[1];
    const screen = placing.points.map((point) => this.toScreen([point[0] + dLat, point[1] + dLng]));
    if (placing.category === 'tree') {
      this.drawTreeCanopy(
        ctx,
        { id: 0, name: placing.seed || 'preview', color: placing.color || TREE_FOLIAGE_COLOR },
        screen,
        false,
        { preview: true, seed: placing.seed, color: placing.color },
      );
      ctx.save();
      ctx.beginPath();
      screen.forEach((point, index) => {
        if (index === 0) ctx.moveTo(point.x, point.y);
        else ctx.lineTo(point.x, point.y);
      });
      if (placing.closed) ctx.closePath();
      ctx.setLineDash([6, 5]);
      ctx.lineWidth = 1.6;
      ctx.strokeStyle = this.palette.draft;
      ctx.globalAlpha = 0.75;
      ctx.stroke();
      ctx.restore();
      return;
    }
    ctx.save();
    ctx.beginPath();
    screen.forEach((point, index) => {
      if (index === 0) ctx.moveTo(point.x, point.y);
      else ctx.lineTo(point.x, point.y);
    });
    if (placing.closed) ctx.closePath();
    ctx.globalAlpha = 0.18;
    ctx.fillStyle = this.palette.draft;
    if (placing.closed) ctx.fill();
    ctx.globalAlpha = 1;
    ctx.setLineDash([6, 5]);
    ctx.lineWidth = 2;
    ctx.strokeStyle = this.palette.draft;
    ctx.stroke();
    ctx.setLineDash([]);
    ctx.restore();
  }

  /** The animals in view, with selected ones last so they stay on top. */
  animalDraws() {
    if (!this.state.showAnimals) return [];
    const selectedIds = this.state.selectedAnimalIds;
    const ordered = [...this.state.animals].sort(
      (a, b) => Number(selectedIds.includes(a.id)) - Number(selectedIds.includes(b.id)),
    );
    const draws = [];
    for (const animal of ordered) {
      const position = this.animalPoint(animal);
      if (!position) continue;
      const point = this.toScreen(position);
      if (point.x < -40 || point.y < -40 || point.x > this.size.w + 40 || point.y > this.size.h + 40) continue;
      draws.push({ animal, point, selected: selectedIds.includes(animal.id) });
    }
    return draws;
  }

  /** Animal markers sit over the shapes and under the name labels. */
  drawAnimalMarkers(ctx, draws) {
    for (const { animal, point, selected } of draws) {
      ctx.beginPath();
      ctx.arc(point.x, point.y + 1.5, 8.5, 0, Math.PI * 2);
      ctx.fillStyle = 'rgba(15, 22, 29, 0.24)';
      ctx.fill();

      ctx.beginPath();
      ctx.arc(point.x, point.y, 8, 0, Math.PI * 2);
      ctx.fillStyle = this.palette.markerRing;
      ctx.fill();

      ctx.beginPath();
      ctx.arc(point.x, point.y, 6, 0, Math.PI * 2);
      ctx.fillStyle = healthColor(animal.health);
      ctx.fill();

      if (selected) {
        ctx.beginPath();
        ctx.arc(point.x, point.y, 11.5, 0, Math.PI * 2);
        ctx.lineWidth = 2;
        ctx.strokeStyle = this.palette.accent;
        ctx.stroke();
      }
    }
  }

  /** Small pins for photos that have a saved place. */
  drawPhotoMarkers(ctx) {
    const photos = Array.isArray(this.state.mapPhotos) ? this.state.mapPhotos : [];
    if (!photos.length) return;
    for (const photo of photos) {
      const lat = Number(photo?.lat);
      const lng = Number(photo?.lng);
      if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
      const point = this.toScreen([lat, lng]);
      if (point.x < -14 || point.y < -14 || point.x > this.size.w + 14 || point.y > this.size.h + 14) continue;
      ctx.save();
      ctx.beginPath();
      ctx.arc(point.x, point.y, 7, 0, Math.PI * 2);
      ctx.fillStyle = '#1f6f78';
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = '#ffffff';
      ctx.stroke();
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(point.x - 3, point.y - 2, 6, 4);
      ctx.beginPath();
      ctx.arc(point.x, point.y, 1.4, 0, Math.PI * 2);
      ctx.fillStyle = '#1f6f78';
      ctx.fill();
      ctx.restore();
    }
  }

  /** Red pins for open scouting issues that have a saved place. */
  drawIssueMarkers(ctx) {
    const issues = Array.isArray(this.state.mapIssues) ? this.state.mapIssues : [];
    if (!issues.length) return;
    for (const issue of issues) {
      const lat = Number(issue?.lat);
      const lng = Number(issue?.lng);
      if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
      const point = this.toScreen([lat, lng]);
      if (point.x < -14 || point.y < -14 || point.x > this.size.w + 14 || point.y > this.size.h + 14) continue;
      const fill = issue.severity === 'high' ? '#b91c1c' : issue.severity === 'low' ? '#a16207' : '#d97706';
      ctx.save();
      ctx.beginPath();
      ctx.moveTo(point.x, point.y - 9);
      ctx.lineTo(point.x + 8, point.y);
      ctx.lineTo(point.x, point.y + 9);
      ctx.lineTo(point.x - 8, point.y);
      ctx.closePath();
      ctx.fillStyle = fill;
      ctx.fill();
      ctx.lineWidth = 2;
      ctx.strokeStyle = '#ffffff';
      ctx.stroke();
      ctx.beginPath();
      ctx.arc(point.x, point.y, 2.4, 0, Math.PI * 2);
      ctx.fillStyle = '#ffffff';
      ctx.fill();
      ctx.restore();
    }
  }

  drawAnimals(ctx, draws, markerRects) {
    if (!draws.length || this.labelsHidden() || this.state.labelMode === 'off') return;
    const always = this.state.labelMode === 'always';
    for (const { animal, point, selected } of draws) {
      if (animal.id === this.hoverAnimalId) continue;
      if (!selected && !always) continue;
      const name = animal.name || animal.eid || '';
      if (!name) continue;
      const detail = this.state.labelNamesOnly ? '' : `${animal.species || 'Animal'}${animal.withdrawal?.active ? ' · Withdrawal' : ''}`;
      const photos = selected ? this.labelPhotos('animal', animal) : null;
      const photo = photos ? photos[0] : null;
      const metrics = this.measureFeatureLabel(ctx, name, detail, Boolean(photo));
      const edge = 6;
      const left = clamp(point.x - metrics.width / 2, edge, Math.max(edge, this.size.w - metrics.width - edge));
      const top = clamp(point.y + 16, edge, Math.max(edge, this.size.h - metrics.height - edge));
      const box = { left, top, width: metrics.width, height: metrics.height };
      const blocked = [...this.placedLabelRects, ...this.gateLabelRects, ...this.sectionLabelRects, ...markerRects]
        .some((other) => this.rectsOverlap(box, other, 4));
      if (blocked) {
        if (always) this.hiddenLabelCount += 1;
        continue;
      }
      this.drawFeatureLabel(ctx, left + metrics.width / 2, top + metrics.height / 2, name, detail, selected, photo);
      this.placedLabelRects.push(box);
      if (photo) this.addLabelPhotoHit('animal', animal, box);
    }
  }

  /** Say how many names had no room on the map. */
  drawHiddenLabelNotice(ctx) {
    if (!this.hiddenLabelCount) return;
    const text = this.hiddenLabelCount === 1 ? '+1 name' : `+${this.hiddenLabelCount} names`;
    ctx.save();
    this.setFont(ctx, 600, 10.5);
    const width = ctx.measureText(text).width + 16;
    ctx.restore();
    const x = clamp(this.size.w - width - 8, 6, Math.max(6, this.size.w - width - 6));
    const y = clamp(this.size.h - 50, 6, Math.max(6, this.size.h - 24));
    this.drawLabelBox(ctx, { left: x, top: y, width, height: 18 }, text, this.palette.labelBorder, 1.25, 6);
  }

  drawAttribution(ctx) {
    const style = this.basemaps[this.mapStyle] || this.basemaps.satellite;
    const text = style.attribution || '';
    if (!text) return;
    ctx.save();
    this.setFont(ctx, 500, 10);
    const width = ctx.measureText(text).width + 14;
    const x = this.size.w - width - 8;
    const y = this.size.h - 26;
    this.roundRect(ctx, x, y, width, 18, 6);
    ctx.fillStyle = this.palette.attributionBg;
    ctx.fill();
    ctx.fillStyle = this.palette.attributionText;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText(text, x + 7, y + 9);
    ctx.restore();
  }

  /* ----------------------------- interaction ----------------------------- */

  startPan(x, y) {
    if (this.clearHover()) this.requestDraw();
    this.drag = {
      type: 'pan',
      startX: x,
      startY: y,
      centerX: lonToX(this.view.lng, this.view.zoom),
      centerY: latToY(this.view.lat, this.view.zoom),
    };
    this.canvas.style.cursor = 'grabbing';
  }

  onPointerDown(event) {
    if (event.button !== 0 && event.button !== 1) return;
    const { x, y } = this.localPoint(event);
    if (event.pointerType === 'touch') this.touchDrag = null;
    if (event.pointerType === 'touch' && event.button === 0) {
      this.touchPoints.set(event.pointerId, { x, y });
      if (this.touchPoints.size >= 2) {
        this.cancelLongPress();
        this.drag = null;
        this.snapMark = null;
        this.guide = null;
        this.touchDrag = null;
        this.marquee = null;
        this.rect = null;
        const [first, second] = [...this.touchPoints.values()];
        this.pinch = {
          distance: Math.max(1, Math.hypot(first.x - second.x, first.y - second.y)),
          zoom: this.view.zoom,
        };
        this.updateCursor();
        this.requestDraw();
        return;
      }
      this.startLongPress(x, y);
    }
    try {
      this.canvas.setPointerCapture(event.pointerId);
    } catch {
      /* pointer capture is optional */
    }

    if (this.gatePreview && event.button === 0) {
      this.pointer = this.latLngAt(x, y);
      this.cb.onPlaceAt?.(this.pointer);
      return;
    }

    if (this.placing && event.button === 0) {
      this.cb.onPlaceAt?.(this.latLngAt(x, y));
      return;
    }

    if (this.measureMode() && event.button === 0) {
      this.measure.push(this.latLngAt(x, y));
      if (this.measure.length > 2) this.measure = [this.measure[this.measure.length - 1]];
      this.requestDraw();
      return;
    }

    if (this.rectMode() && event.button === 0) {
      this.startRect(x, y);
      return;
    }

    if (this.drawMode() && event.button === 0) {
      this.addDraftPoint(this.latLngAt(x, y), event.pointerType === 'touch' ? 20 : 8);
      return;
    }

    if (this.state.sectionPlacing && event.button === 0) {
      this.cancelLongPress();
      this.cb.onPlaceSection?.(this.latLngAt(x, y));
      return;
    }

    if (this.state.equipmentPlacing && event.button === 0) {
      this.cancelLongPress();
      this.cb.onPlaceEquipment?.(this.latLngAt(x, y));
      return;
    }

    if (event.button === 0 && !this.state.shapeEditing && this.state.equipmentEditable) {
      const equipmentRotateHit = this.equipmentRotateAt(x, y, event.pointerType === 'touch');
      if (equipmentRotateHit) {
        this.cancelLongPress();
        const item = equipmentRotateHit.item;
        this.drag = {
          type: 'equipment-rotate', equipmentId: Number(item.id),
          origin: {
            lat: Number(item.lat), lng: Number(item.lng),
            rotation_deg: Number(item.rotation_deg) || 0,
          },
          startAngle: Math.atan2(y - equipmentRotateHit.box.y, x - equipmentRotateHit.box.x),
          startX: x, startY: y, moved: false,
        };
        this.snapMark = null;
        this.guide = null;
        this.canvas.style.cursor = 'grabbing';
        this.requestDraw();
        return;
      }
      const equipmentHit = this.equipmentAtScreen(x, y, event.pointerType === 'touch');
      if (equipmentHit) {
        this.cancelLongPress();
        if (Number(this.state.selectedEquipmentId) !== Number(equipmentHit.id)) {
          this.cb.onSelectEquipment?.(equipmentHit.id);
        }
        this.drag = {
          type: 'equipment-move', equipmentId: Number(equipmentHit.id),
          origin: { lat: Number(equipmentHit.lat), lng: Number(equipmentHit.lng) },
          startX: x, startY: y, startLatLng: this.latLngAt(x, y), moved: false,
        };
        this.snapMark = null;
        this.guide = null;
        this.canvas.style.cursor = 'move';
        return;
      }
    }

    if (event.button === 0 && !this.gatePreview && !this.placing
      && !this.state.shapeEditing
      && (this.openBedPlantingsAt(x, y) || this.openLabelPhotoAt(x, y))) {
      return;
    }

    if (event.button === 1 || event.altKey) {
      this.startPan(x, y);
      return;
    }

    if (event.button === 0 && !this.state.shapeEditing) {
      const issue = this.hitIssue(x, y, event.pointerType === 'touch' ? 18 : 14);
      if (issue) {
        this.cancelLongPress();
        this.cb.onSelectIssue?.(issue.id);
        return;
      }
      const touch = event.pointerType === 'touch';
      const sectionTarget = this.selectedSectionTarget();
      if (sectionTarget) {
        const rotateHit = this.sectionRotateAt(x, y, touch);
        if (rotateHit) {
          this.cancelLongPress();
          this.setSelectedVertices([]);
          const origin = {
            lat: Number(sectionTarget.geometry.lat), lng: Number(sectionTarget.geometry.lng),
            width_m: Number(sectionTarget.geometry.width_m), height_m: Number(sectionTarget.geometry.height_m),
            rotation_deg: Number(sectionTarget.geometry.rotation_deg) || 0,
          };
          const centreScreen = this.toScreen([origin.lat, origin.lng]);
          this.drag = {
            type: 'section-rotate', sectionId: Number(sectionTarget.section.id), origin,
            startAngle: Math.atan2(y - centreScreen.y, x - centreScreen.x),
            startX: x, startY: y, moved: false,
          };
          this.snapMark = null;
          this.guide = null;
          this.canvas.style.cursor = 'grabbing';
          this.requestDraw();
          return;
        }
        const cornerHit = this.sectionCornerAt(x, y, touch);
        if (cornerHit) {
          this.cancelLongPress();
          this.setSelectedVertices([]);
          this.drag = {
            type: 'section-resize', sectionId: Number(sectionTarget.section.id),
            corner: cornerHit.index,
            origin: {
              lat: Number(sectionTarget.geometry.lat), lng: Number(sectionTarget.geometry.lng),
              width_m: Number(sectionTarget.geometry.width_m), height_m: Number(sectionTarget.geometry.height_m),
              rotation_deg: Number(sectionTarget.geometry.rotation_deg) || 0,
            },
            startX: x, startY: y, moved: false,
          };
          this.snapMark = null;
          this.guide = null;
          this.canvas.style.cursor = 'grabbing';
          this.requestDraw();
          return;
        }
      }
      const target = this.latLngAt(x, y);
      const sectionHit = this.sectionAt(target[0], target[1]);
      if (sectionHit) {
        this.cancelLongPress();
        if (Number(this.state.selectedSectionId) !== Number(sectionHit.id)) {
          this.cb.onSelectSection?.(sectionHit.id);
        }
        if (this.state.sectionsEditable) {
          this.drag = {
            type: 'section-move', sectionId: Number(sectionHit.id),
            origin: {
              lat: Number(sectionHit.lat), lng: Number(sectionHit.lng),
              width_m: Number(sectionHit.width_m), height_m: Number(sectionHit.height_m),
              rotation_deg: Number(sectionHit.rotation_deg) || 0,
            },
            startX: x, startY: y, startLatLng: target, moved: false,
          };
          this.snapMark = null;
          this.guide = null;
          this.canvas.style.cursor = 'move';
          return;
        }
        return;
      }
    }

    const touch = event.pointerType === 'touch';
    // Ctrl-click or Cmd-click adds an item to the selection, or takes it out.
    if (event.button === 0 && (event.ctrlKey || event.metaKey) && !event.shiftKey) {
      const target = this.latLngAt(x, y);
      const feature = this.featureAt(target[0], target[1]);
      if (feature) {
        this.cancelLongPress();
        this.cb.onToggleFeatureSelection?.(feature.id);
        return;
      }
    }
    // In remove point mode, the next point that is clicked or tapped goes away.
    // A gate handle that is closer than the point keeps the tap.
    if (this.state.removingVertex && this.state.shapeEditing && event.button === 0) {
      this.cancelLongPress();
      const target = this.vertexAt(x, y, touch ? 20 : 11);
      const gate = target ? this.gateAt(x, y, touch ? 24 : 9) : null;
      this.setSelectedVertex(null);
      if (target && !(gate?.handle && gate.distance < target.distance)) {
        this.removeVertexAt(target.index, x, y);
      }
      return;
    }

    // The rotate handle turns the whole selected area and wins over points.
    const rotateHit = event.button === 0 ? this.rotateHandleAt(x, y, touch ? 28 : 18) : null;
    if (rotateHit) {
      this.cancelLongPress();
      this.syncLiveGeometry();
      const startPoints = rotateHit.points.map((point) => [point[0], point[1]]);
      const centre = polygonCentroid(startPoints);
      const centreScreen = this.toScreen(centre);
      this.setSelectedVertices([]);
      this.drag = {
        type: 'rotate',
        featureId: rotateHit.featureId,
        startPoints,
        centre,
        startAngle: Math.atan2(y - centreScreen.y, x - centreScreen.x),
        startX: x,
        startY: y,
        moved: false,
      };
      this.snapMark = null;
      this.guide = null;
      this.canvas.style.cursor = 'grabbing';
      this.requestDraw();
      return;
    }

    const treeResizeHit = event.button === 0 ? this.treeResizeHandleAt(x, y, touch) : null;
    if (treeResizeHit) {
      this.cancelLongPress();
      this.syncLiveGeometry();
      this.setSelectedVertices([]);
      this.drag = {
        type: 'tree-resize',
        featureId: treeResizeHit.featureId,
        centre: treeResizeHit.centre,
        startPoints: treeResizeHit.points.map((point) => [point[0], point[1]]),
        startX: x,
        startY: y,
        moved: false,
      };
      this.snapMark = null;
      this.guide = null;
      this.canvas.style.cursor = 'grabbing';
      this.requestDraw();
      return;
    }

    // A point or edge in work wins over a gate, so a point can sit at a gate.
    const vertexHit = event.button === 0 ? this.handleAt(x, y, touch ? 20 : 11) : null;
    let gateHit = event.button === 0 && this.tapVertex === null
      ? this.gateAt(x, y, touch ? 24 : 9)
      : null;
    if (gateHit && vertexHit && !(gateHit.handle && gateHit.distance < vertexHit.distance)) {
      gateHit = null;
    }
    if (gateHit && this.state.shapeEditing && this.state.tool === 'edit' && !gateHit.handle
      && gateHit.featureId === this.state.selectedFeatureId && this.hitSegment(x, y) !== null) {
      gateHit = null;
    }
    if (!gateHit && vertexHit === null && this.tapVertex === null && this.state.selectedVertices.length) {
      this.setSelectedVertices([]);
    }
    if (gateHit) {
      if (gateHit.featureId !== this.state.selectedFeatureId) this.cb.onSelectFeature?.(gateHit.featureId);
      this.cb.onSelectGate?.({ featureId: gateHit.featureId, index: gateHit.index });
      this.drag = { type: 'gate', featureId: gateHit.featureId, index: gateHit.index, at: gateHit.at, moved: false };
      this.gateDrag = { featureId: gateHit.featureId, index: gateHit.index, at: gateHit.at };
      this.canvas.style.cursor = 'grabbing';
      this.requestDraw();
      return;
    }

    const vertex = vertexHit ? vertexHit.index : null;
    // On a touch screen a tap picks a point, and the next tap places it.
    if (this.tapVertex !== null) {
      const index = this.tapVertex;
      if (vertex === index) {
        this.tapVertex = null;
        this.setSelectedVertex(null);
        this.requestDraw();
        return;
      }
      this.tapVertex = null;
      this.touchDrag = null;
      if (this.liveGeometry && index < this.liveGeometry.length) {
        this.liveGeometry[index] = this.snapPoint(this.latLngAt(x, y));
        this.snapMark = null;
        this.guide = null;
        this.requestDraw();
        this.setSelectedVertex(index);
        this.cb.onFeatureGeometry?.(
          this.activeFeatureId(),
          this.liveGeometry.map((point) => [point[0], point[1]]),
          'place',
        );
        this.refreshHoverAt(x, y);
      }
      return;
    }

    const animal = this.hitAnimal(x, y);
    if (animal) {
      if (event.shiftKey) {
        this.cb.onSelectAnimal?.(animal.id, true);
        return;
      }
      const alreadySelected = this.state.selectedAnimalIds.includes(animal.id);
      const ids = alreadySelected ? [...this.state.selectedAnimalIds] : [animal.id];
      if (!alreadySelected) this.cb.onSelectAnimal?.(animal.id, false);

      const base = new Map();
      for (const animalId of ids) {
        const item = this.state.animals.find((entry) => entry.id === animalId);
        if (!item) continue;
        const position = this.animalPoint(item);
        if (position) base.set(animalId, position);
      }

      this.drag = {
        type: 'animals',
        startX: x,
        startY: y,
        startLatLng: this.latLngAt(x, y),
        ids,
        base,
        moved: false,
      };
      this.canvas.style.cursor = 'grabbing';
      return;
    }

    if (vertex !== null) {
      if (this.state.selectedFeatureId === null) {
        this.editFeatureId = vertexHit.featureId;
        const feature = this.state.features.find((item) => item.id === vertexHit.featureId);
        this.liveGeometry = feature ? feature.points.map((point) => [point[0], point[1]]) : null;
      }
      if (this.state.groupPick) {
        const current = [...this.state.selectedVertices];
        this.tapVertex = null;
        this.touchDrag = null;
        this.setSelectedVertices(
          current.includes(vertex)
            ? current.filter((index) => index !== vertex)
            : [...current, vertex],
        );
        return;
      }
      if (event.pointerType === 'touch' && this.state.shapeEditing) {
        const chosenNow = [...this.state.selectedVertices];
        const grouped = chosenNow.includes(vertex) && chosenNow.length > 1;
        if (grouped) {
          this.tapVertex = null;
          this.touchDrag = {
            pointerId: event.pointerId, index: vertex, indexes: chosenNow,
            startX: x, startY: y, base: this.baseGeometry(),
          };
        } else {
          this.setSelectedVertex(vertex);
          this.tapVertex = vertex;
          this.touchDrag = {
            pointerId: event.pointerId, index: vertex, indexes: [vertex],
            startX: x, startY: y, base: this.baseGeometry(),
          };
        }
        this.canvas.style.cursor = 'grabbing';
        this.requestDraw();
        return;
      }
      const current = [...this.state.selectedVertices];
      // Shift-click adds or removes one point. Shift-drag moves without snapping.
      if (event.shiftKey) {
        const grouped = current.includes(vertex);
        const group = grouped ? current : [...current, vertex];
        if (!grouped) this.setSelectedVertices(group);
        this.drag = {
          type: 'vertex', index: vertex, indexes: group, moved: false,
          startX: x, startY: y, base: this.baseGeometry(),
          toggleOff: grouped ? vertex : null,
        };
        this.canvas.style.cursor = 'grabbing';
        return;
      }
      const grouped = current.includes(vertex) && current.length > 1;
      if (!grouped) this.setSelectedVertices([vertex]);
      this.drag = {
        type: 'vertex', index: vertex, indexes: grouped ? current : [vertex], moved: false,
        startX: x, startY: y, base: this.baseGeometry(), collapseOnClick: grouped,
      };
      this.canvas.style.cursor = 'grabbing';
      return;
    }

    if (this.state.shapeEditing && this.state.selectedFeatureId !== null) {
      const segment = this.hitSegment(x, y);
      if (segment !== null) {
        const editing = this.state.features.find((item) => item.id === this.state.selectedFeatureId);
        if (editing?.geometry_type === 'line') {
          // A click on the fence adds a point; a drag moves the whole fence.
          this.dragPositions.clear();
          this.drag = {
            type: 'features',
            ids: [editing.id],
            base: new Map(),
            startX: x,
            startY: y,
            startLatLng: this.latLngAt(x, y),
            moved: false,
            insertSegment: segment,
          };
          this.moveDelta = [0, 0];
          this.canvas.style.cursor = 'move';
          return;
        }
        const inserted = this.insertVertex(segment, this.segmentLatLng(segment, x, y));
        if (inserted) {
          this.setSelectedVertex(segment + 1);
          this.drag = {
            type: 'vertex',
            index: segment + 1,
            indexes: [segment + 1],
            moved: false,
            inserted: true,
            startX: x,
            startY: y,
          };
          this.canvas.style.cursor = 'grabbing';
          return;
        }
      }
    }

    // A drag inside the selected area or a selected tree canopy moves the item.
    let moveId = this.hitInsideSelected(x, y) ? this.state.selectedFeatureId : null;
    if (moveId === null && event.button === 0) {
      moveId = this.treeMoveAt(x, y, touch)?.id ?? null;
    }
    if (moveId !== null) {
      this.cancelLongPress();
      this.dragPositions.clear();
      this.drag = {
        type: 'features',
        ids: [moveId],
        base: new Map(),
        startX: x,
        startY: y,
        startLatLng: this.latLngAt(x, y),
        moved: false,
      };
      this.moveDelta = [0, 0];
      this.canvas.style.cursor = 'move';
      return;
    }

    const latLng = this.latLngAt(x, y);
    const feature = this.featureAt(latLng[0], latLng[1]);

    // Shift and drag draws a selection rectangle. A shift click selects one item.
    if ((event.shiftKey || this.selectBox) && event.button === 0) {
      this.marquee = { startX: x, startY: y, x, y, insideOnly: event.altKey };
      this.canvas.style.cursor = 'crosshair';
      this.requestDraw();
      return;
    }

    // A drag that starts on a group selection moves the whole selection.
    if (this.canStartGroupMove(feature)) {
      this.dragPositions.clear();
      const ids = [...this.state.selectedFeatureIds];
      const base = new Map();
      for (const animal of this.state.animals) {
        if (!ids.includes(animal.area_id)) continue;
        const position = this.animalPoint(animal);
        if (position) base.set(animal.id, position);
      }
      this.drag = {
        type: 'features',
        ids,
        base,
        startX: x,
        startY: y,
        startLatLng: latLng,
        moved: false,
      };
      this.moveDelta = [0, 0];
      this.canvas.style.cursor = 'move';
      return;
    }

    this.cb.onSelectFeature?.(feature ? feature.id : null);
    this.startPan(x, y);
  }

  /** True when a drag on this feature should move the whole selection. */
  canStartGroupMove(feature) {
    if (!feature || !this.state.selectedFeatureIds.includes(feature.id)) return false;
    return this.state.selectedFeatureIds.length > 1 || this.state.selectedAnimalIds.length > 0;
  }

  /** The pointer left the map: drop the hover, and its label with it. */
  onPointerLeave() {
    const ended = this.endLongPress();
    this.pointer = null;
    if (this.clearHover() || ended) this.requestDraw();
  }

  onPointerMove(event) {
    const { x, y } = this.localPoint(event);
    if (event.pointerType === 'touch' && this.touchPoints.has(event.pointerId)) {
      this.touchPoints.set(event.pointerId, { x, y });
      if (this.pinch && this.touchPoints.size >= 2) {
        const [first, second] = [...this.touchPoints.values()];
        const distance = Math.hypot(first.x - second.x, first.y - second.y);
        const targetZoom = clamp(this.pinch.zoom + Math.log2(distance / this.pinch.distance), MIN_ZOOM, MAX_ZOOM);
        const centerX = (first.x + second.x) / 2;
        const centerY = (first.y + second.y) / 2;
        if (Math.abs(targetZoom - this.view.zoom) > 1e-4) {
          this.zoomAt(centerX, centerY, targetZoom - this.view.zoom);
        }
        return;
      }
    }
    if (this.touchDrag && !this.drag && event.pointerId === this.touchDrag.pointerId) {
      const start = this.touchDrag;
      if (Math.hypot(x - start.startX, y - start.startY) <= 8) return;
      this.touchDrag = null;
      this.tapVertex = null;
      this.cancelLongPress();
      this.drag = {
        type: 'vertex', index: start.index, indexes: start.indexes,
        startX: start.startX, startY: start.startY, base: start.base, moved: false,
      };
      this.canvas.style.cursor = 'grabbing';
    }
    if (this.longPressStart
      && Math.hypot(x - this.longPressStart.x, y - this.longPressStart.y) > 8) {
      if (this.endLongPress() && this.clearHover()) this.requestDraw();
    }

    if (this.marquee) {
      this.marquee.x = x;
      this.marquee.y = y;
      this.requestDraw();
      return;
    }

    if (this.rect) {
      this.rect.x = x;
      this.rect.y = y;
      this.requestDraw();
      return;
    }

    if (this.placing) {
      this.placing.at = this.latLngAt(x, y);
      this.requestDraw();
      return;
    }

    if (this.gatePreview) {
      this.pointer = this.latLngAt(x, y);
      this.requestDraw();
      return;
    }

    if (this.drag?.type === 'gate') {
      const feature = this.state.features.find((item) => item.id === this.drag.featureId);
      if (feature) {
        const points = this.handlePoints(feature);
        const at = perimeterFractionNear(points, this.latLngAt(x, y));
        this.gateDrag = { featureId: feature.id, index: this.drag.index, at };
        if (Math.abs(at - this.drag.at) > 0.0005) this.drag.moved = true;
        this.requestDraw();
      }
      return;
    }

    if (!this.drag) {
      this.pointer = this.latLngAt(x, y);
      if (!this.drawMode() && !this.state.shapeEditing) {
        const photoHit = this.labelPhotoAt(x, y);
        const plantTap = photoHit?.plant && this.state.bedPlantsEditable;
        this.canvas.style.cursor = photoHit && (photoHit.action || plantTap || !photoHit.plant) ? 'pointer' : 'grab';
      }
      if (this.drawMode() && this.draft.length) this.cursor = { x, y };
      // A label that shows on hover follows the item under the pointer.
      if (this.state.labelMode === 'hover' || this.state.labelMode === 'always') this.updateHover();
      if (this.drawMode() && this.draft.length) this.requestDraw();
      return;
    }

    if (this.drag.type === 'pan') {
      this.view.lng = xToLon(this.drag.centerX - (x - this.drag.startX), this.view.zoom);
      this.view.lat = clamp(
        yToLat(this.drag.centerY - (y - this.drag.startY), this.view.zoom),
        -85,
        85,
      );
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'equipment-move') {
      const drag = this.drag;
      const target = this.latLngAt(x, y);
      const lat = Number((drag.origin.lat + target[0] - drag.startLatLng[0]).toFixed(7));
      const lng = Number((drag.origin.lng + target[1] - drag.startLatLng[1]).toFixed(7));
      this.liveEquipment = { id: drag.equipmentId, lat, lng };
      if (Math.hypot(x - drag.startX, y - drag.startY) > 1) drag.moved = true;
      this.snapMark = null;
      this.guide = null;
      this.pointer = target;
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'equipment-rotate') {
      const drag = this.drag;
      const box = this.equipmentScreen(drag.origin);
      if (!box) return;
      const angle = Math.atan2(y - box.y, x - box.x);
      let rotation = drag.origin.rotation_deg + ((angle - drag.startAngle) * 180) / Math.PI;
      rotation = Number((((rotation + 180) % 360 + 360) % 360 - 180).toFixed(1));
      this.liveEquipment = {
        id: drag.equipmentId, lat: drag.origin.lat, lng: drag.origin.lng, rotation_deg: rotation,
      };
      if (Math.hypot(x - drag.startX, y - drag.startY) > 1) drag.moved = true;
      this.snapMark = null;
      this.guide = null;
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'section-move') {
      const drag = this.drag;
      const target = this.latLngAt(x, y);
      const lat = Number((drag.origin.lat + target[0] - drag.startLatLng[0]).toFixed(7));
      const lng = Number((drag.origin.lng + target[1] - drag.startLatLng[1]).toFixed(7));
      this.liveSection = {
        id: drag.sectionId, lat, lng,
        width_m: drag.origin.width_m, height_m: drag.origin.height_m,
        rotation_deg: drag.origin.rotation_deg,
      };
      if (Math.hypot(x - drag.startX, y - drag.startY) > 1) drag.moved = true;
      this.snapMark = null;
      this.guide = null;
      this.pointer = target;
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'section-rotate') {
      const drag = this.drag;
      const centreScreen = this.toScreen([drag.origin.lat, drag.origin.lng]);
      const angle = Math.atan2(y - centreScreen.y, x - centreScreen.x);
      let rotation = drag.origin.rotation_deg + ((angle - drag.startAngle) * 180) / Math.PI;
      while (rotation > 180) rotation -= 360;
      while (rotation < -180) rotation += 360;
      rotation = Math.round(rotation * 10) / 10;
      this.liveSection = {
        id: drag.sectionId, lat: drag.origin.lat, lng: drag.origin.lng,
        width_m: drag.origin.width_m, height_m: drag.origin.height_m,
        rotation_deg: rotation,
      };
      if (Math.hypot(x - drag.startX, y - drag.startY) > 1) drag.moved = true;
      this.snapMark = null;
      this.guide = null;
      this.pointer = this.latLngAt(x, y);
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'section-resize') {
      const drag = this.drag;
      const origin = drag.origin;
      const target = this.latLngAt(x, y);
      const cosLat = Math.max(Math.cos((origin.lat * Math.PI) / 180), 0.01);
      const east = (target[1] - origin.lng) * 111320 * cosLat;
      const north = (target[0] - origin.lat) * 110574;
      const angle = origin.rotation_deg * Math.PI / 180;
      const cos = Math.cos(angle);
      const sin = Math.sin(angle);
      const localX = east * cos + north * sin;
      const localY = -east * sin + north * cos;
      const signs = [[-1, -1], [1, -1], [1, 1], [-1, 1]][drag.corner % 4];
      const sx = signs[0];
      const sy = signs[1];
      const fixedX = -sx * origin.width_m / 2;
      const fixedY = -sy * origin.height_m / 2;
      const width = clamp((localX - fixedX) * sx, 0.5, 5000);
      const height = clamp((localY - fixedY) * sy, 0.5, 5000);
      const centreLocalX = fixedX + (width * sx) / 2;
      const centreLocalY = fixedY + (height * sy) / 2;
      const eastCentre = centreLocalX * cos - centreLocalY * sin;
      const northCentre = centreLocalX * sin + centreLocalY * cos;
      const lat = Number((origin.lat + northCentre / 110574).toFixed(7));
      const lng = Number((origin.lng + eastCentre / (111320 * cosLat)).toFixed(7));
      this.liveSection = {
        id: drag.sectionId, lat, lng,
        width_m: Math.round(width * 100) / 100, height_m: Math.round(height * 100) / 100,
        rotation_deg: origin.rotation_deg,
      };
      if (Math.hypot(x - drag.startX, y - drag.startY) > 1) drag.moved = true;
      this.snapMark = null;
      this.guide = null;
      this.pointer = target;
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'tree-resize') {
      const drag = this.drag;
      const target = this.latLngAt(x, y);
      const cosLat = Math.max(Math.cos((drag.centre[0] * Math.PI) / 180), 0.01);
      const north = (target[0] - drag.centre[0]) * 110574;
      const east = (target[1] - drag.centre[1]) * 111320 * cosLat;
      const radius = clamp(Math.hypot(north, east), 0.25, 250);
      this.liveGeometry = circlePoints(drag.centre[0], drag.centre[1], radius, drag.startPoints.length || 24);
      if (Math.hypot(x - drag.startX, y - drag.startY) > 1) drag.moved = true;
      this.snapMark = null;
      this.guide = null;
      this.pointer = target;
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'rotate') {
      const drag = this.drag;
      const centreScreen = this.toScreen(drag.centre);
      const angle = Math.atan2(y - centreScreen.y, x - centreScreen.x);
      let degrees = ((angle - drag.startAngle) * 180) / Math.PI;
      while (degrees > 180) degrees -= 360;
      while (degrees < -180) degrees += 360;
      this.liveGeometry = rotatePoints(drag.startPoints, degrees);
      if (Math.hypot(x - drag.startX, y - drag.startY) > 1) drag.moved = true;
      this.snapMark = null;
      this.guide = null;
      this.pointer = this.latLngAt(x, y);
      this.requestDraw();
      return;
    }

    if (this.drag.type === 'vertex') {
      if (!this.liveGeometry) return;
      const nextPoint = this.latLngAt(x, y);
      // Shift lets a point go anywhere, without snapping to a grid, corner or edge.
      const snapped = event.shiftKey ? { point: nextPoint, kind: null } : this.snapInfo(nextPoint);
      const indexes = this.drag.indexes;
      let target = snapped.point;
      let snapKind = snapped.kind;
      this.guide = null;
      if (!event.shiftKey && this.state.straightGuides && indexes.length === 1
        && (!snapKind || snapKind === 'grid')) {
        const guided = this.guideSnap(nextPoint, this.drag);
        if (guided) {
          target = guided.point;
          snapKind = 'guide';
          this.guide = guided.guide;
        }
      }
      this.snapMark = snapKind ? { point: target, kind: snapKind } : null;
      const basePoint = this.drag.base?.[this.drag.index];
      if (indexes.length > 1 && basePoint) {
        const dLat = target[0] - basePoint[0];
        const dLng = target[1] - basePoint[1];
        indexes.forEach((index) => {
          const base = this.drag.base?.[index];
          if (base) this.liveGeometry[index] = [clamp(base[0] + dLat, -85, 85), base[1] + dLng];
        });
      } else {
        this.liveGeometry[this.drag.index] = target;
      }
      if (this.state.keepSquare && indexes.length === 1) {
        this.keepSquareFrom(this.drag.index, this.drag.base);
      }
      if (Math.hypot(x - this.drag.startX, y - this.drag.startY) > 1) this.drag.moved = true;
      this.pointer = this.latLngAt(x, y);
      if (this.state.labelMode === 'hover' || this.state.labelMode === 'always') this.checkHover();
      this.requestDraw();
      return;
    }

    // An animal drag and a group drag both shift the animals by the pointer delta.
    if (this.drag.type === 'animals' || this.drag.type === 'features') {
      const current = this.latLngAt(x, y);
      const deltaLat = current[0] - this.drag.startLatLng[0];
      const deltaLng = current[1] - this.drag.startLatLng[1];
      if (this.drag.type === 'features') {
        this.moveDelta = [deltaLat, deltaLng];
        this.pointer = current;
        if (this.state.labelMode === 'hover' || this.state.labelMode === 'always') this.checkHover();
      }
      this.dragPositions.clear();
      for (const [animalId, base] of this.drag.base) {
        this.dragPositions.set(animalId, [base[0] + deltaLat, base[1] + deltaLng]);
      }
      if (Math.hypot(x - this.drag.startX, y - this.drag.startY) > 3) this.drag.moved = true;
      this.requestDraw();
    }
  }

  onPointerUp(event) {
    const { x, y } = this.localPoint(event);
    if (this.touchDrag && event.pointerId === this.touchDrag.pointerId) this.touchDrag = null;
    if (event.pointerType === 'touch' && this.touchPoints.has(event.pointerId)) {
      this.touchPoints.delete(event.pointerId);
      if (this.pinch) {
        if (this.touchPoints.size < 2) this.pinch = null;
        this.drag = null;
        this.guide = null;
        this.updateCursor();
        return;
      }
    }
    if (this.endLongPress() && this.clearHover()) this.requestDraw();

    if (this.marquee) {
      const box = this.marquee;
      this.marquee = null;
      this.updateCursor();
      this.requestDraw();
      this.finishMarquee(box, { x, y });
      return;
    }

    if (this.rect) {
      this.rect.x = x;
      this.rect.y = y;
      this.finishRect();
      return;
    }

    const drag = this.drag;
    if (!drag) return;
    this.drag = null;

    if (drag.type === 'gate') {
      const moved = drag.moved ? this.gateDrag : null;
      this.gateDrag = null;
      this.updateCursor();
      this.requestDraw();
      if (moved) {
        this.cb.onGateMoved?.({ featureId: drag.featureId, index: drag.index, at: moved.at });
      }
      this.refreshHoverAt(x, y);
      return;
    }

    if (drag.type === 'equipment-move' || drag.type === 'equipment-rotate') {
      const live = this.liveEquipment && Number(this.liveEquipment.id) === Number(drag.equipmentId)
        ? { ...this.liveEquipment } : null;
      this.liveEquipment = null;
      this.snapMark = null;
      this.guide = null;
      this.updateCursor();
      this.requestDraw();
      if (drag.moved && live) {
        const geometry = drag.type === 'equipment-rotate'
          ? { rotation_deg: live.rotation_deg }
          : { lat: live.lat, lng: live.lng };
        this.cb.onEquipmentGeometry?.(drag.equipmentId, geometry, drag.type === 'equipment-rotate' ? 'rotate' : 'move');
      }
      this.refreshHoverAt(x, y);
      return;
    }

    if (drag.type === 'section-move' || drag.type === 'section-rotate' || drag.type === 'section-resize') {
      const live = this.liveSection && Number(this.liveSection.id) === Number(drag.sectionId)
        ? { ...this.liveSection } : null;
      this.liveSection = null;
      this.snapMark = null;
      this.guide = null;
      this.updateCursor();
      this.requestDraw();
      if (drag.moved && live) {
        const source = drag.type === 'section-move' ? 'move' : drag.type === 'section-rotate' ? 'turn' : 'resize';
        this.cb.onSectionGeometry?.(drag.sectionId, {
          lat: live.lat, lng: live.lng, width_m: live.width_m,
          height_m: live.height_m, rotation_deg: live.rotation_deg,
        }, source);
      }
      this.refreshHoverAt(x, y);
      return;
    }

    if (drag.type === 'tree-resize') {
      const points = this.liveGeometry ? this.liveGeometry.map((point) => [point[0], point[1]]) : null;
      this.snapMark = null;
      this.guide = null;
      this.updateCursor();
      this.requestDraw();
      if (drag.moved && points) {
        this.cb.onFeatureGeometry?.(drag.featureId, points, 'tree-resize');
      }
      this.refreshHoverAt(x, y);
      return;
    }

    if (drag.type === 'rotate') {
      const points = this.liveGeometry ? this.liveGeometry.map((point) => [point[0], point[1]]) : null;
      this.snapMark = null;
      this.guide = null;
      this.updateCursor();
      this.requestDraw();
      if (drag.moved && points) {
        this.cb.onFeatureGeometry?.(drag.featureId, points, 'turn');
      }
      this.refreshHoverAt(x, y);
      return;
    }

    if (drag.type === 'vertex') {
      this.snapMark = null;
      this.guide = null;
      const editId = this.activeFeatureId();
      if (Number.isInteger(drag.toggleOff) && !drag.moved && !drag.inserted) {
        this.setSelectedVertices(this.state.selectedVertices.filter((index) => index !== drag.toggleOff));
      }
      if (drag.collapseOnClick && !drag.moved && !drag.inserted) {
        this.setSelectedVertices([drag.index]);
      }
      const movedPoints = (drag.moved || drag.inserted) && this.liveGeometry && editId !== null
        ? this.liveGeometry.map((point) => [point[0], point[1]])
        : null;
      if (this.state.selectedFeatureId === null) {
        this.editFeatureId = null;
        this.liveGeometry = null;
        this.state.selectedVertices = [];
        this.state.selectedVertex = null;
      }
      if (movedPoints) {
        this.cb.onFeatureGeometry?.(editId, movedPoints, drag.inserted ? 'add' : 'drag');
      }
      this.updateCursor();
      this.requestDraw();
      this.refreshHoverAt(x, y);
      return;
    }

    if (drag.type === 'features') {
      if (!drag.moved && drag.insertSegment !== undefined) {
        this.moveDelta = null;
        this.dragPositions.clear();
        const inserted = this.insertVertex(
          drag.insertSegment,
          this.segmentLatLng(drag.insertSegment, x, y),
        );
        this.updateCursor();
        this.requestDraw();
        if (inserted) {
          this.setSelectedVertex(drag.insertSegment + 1);
          this.cb.onFeatureGeometry?.(drag.ids[0], inserted, 'add');
        }
        this.refreshHoverAt(x, y);
        return;
      }
      const delta = this.moveDelta || [0, 0];
      this.moveDelta = null;
      this.dragPositions.clear();
      this.updateCursor();
      this.requestDraw();
      if (drag.moved && (delta[0] !== 0 || delta[1] !== 0)) {
        this.cb.onFeaturesMoved?.({ ids: drag.ids, deltaLat: delta[0], deltaLng: delta[1] });
      }
      this.refreshHoverAt(x, y);
      return;
    }

    if (drag.type === 'animals') {
      if (drag.moved) {
        // drop handling below
        const drop = this.latLngAt(x, y);
        const animalArea = this.animalAreaAt(drop[0], drop[1]);
        const anyFeature = this.featureAt(drop[0], drop[1]);
        const total = drag.ids.length;
        const moves = drag.ids.map((animalId, index) => {
          const [lat, lng] = total === 1 ? drop : spreadPosition(drop, index, total, 12);
          const move = { id: animalId, lat, lng };
          if (animalArea) {
            move.areaId = animalArea.id;
          } else if (!anyFeature) {
            move.areaId = null;
          }
          return move;
        });
        this.cb.onAnimalsMoved?.(moves);
      }
      this.updateCursor();
      this.requestDraw();
      return;
    }

    if (drag.type === 'pan') {
      this.updateCursor();
      this.requestDraw();
    }
  }

  zoomAt(x, y, delta) {
    const before = this.latLngAt(x, y);
    this.view.zoom = clamp(this.view.zoom + delta, MIN_ZOOM, MAX_ZOOM);
    const after = this.latLngAt(x, y);
    this.view.lat = clamp(this.view.lat + before[0] - after[0], -85, 85);
    this.view.lng += before[1] - after[1];
    this.clearHover();
    this.zooming = true;
    if (this.zoomTimer) clearTimeout(this.zoomTimer);
    this.zoomTimer = setTimeout(() => {
      this.zoomTimer = 0;
      this.zooming = false;
      this.requestDraw();
    }, 150);
    this.requestDraw();
  }

  onWheel(event) {
    event.preventDefault();
    const now = performance.now();
    const { x, y } = this.localPoint(event);
    const scale = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? 100 : 1;
    const delta = event.deltaY * scale;
    if (now - this.wheel.last > 180) this.wheel.delta = 0;
    this.wheel.last = now;
    if (this.wheel.delta && Math.sign(delta) !== Math.sign(this.wheel.delta)) this.wheel.delta = 0;
    this.wheel.delta += delta;
    if (now - this.wheel.at < WHEEL_ZOOM_COOLDOWN) return;
    if (Math.abs(this.wheel.delta) < WHEEL_ZOOM_STEP) return;
    this.zoomAt(x, y, this.wheel.delta < 0 ? 1 : -1);
    this.wheel.delta = 0;
    this.wheel.at = now;
  }

  /** A right-click asks the editor for a short list of actions on the item under it. */
  onContextMenu(event) {
    event.preventDefault();
    const { x, y } = this.localPoint(event);
    const latLng = this.latLngAt(x, y);
    const feature = this.featureAt(latLng[0], latLng[1]);
    this.cb.onContextMenu?.({
      clientX: event.clientX,
      clientY: event.clientY,
      featureId: feature ? feature.id : null,
    });
  }

  onDoubleClick(event) {
    if (this.drawMode()) {
      event.preventDefault();
      this.finishDraft();
      return;
    }

    if (!this.state.shapeEditing || this.state.selectedFeatureId === null || this.state.removingVertex) return;
    event.preventDefault();
    const { x, y } = this.localPoint(event);
    const vertex = this.hitVertex(x, y);
    if (vertex === null) return;
    this.removeVertexAt(vertex, x, y);
  }

  panByPixels(dx, dy) {
    const zoom = this.view.zoom;
    this.view.lng = xToLon(lonToX(this.view.lng, zoom) + dx, zoom);
    this.view.lat = clamp(yToLat(latToY(this.view.lat, zoom) + dy, zoom), -85, 85);
    this.clearHover();
    this.requestDraw();
  }

  onKeyDown(event) {
    // Ctrl+A selects every area and animal. Other key combinations belong to the browser.
    if ((event.key === 'a' || event.key === 'A') && (event.ctrlKey || event.metaKey)) {
      this.cb.onSelectAll?.();
      event.preventDefault();
      return;
    }
    // Ctrl+Z puts the newest change back. Ctrl+Shift+Z and Ctrl+Y put it forward again.
    if ((event.key === 'z' || event.key === 'Z') && (event.ctrlKey || event.metaKey)) {
      if (event.shiftKey) this.cb.onRedo?.();
      else this.cb.onUndo?.();
      event.preventDefault();
      return;
    }
    if ((event.key === 'y' || event.key === 'Y') && (event.ctrlKey || event.metaKey)) {
      this.cb.onRedo?.();
      event.preventDefault();
      return;
    }
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    const selectedEquipment = this.state.equipmentEditable && this.state.selectedEquipmentId
      ? (Array.isArray(this.state.equipment) ? this.state.equipment : [])
        .find((item) => Number(item.id) === Number(this.state.selectedEquipmentId))
      : null;
    const equipmentKey = selectedEquipment && !this.state.shapeEditing;
    if (equipmentKey && event.key.startsWith('Arrow')) {
      const metres = event.shiftKey ? 0.1 : 1;
      const dx = event.key === 'ArrowLeft' ? -metres : event.key === 'ArrowRight' ? metres : 0;
      const dy = event.key === 'ArrowUp' ? metres : event.key === 'ArrowDown' ? -metres : 0;
      if (dx || dy) {
        const mpp = Math.max(this.metresPerPixel(), 0.01);
        const [dLat, dLng] = this.latLngDelta(dx / mpp, -dy / mpp);
        this.cb.onEquipmentGeometry?.(selectedEquipment.id, {
          lat: Number((Number(selectedEquipment.lat) + dLat).toFixed(7)),
          lng: Number((Number(selectedEquipment.lng) + dLng).toFixed(7)),
        }, 'nudge');
      }
      event.preventDefault();
      return;
    }
    if (equipmentKey && ['q', 'Q', 'e', 'E'].includes(event.key)) {
      const delta = event.key.toLowerCase() === 'q' ? -5 : 5;
      let rotation = (Number(selectedEquipment.rotation_deg) || 0) + delta;
      rotation = ((rotation + 180) % 360 + 360) % 360 - 180;
      this.cb.onEquipmentGeometry?.(selectedEquipment.id, { rotation_deg: Math.round(rotation * 10) / 10 }, 'rotate');
      event.preventDefault();
      return;
    }
    if (equipmentKey && (event.key === 'Delete' || event.key === 'Backspace')) {
      this.cb.onDeleteEquipment?.(selectedEquipment.id);
      event.preventDefault();
      return;
    }
    const step = 80;
    // With a selection the arrow keys walk the items; with none they pan the map.
    const hasSelection = (this.state.selectedFeatureIds || []).length > 0
      || (this.state.selectedAnimalIds || []).length > 0;

    // Arrow keys nudge the chosen point. Shift gives a smaller step.
    if (this.state.shapeEditing && this.state.selectedVertex !== null && event.key.startsWith('Arrow')) {
      const stepMetres = event.shiftKey ? 0.1 : 1;
      const dx = event.key === 'ArrowLeft' ? -stepMetres : event.key === 'ArrowRight' ? stepMetres : 0;
      const dy = event.key === 'ArrowUp' ? stepMetres : event.key === 'ArrowDown' ? -stepMetres : 0;
      this.nudgeVertex(dx, dy);
      event.preventDefault();
      return;
    }

    // Shift and an arrow key moves the selection a little.
    if (hasSelection && event.shiftKey && event.key.startsWith('Arrow')) {
      const nudge = 12;
      const dx = event.key === 'ArrowLeft' ? -nudge : event.key === 'ArrowRight' ? nudge : 0;
      const dy = event.key === 'ArrowUp' ? -nudge : event.key === 'ArrowDown' ? nudge : 0;
      const [deltaLat, deltaLng] = this.latLngDelta(dx, dy);
      this.cb.onNudgeSelection?.({ deltaLat, deltaLng });
      event.preventDefault();
      return;
    }

    switch (event.key) {
      case 'Escape': {
        const hadPoint = this.tapVertex !== null || this.state.selectedVertices.length > 0;
        this.tapVertex = null;
        this.clearMeasure();
        if (hadPoint) {
          this.setSelectedVertices([]);
          event.preventDefault();
          event.stopPropagation();
        }
        return;
      }
      case 'ArrowLeft':
        if (hasSelection) { this.cb.onStepSelection?.(-1); break; }
        this.panByPixels(-step, 0); break;
      case 'ArrowRight':
        if (hasSelection) { this.cb.onStepSelection?.(1); break; }
        this.panByPixels(step, 0); break;
      case 'ArrowUp':
        if (hasSelection) { this.cb.onStepSelection?.(-1); break; }
        this.panByPixels(0, -step); break;
      case 'ArrowDown':
        if (hasSelection) { this.cb.onStepSelection?.(1); break; }
        this.panByPixels(0, step); break;
      case '+':
      case '=': this.zoomBy(1); break;
      case '-':
      case '_': this.zoomBy(-1); break;
      case '0': this.fitAll(); break;
      case 'n': this.cb.onStepSelection?.(1); break;
      case 'N': this.cb.onStepSelection?.(-1); break;
      case 'a': this.cb.onAddToSelection?.(); break;
      case 'A': this.cb.onSelectInView?.(); break;
      case 'l':
      case 'L': this.cb.onCycleLabelMode?.(); break;
      case 'Delete':
      case 'Backspace':
        if (this.state.shapeEditing && this.state.selectedVertices.length) {
          const indexes = [...this.state.selectedVertices];
          const point = this.liveGeometry?.[this.state.selectedVertex];
          if (point) {
            const screen = this.toScreen(point);
            this.removeVerticesAt(indexes, screen.x, screen.y);
          }
          break;
        }
        if (!hasSelection) return;
        this.cb.onDeleteSelection?.();
        break;
      default: return;
    }
    event.preventDefault();
  }

  /** Move the map centre to a point and keep the zoom. */
  centerOn(point) {
    if (!Array.isArray(point) || !Number.isFinite(point[0]) || !Number.isFinite(point[1])) return;
    this.view.lat = clamp(point[0], -85, 85);
    this.view.lng = point[1];
    this.clearHover();
    this.requestDraw();
  }

  /** Move the map centre to a point and zoom in close for point work. */
  zoomToPoint(point, zoom = 19) {
    this.view.lat = clamp(point[0], -85, 85);
    this.view.lng = point[1];
    this.view.zoom = clamp(zoom, MIN_ZOOM, MAX_ZOOM);
    this.clearHover();
    this.requestDraw();
  }

  getView() {
    return { ...this.view };
  }

  /** A PNG picture of the current map for the printable report. */
  snapshot() {
    this.draw();
    try {
      return this.canvas.toDataURL('image/png');
    } catch {
      this.skipTiles = true;
      try {
        this.draw();
        return this.canvas.toDataURL('image/png');
      } catch {
        return '';
      } finally {
        this.skipTiles = false;
        this.requestDraw();
      }
    }
  }

  setView(view) {
    if (!view) return;
    if (Number.isFinite(view.lat)) this.view.lat = clamp(view.lat, -85, 85);
    if (Number.isFinite(view.lng)) this.view.lng = view.lng;
    if (Number.isFinite(view.zoom)) this.view.zoom = clamp(view.zoom, MIN_ZOOM, MAX_ZOOM);
    this.clearHover();
    this.requestDraw();
  }
}
