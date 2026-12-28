const CATEGORY_COLORS = {
  pasture: '#8a9a5b',
  crop: '#c9a227',
  garden: '#a47148',
  tree: '#4f8a4b',
  building: '#6b7280',
  road: '#9096a1',
  fence: '#b06a2c',
  other: '#7c8794',
};

const CATEGORY_NAMES = Object.keys(CATEGORY_COLORS);
const MAX_FEATURES = 500;

function isLine(feature) {
  return feature.geometry_type === 'line';
}

function validColor(value) {
  return typeof value === 'string' && /^#[0-9a-fA-F]{6}$/.test(value);
}

function escapeXml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');
}

function lngLat(points, closeRing) {
  const ring = points.map((point) => [Number(point[1]), Number(point[0])]);
  if (closeRing && ring.length) {
    const first = ring[0];
    const last = ring[ring.length - 1];
    if (first[0] !== last[0] || first[1] !== last[1]) ring.push([first[0], first[1]]);
  }
  return ring;
}

function hasEnoughPoints(feature) {
  if (!Array.isArray(feature.points)) return false;
  return feature.points.length >= (isLine(feature) ? 2 : 3);
}

export function featuresToGeoJson(features) {
  const collection = {
    type: 'FeatureCollection',
    name: 'Farm overlay',
    generated: new Date().toISOString(),
    features: [],
  };

  for (const feature of Array.isArray(features) ? features : []) {
    if (!hasEnoughPoints(feature)) continue;
    const line = isLine(feature);
    collection.features.push({
      type: 'Feature',
      properties: {
        id: feature.id ?? null,
        name: feature.name || '',
        category: feature.category || (line ? 'fence' : 'other'),
        crop_type: feature.crop_type || '',
        fence_type: feature.fence_type || '',
        notes: feature.notes || '',
        color: feature.color || CATEGORY_COLORS[feature.category] || CATEGORY_COLORS.other,
      },
      geometry: line
        ? { type: 'LineString', coordinates: lngLat(feature.points, false) }
        : { type: 'Polygon', coordinates: [lngLat(feature.points, true)] },
    });
  }

  return JSON.stringify(collection, null, 2);
}

function coordinatesText(points, closeRing) {
  return lngLat(points, closeRing)
    .map(([lng, lat]) => `${lng},${lat},0`)
    .join(' ');
}

export function featuresToKml(features, farmName) {
  const placemarks = (Array.isArray(features) ? features : [])
    .filter(hasEnoughPoints)
    .map((feature) => {
      const line = isLine(feature);
      const details = [
        `Category: ${feature.category || (line ? 'fence' : 'other')}`,
        feature.crop_type ? `Crop, garden or tree type: ${feature.crop_type}` : '',
        feature.fence_type ? `Fence type: ${feature.fence_type}` : '',
        feature.notes ? `Notes: ${feature.notes}` : '',
      ].filter(Boolean);
      const geometry = line
        ? `<LineString><tessellate>1</tessellate><coordinates>${coordinatesText(feature.points, false)}</coordinates></LineString>`
        : `<Polygon><outerBoundaryIs><LinearRing><coordinates>${coordinatesText(feature.points, true)}</coordinates></LinearRing></outerBoundaryIs></Polygon>`;

      return `    <Placemark>
      <name>${escapeXml(feature.name)}</name>
      <description>${escapeXml(details.join('\n'))}</description>
      ${geometry}
    </Placemark>`;
    })
    .join('\n');

  return `<?xml version="1.0" encoding="UTF-8"?>
<kml xmlns="http://www.opengis.net/kml/2.2">
  <Document>
    <name>${escapeXml(farmName || 'Farm map')}</name>
${placemarks}
  </Document>
</kml>
`;
}

function ringArea(ring) {
  let total = 0;
  for (let i = 0; i < ring.length; i += 1) {
    const [x1, y1] = ring[i];
    const [x2, y2] = ring[(i + 1) % ring.length];
    total += x1 * y2 - x2 * y1;
  }
  return Math.abs(total / 2);
}

function geometryCandidates(geometry) {
  if (!geometry || typeof geometry !== 'object') return null;
  switch (geometry.type) {
    case 'Polygon':
      return Array.isArray(geometry.coordinates?.[0]) ? [geometry.coordinates[0]] : null;
    case 'MultiPolygon': {
      if (!Array.isArray(geometry.coordinates)) return null;
      const rings = geometry.coordinates
        .map((polygon) => (Array.isArray(polygon) ? polygon[0] : null))
        .filter((ring) => Array.isArray(ring) && ring.length);
      if (!rings.length) return null;
      return [rings.reduce((best, ring) => (ringArea(ring) > ringArea(best) ? ring : best))];
    }
    case 'LineString':
      return Array.isArray(geometry.coordinates) ? [geometry.coordinates] : null;
    case 'MultiLineString': {
      if (!Array.isArray(geometry.coordinates)) return null;
      const parts = geometry.coordinates.filter((part) => Array.isArray(part) && part.length);
      return parts.length ? [parts[0]] : null;
    }
    default:
      return null;
  }
}

function parseRing(ring, index, line) {
  const points = [];
  for (const pair of ring) {
    if (!Array.isArray(pair) || pair.length < 2) {
      return { error: `Feature ${index}: has an invalid coordinate.` };
    }
    const lng = Number(pair[0]);
    const lat = Number(pair[1]);
    if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) {
      return { error: `Feature ${index}: has an invalid coordinate.` };
    }
    points.push([lat, lng]);
  }

  while (points.length > 1) {
    const first = points[0];
    const last = points[points.length - 1];
    if (first[0] !== last[0] || first[1] !== last[1]) break;
    points.pop();
  }

  const minimum = line ? 2 : 3;
  if (points.length < minimum) {
    return { error: `Feature ${index}: needs at least ${minimum} points.` };
  }
  return { points };
}

export function parseGeoJsonFeatures(text) {
  let source;
  try {
    source = JSON.parse(String(text ?? ''));
  } catch {
    return { features: [], errors: ['This is not a valid GeoJSON file.'] };
  }

  let items = [];
  if (Array.isArray(source)) {
    items = source;
  } else if (source && source.type === 'FeatureCollection' && Array.isArray(source.features)) {
    items = source.features;
  } else if (source && source.type === 'Feature') {
    items = [source];
  } else if (source && typeof source.type === 'string' && geometryCandidates(source)) {
    items = [{ type: 'Feature', geometry: source, properties: {} }];
  } else {
    return { features: [], errors: ['This is not a valid GeoJSON file.'] };
  }

  const features = [];
  const errors = [];

  for (let offset = 0; offset < items.length; offset += 1) {
    const index = offset + 1;
    if (features.length >= MAX_FEATURES) {
      errors.push(`Only the first ${MAX_FEATURES} features were read.`);
      break;
    }

    const item = items[offset];
    const geometry = item && item.type === 'Feature' ? item.geometry : item;
    const candidates = geometryCandidates(geometry);
    if (!candidates) {
      errors.push(`Feature ${index}: has an unsupported geometry type.`);
      continue;
    }

    const line = geometry.type === 'LineString' || geometry.type === 'MultiLineString';
    const parsed = parseRing(candidates[0], index, line);
    if (parsed.error) {
      errors.push(parsed.error);
      continue;
    }

    const properties = (item && item.properties) || {};
    const rawCategory = String(properties.category ?? '').trim().toLowerCase();
    const category = CATEGORY_NAMES.includes(rawCategory) ? rawCategory : line ? 'fence' : 'other';
    const name = String(properties.name ?? '').trim() || `Area ${index}`;
    const color = validColor(properties.color) ? properties.color : CATEGORY_COLORS[category];

    features.push({
      name: name.slice(0, 120),
      category,
      crop_type: ['crop', 'garden', 'tree'].includes(category)
        ? String(properties.crop_type ?? '').trim().slice(0, 60)
        : '',
      fence_type: String(properties.fence_type ?? '').trim().slice(0, 60),
      color,
      notes: String(properties.notes ?? '').trim().slice(0, 2000),
      points: parsed.points,
    });
  }

  return { features, errors };
}

export function backupToJson(payload) {
  return JSON.stringify(
    {
      format: 'farm-map-backup',
      version: 1,
      exported: new Date().toISOString(),
      farm: payload?.farm ?? '',
      features: payload?.features ?? [],
      animals: payload?.animals ?? [],
      records: payload?.records ?? [],
      photos: payload?.photos ?? [],
    },
    null,
    2,
  );
}

export function parseBackup(text) {
  let source;
  try {
    source = JSON.parse(String(text ?? ''));
  } catch {
    return { payload: null, errors: ['This is not a valid backup file.'] };
  }

  if (!source || typeof source !== 'object' || Array.isArray(source)) {
    return { payload: null, errors: ['This is not a valid backup file.'] };
  }
  if (!Array.isArray(source.features) || !Array.isArray(source.animals)) {
    return {
      payload: null,
      errors: ['The backup needs a features list and an animals list.'],
    };
  }

  const errors = [];
  source.animals.forEach((animal, index) => {
    if (!animal || String(animal.eid ?? '').trim() === '') {
      errors.push(`Animal ${index + 1} has no eID.`);
    }
  });

  return {
    payload: {
      farm: source.farm ?? '',
      features: source.features,
      animals: source.animals,
      records: Array.isArray(source.records) ? source.records : [],
      photos: Array.isArray(source.photos) ? source.photos : [],
    },
    errors,
  };
}
