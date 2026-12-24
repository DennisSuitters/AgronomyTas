import { escapeHtml } from './util.js';

function createNormalizer(points, padding = 20) {
  const lats = points.map((point) => point[0]);
  const lngs = points.map((point) => point[1]);
  const maxLat = Math.max(...lats);
  const minLat = Math.min(...lats);
  const maxLng = Math.max(...lngs);
  const minLng = Math.min(...lngs);
  const lngScale = Math.cos(((maxLat + minLat) / 2) * (Math.PI / 180)) || 1;
  const spanX = Math.max((maxLng - minLng) * lngScale, 1e-9);
  const spanY = Math.max(maxLat - minLat, 1e-9);
  const scale = (1024 - padding * 2) / Math.max(spanX, spanY);
  const width = Math.max(160, Math.round(spanX * scale + padding * 2));
  const height = Math.max(160, Math.round(spanY * scale + padding * 2));

  return {
    width,
    height,
    toXY(point) {
      return [
        (point[1] - minLng) * lngScale * scale + padding,
        (maxLat - point[0]) * scale + padding,
      ];
    },
  };
}

function pointsAttribute(points, normalizer) {
  return points
    .map((point) => {
      const [x, y] = normalizer.toXY(point);
      return `${x.toFixed(1)},${y.toFixed(1)}`;
    })
    .join(' ');
}

function latLngAttribute(points) {
  return points.map((point) => `${point[0].toFixed(7)},${point[1].toFixed(7)}`).join(' ');
}

function dashFor(fenceType) {
  switch (String(fenceType || '').toLowerCase()) {
    case 'electric': return '2 5';
    case 'barbed wire': return '7 3';
    case 'mesh': return '1 4';
    case 'hedge': return '10 4';
    default: return '';
  }
}

export function buildFeatureSvg(feature) {
  const normalizer = createNormalizer(feature.points);
  const isLine = feature.geometry_type === 'line';
  const safeName = escapeHtml(feature.name);
  const safeCategory = escapeHtml(feature.category);
  const safeCrop = escapeHtml(feature.crop_type || '');
  const safeFence = escapeHtml(feature.fence_type || '');
  const dash = isLine ? dashFor(feature.fence_type) : '';
  const shape = isLine
    ? `<polyline data-role="feature" data-latlng="${latLngAttribute(feature.points)}" points="${pointsAttribute(feature.points, normalizer)}" fill="none" stroke="${feature.color}" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"${dash ? ` stroke-dasharray="${dash}"` : ''} />`
    : `<polygon data-role="feature" data-latlng="${latLngAttribute(feature.points)}" points="${pointsAttribute(feature.points, normalizer)}" fill="${feature.color}" fill-opacity="0.32" stroke="${feature.color}" stroke-width="3" stroke-linejoin="round" />`;

  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${normalizer.width} ${normalizer.height}" width="${normalizer.width}" height="${normalizer.height}" data-crs="WGS84" data-category="${safeCategory}" data-geometry="${isLine ? 'line' : 'polygon'}" data-crop-type="${safeCrop}" data-fence-type="${safeFence}" data-feature-name="${safeName}">
  <title>${safeName}</title>
  ${shape}
</svg>
`;
}

/** One flat SVG with every area and fence. Coordinates stay in data-latlng. */
export function buildOverlaySvg(features) {
  const allPoints = features.flatMap((feature) => feature.points);
  if (!allPoints.length) {
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="100" height="100"></svg>';
  }

  const normalizer = createNormalizer(allPoints, 28);
  const groups = features
    .map((feature) => {
      const isLine = feature.geometry_type === 'line';
      const dash = isLine ? dashFor(feature.fence_type) : '';
      const shape = isLine
        ? `<polyline data-latlng="${latLngAttribute(feature.points)}" points="${pointsAttribute(feature.points, normalizer)}" fill="none" stroke="${feature.color}" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"${dash ? ` stroke-dasharray="${dash}"` : ''} />`
        : `<polygon data-latlng="${latLngAttribute(feature.points)}" points="${pointsAttribute(feature.points, normalizer)}" fill="${feature.color}" fill-opacity="0.3" stroke="${feature.color}" stroke-width="2.5" stroke-linejoin="round" />`;
      const summary = isLine
        ? `${feature.fence_type || 'Fence'} ${Math.round(feature.length_m)} m`
        : `${Math.round(feature.area_sqm)} m²`;
      return `  <g data-feature-id="${feature.id}" data-category="${escapeHtml(feature.category)}" data-geometry="${isLine ? 'line' : 'polygon'}" data-name="${escapeHtml(feature.name)}">
    <title>${escapeHtml(feature.name)} — ${escapeHtml(summary)}</title>
    ${shape}
  </g>`;
    })
    .join('\n');

  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${normalizer.width} ${normalizer.height}" width="${normalizer.width}" height="${normalizer.height}" data-crs="WGS84" data-generator="AgronomyTas">
  <title>Farm overlay</title>
${groups}
</svg>
`;
}
