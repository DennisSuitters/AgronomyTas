export const EARTH_RADIUS = 6378137;

export const CATEGORIES = {
  pasture: { label: 'Pasture', color: '#8a9a5b', icon: 'pasture' },
  crop: { label: 'Crop', color: '#c9a227', icon: 'crop' },
  garden: { label: 'Garden', color: '#a47148', icon: 'garden' },
  tree: { label: 'Tree or shrub', color: '#4f8a4b', icon: 'tree' },
  building: { label: 'Building', color: '#6b7280', icon: 'building' },
  road: { label: 'Road area', color: '#9096a1', icon: 'road' },
  fence: { label: 'Fence', color: '#b06a2c', icon: 'fence' },
  other: { label: 'Other area', color: '#7c8794', icon: 'other' },
  water: { label: 'Water supply', color: '#2f7ab8', icon: 'water' },
  structure: { label: 'Farm structure', color: '#8a6f52', icon: 'structure' },
  irrigator: { label: 'Irrigator', color: '#0f8b8d', icon: 'irrigator' },
};

export const ASSET_TYPES = [
  'Mains water', 'Water tank', 'Dam', 'Bore', 'Trough', 'Pump', 'Pipe', 'Creek',
  'Shed', 'Sprinkler', 'Drip line', 'Pivot', 'Gun', 'Hose reel', 'Other',
];
export const WATER_SUPPLY_TYPES = ['Mains water', 'Water tank', 'Dam', 'Bore', 'Trough', 'Pump', 'Pipe', 'Creek', 'Other'];
export const IRRIGATOR_TYPES = ['Sprinkler', 'Drip line', 'Pivot', 'Gun', 'Hose reel', 'Other'];
export const STRUCTURE_TYPES = ['Shed', 'Trough', 'Pump', 'Pipe', 'Other'];
export const IRRIGATION_TYPES = [
  'Hand watering', 'Drip', 'Soaker hose', 'Micro-sprinkler', 'Sprinkler', 'Subsurface drip',
  'Pivot', 'Flood', 'Hose reel', 'Olla', 'Wick', 'Other',
];
export const WATER_SOURCE_TYPES = [
  'Mains water', 'Water tank', 'Rainwater tank', 'Dam', 'Bore', 'Creek', 'Greywater', 'Other',
];
export const BED_TYPES = [
  'Raised bed', 'In-ground bed', 'Wicking bed', 'Container', 'No-dig bed',
  'Hugelkultur bed', 'Greenhouse bed', 'Other',
];
export const BED_MATERIALS = ['Timber', 'Metal', 'Brick', 'Concrete', 'Plastic', 'Stone', 'Other'];
export const SUN_EXPOSURES = ['Full sun', 'Part shade', 'Full shade'];
export const SOIL_TYPES = [
  'Loam', 'Sandy loam', 'Sandy', 'Clay loam', 'Clay', 'Silt', 'Chalk', 'Potting mix', 'Other',
];
export const MULCH_TYPES = [
  'None', 'Straw', 'Wood chips', 'Bark', 'Compost', 'Grass clippings', 'Leaves', 'Gravel', 'Plastic', 'Other',
];
export const ENCLOSURE_TYPES = [
  'None', 'Greenhouse', 'Poly tunnel', 'Shade house', 'Bird netting', 'Insect netting',
  'Cage', 'Cold frame', 'Cloche', 'High tunnel', 'Other',
];
export const FROST_PROTECTION = [
  'None', 'Frost cloth', 'Shade cloth', 'Mulch', 'Cloche', 'Cold frame', 'Greenhouse', 'Other',
];
export const GARDEN_STATUSES = [
  ['planted', 'Planted'], ['growing', 'Growing'], ['resting', 'Resting'], ['fallow', 'Fallow'],
];
export const GARDEN_BED_PRESETS = [
  {
    id: 'raised-standard', label: 'Raised bed 1.2 × 2.4 m', width_m: 1.2, length_m: 2.4,
    bed_type: 'Raised bed', bed_height_cm: 30, bed_material: 'Timber', sun_exposure: 'Full sun',
    soil_type: 'Loam', soil_ph: 6.5, mulch: 'Compost', enclosure_type: 'None',
    frost_protection: 'None', garden_status: 'fallow',
  },
  {
    id: 'raised-long', label: 'Raised bed 1.2 × 3.0 m', width_m: 1.2, length_m: 3.0,
    bed_type: 'Raised bed', bed_height_cm: 30, bed_material: 'Timber', sun_exposure: 'Full sun',
    soil_type: 'Loam', soil_ph: 6.5, mulch: 'Compost', enclosure_type: 'None',
    frost_protection: 'None', garden_status: 'fallow',
  },
  {
    id: 'raised-square', label: 'Square bed 1.2 × 1.2 m', width_m: 1.2, length_m: 1.2,
    bed_type: 'Raised bed', bed_height_cm: 30, bed_material: 'Timber', sun_exposure: 'Full sun',
    soil_type: 'Loam', soil_ph: 6.5, mulch: 'Compost', enclosure_type: 'None',
    frost_protection: 'None', garden_status: 'fallow',
  },
  {
    id: 'inground-row', label: 'In-ground row 0.9 × 3.0 m', width_m: 0.9, length_m: 3.0,
    bed_type: 'In-ground bed', bed_height_cm: 0, bed_material: '', sun_exposure: 'Full sun',
    soil_type: 'Loam', soil_ph: 6.5, mulch: 'Straw', enclosure_type: 'None',
    frost_protection: 'None', garden_status: 'fallow',
  },
  {
    id: 'wicking', label: 'Wicking bed 1.2 × 1.8 m', width_m: 1.2, length_m: 1.8,
    bed_type: 'Wicking bed', bed_height_cm: 45, bed_material: 'Timber', sun_exposure: 'Full sun',
    soil_type: 'Loam', soil_ph: 6.5, mulch: 'Compost', enclosure_type: 'None',
    frost_protection: 'None', garden_status: 'fallow',
  },
  {
    id: 'no-dig', label: 'No-dig bed 1.2 × 2.4 m', width_m: 1.2, length_m: 2.4,
    bed_type: 'No-dig bed', bed_height_cm: 20, bed_material: '', sun_exposure: 'Full sun',
    soil_type: 'Loam', soil_ph: 6.5, mulch: 'Compost', enclosure_type: 'None',
    frost_protection: 'None', garden_status: 'fallow',
  },
  {
    id: 'container', label: 'Container 0.6 × 0.6 m', width_m: 0.6, length_m: 0.6,
    bed_type: 'Container', bed_height_cm: 40, bed_material: 'Plastic', sun_exposure: 'Part shade',
    soil_type: 'Potting mix', soil_ph: 6.5, mulch: 'None', enclosure_type: 'None',
    frost_protection: 'None', garden_status: 'fallow',
  },
];
export const AREA_CATEGORIES = ['pasture', 'crop', 'garden', 'other'];
export const ASSET_CATEGORIES = ['water', 'structure', 'building', 'irrigator'];

export const ANIMAL_CATEGORIES = ['pasture', 'crop', 'garden', 'other'];

export const CROP_GROUPS = [
  {
    key: 'crops', label: 'Crops',
    types: ['Grass', 'Clover', 'Lucerne', 'Oats', 'Wheat', 'Barley', 'Canola'],
  },
  {
    key: 'vegetables', label: 'Vegetables',
    types: [
      'Vegetables',
      'Beans',
      'Beetroot',
      'Broad beans',
      'Broccoli',
      'Cabbage',
      'Capsicum',
      'Carrots',
      'Cauliflower',
      'Celery',
      'Chilli',
      'Cucumber',
      'Eggplant',
      'Garlic',
      'Herbs',
      'Kale',
      'Leek',
      'Lettuce',
      'Onions',
      'Peas',
      'Potatoes',
      'Pumpkin',
      'Radish',
      'Rocket',
      'Spinach',
      'Spring onion',
      'Sweet corn',
      'Sweet potato',
      'Tomatoes',
      'Turnip',
      'Zucchini',
    ],
  },
  {
    key: 'herbs', label: 'Herbs',
    types: [
      'Basil', 'Chives', 'Coriander', 'Dill', 'Lemongrass', 'Marjoram',
      'Mint', 'Oregano', 'Parsley', 'Rosemary', 'Sage', 'Thyme',
    ],
  },
  {
    key: 'fruit', label: 'Fruit',
    types: [
      'Fruit trees',
      'Apples',
      'Apricots',
      'Avocado',
      'Blackberries',
      'Blueberries',
      'Cherries',
      'Figs',
      'Grapes',
      'Lemons',
      'Mango',
      'Nectarines',
      'Oranges',
      'Peaches',
      'Pears',
      'Plums',
      'Raspberries',
      'Rhubarb',
      'Strawberries',
    ],
  },
  {
    key: 'flowers', label: 'Flowers and natives',
    types: [
      'Lavender', 'Marigold', 'Sunflower', 'Roses', 'Nasturtium',
      'Tulips', 'Daffodils', 'Dahlias', 'Petunias', 'Geraniums', 'Begonias',
      'Hydrangeas', 'Chrysanthemums', 'Poppies', 'Peonies', 'Irises',
      'Camellias', 'Azaleas', 'Gardenias', 'Agapanthus', 'Ornamental grasses', 'Ferns',
      'Grevillea', 'Kangaroo paw', 'Native shrubs', 'Tea tree', 'Wattles',
    ],
  },
  {
    key: 'trees-shrubs', label: 'Trees and shrubs',
    types: [
      'Trees', 'Shrubs', 'Ornamental trees', 'Ornamental shrubs', 'Hedges',
      'Maple', 'Birch', 'Magnolia', 'Crepe myrtle', 'Bottlebrush', 'Frangipani',
      'Olive', 'Boxwood', 'Photinia', 'Viburnum', 'Nandina', 'Loropetalum', 'Hebe',
    ],
  },
  {
    key: 'cover-crops', label: 'Cover crops',
    types: [
      'Buckwheat', 'Comfrey', 'Mustard', 'Rye', 'Vetch', 'Green manure',
    ],
  },
];

export const CROP_TYPES = [...CROP_GROUPS.flatMap((group) => group.types), 'Other'];

export const FENCE_TYPES = [
  'Electric',
  'Barbed wire',
  'Wallaby mesh',
  'Garden bed',
  'Custom',
];

export const HEALTH = {
  healthy: { label: 'Healthy', color: '#3a8f5f' },
  watch: { label: 'Watch', color: '#c28a1d' },
  sick: { label: 'Sick', color: '#c94a3f' },
  treatment: { label: 'Treatment', color: '#7a5cc9' },
};

export function categoryInfo(category) {
  return CATEGORIES[category] || CATEGORIES.other;
}

export function categoryLabel(category) {
  return categoryInfo(category).label;
}

export function categoryIcon(category) {
  return categoryInfo(category).icon;
}

export function categoryColor(category) {
  return categoryInfo(category).color;
}

export function isAnimalArea(feature) {
  return Boolean(feature) && ANIMAL_CATEGORIES.includes(feature.category) && feature.geometry_type !== 'line';
}

/** Spherical polygon area in square metres. Points are [lat, lng]. */
export function polygonAreaSqm(points) {
  if (!Array.isArray(points) || points.length < 3) return 0;
  let sum = 0;
  for (let i = 0; i < points.length; i += 1) {
    const [lat1, lng1] = points[i];
    const [lat2, lng2] = points[(i + 1) % points.length];
    sum +=
      ((lng2 - lng1) * Math.PI) / 180 *
      (2 + Math.sin((lat1 * Math.PI) / 180) + Math.sin((lat2 * Math.PI) / 180));
  }
  return Math.abs((sum * EARTH_RADIUS * EARTH_RADIUS) / 2);
}

/** Great-circle length of a polyline in metres. */
export function polylineLengthM(points) {
  if (!Array.isArray(points) || points.length < 2) return 0;
  let total = 0;
  for (let i = 1; i < points.length; i += 1) {
    const [lat1, lng1] = points[i - 1];
    const [lat2, lng2] = points[i];
    const dLat = ((lat2 - lat1) * Math.PI) / 180;
    const dLng = ((lng2 - lng1) * Math.PI) / 180;
    const a =
      Math.sin(dLat / 2) ** 2 +
      Math.cos((lat1 * Math.PI) / 180) * Math.cos((lat2 * Math.PI) / 180) * Math.sin(dLng / 2) ** 2;
    total += EARTH_RADIUS * 2 * Math.asin(Math.min(1, Math.sqrt(a)));
  }
  return total;
}

export function circlePoints(lat, lng, radiusMetres, steps = 24) {
  const radius = Math.max(0.05, Number(radiusMetres) || 0);
  const count = Math.max(8, Math.min(64, Math.round(Number(steps) || 24)));
  const cosLat = Math.max(Math.cos((lat * Math.PI) / 180), 0.01);
  const dLat = radius / (EARTH_RADIUS * Math.PI / 180);
  const dLng = radius / (EARTH_RADIUS * Math.PI / 180 * cosLat);
  return Array.from({ length: count }, (_, index) => {
    const angle = (index / count) * Math.PI * 2;
    return [lat + Math.cos(angle) * dLat, lng + Math.sin(angle) * dLng];
  });
}

/** Mean radius in metres of a tree or shrub canopy from its points. */
export function circleRadiusMetres(points) {
  if (!Array.isArray(points) || points.length < 3) return 0;
  const [lat, lng] = polygonCentroid(points);
  const cosLat = Math.max(Math.cos((lat * Math.PI) / 180), 0.01);
  let total = 0;
  for (const point of points) {
    const north = (Number(point[0]) - lat) * (EARTH_RADIUS * Math.PI / 180);
    const east = (Number(point[1]) - lng) * (EARTH_RADIUS * Math.PI / 180 * cosLat);
    total += Math.hypot(north, east);
  }
  return total / points.length;
}

export function isTreeFeature(feature) {
  return Boolean(feature) && feature.category === 'tree' && feature.geometry_type !== 'line';
}

export function polygonCentroid(points) {
  if (!points.length) return [0, 0];
  let lat = 0;
  let lng = 0;
  for (const [pointLat, pointLng] of points) {
    lat += pointLat;
    lng += pointLng;
  }
  return [lat / points.length, lng / points.length];
}

/** The full length round an area, in metres. */
export function perimeterM(points) {
  if (!Array.isArray(points) || points.length < 3) return 0;
  return polylineLengthM([...points, points[0]]);
}

/** Rotate points about their centre. A positive angle turns clockwise on the ground. */
export function rotatePoints(points, degrees) {
  if (!Array.isArray(points) || points.length < 2) return points;
  const centre = polygonCentroid(points);
  const perLng = metresPerLng(centre[0]);
  const perLat = 110540;
  const angle = (degrees * Math.PI) / 180;
  const cos = Math.cos(angle);
  const sin = Math.sin(angle);
  return points.map(([lat, lng]) => {
    const x = (lng - centre[1]) * perLng;
    const y = (lat - centre[0]) * perLat;
    return [
      centre[0] + (x * sin + y * cos) / perLat,
      centre[1] + (x * cos - y * sin) / perLng,
    ];
  });
}

export function lineMidpoint(points) {
  if (!points.length) return [0, 0];
  if (points.length === 1) return points[0];
  const mid = (points.length - 1) / 2;
  const low = Math.floor(mid);
  const high = Math.ceil(mid);
  if (low === high) return points[low];
  const t = mid - low;
  return [
    points[low][0] + (points[high][0] - points[low][0]) * t,
    points[low][1] + (points[high][1] - points[low][1]) * t,
  ];
}

export function pointInPolygon(lat, lng, points) {
  let inside = false;
  for (let i = 0, j = points.length - 1; i < points.length; j = i, i += 1) {
    const [latI, lngI] = points[i];
    const [latJ, lngJ] = points[j];
    const crosses = lngI > lng !== lngJ > lng;
    if (crosses && lat < ((latJ - latI) * (lng - lngI)) / (lngJ - lngI) + latI) {
      inside = !inside;
    }
  }
  return inside;
}

export const AREA_UNITS = {
  acres: { label: 'Acres', short: 'ac', sqm: 4046.8564224, decimals: 2 },
  hectares: { label: 'Hectares', short: 'ha', sqm: 10000, decimals: 2 },
  sqm: { label: 'Square metres', short: 'm²', sqm: 1, decimals: 0 },
};

export const DISTANCE_UNITS = {
  m: { label: 'Metres', short: 'm' },
  ft: { label: 'Feet', short: 'ft' },
};

let activeAreaUnit = 'acres';
let activeDistanceUnit = 'm';

export function setDistanceUnit(unit) {
  if (Object.hasOwn(DISTANCE_UNITS, unit)) activeDistanceUnit = unit;
  return activeDistanceUnit;
}

export function distanceUnitSymbol(unit = activeDistanceUnit) {
  return (Object.hasOwn(DISTANCE_UNITS, unit) ? DISTANCE_UNITS[unit] : DISTANCE_UNITS.m).short;
}

export function setAreaUnit(unit) {
  if (Object.hasOwn(AREA_UNITS, unit)) activeAreaUnit = unit;
  return activeAreaUnit;
}

export function areaUnitInfo(unit = activeAreaUnit) {
  return Object.hasOwn(AREA_UNITS, unit) ? AREA_UNITS[unit] : AREA_UNITS.acres;
}

export function areaUnitToSqm(value, unit = activeAreaUnit) {
  const info = areaUnitInfo(unit);
  const number = Number(value);
  return Number.isFinite(number) && number > 0 ? number * info.sqm : 0;
}

export function formatAreaValue(sqm, unit = activeAreaUnit) {
  const info = areaUnitInfo(unit);
  const value = Number.isFinite(sqm) && sqm > 0 ? sqm / info.sqm : 0;
  if (value <= 0) return '0';
  if (info.decimals === 0) {
    // Small areas read better with two decimals: a garden bed is 3.00 m².
    return value < 100
      ? value.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
      : Math.round(value).toLocaleString();
  }
  return value.toLocaleString(undefined, {
    minimumFractionDigits: 2,
    maximumFractionDigits: value < 0.1 ? 3 : 2,
  });
}

export function formatArea(sqm, unit = activeAreaUnit) {
  const info = areaUnitInfo(unit);
  return `${formatAreaValue(sqm, unit)} ${info.short}`;
}

const SMALL_AREA_SQM = 404.68564224;

/**
 * A small area in the chosen unit, with square metres in brackets.
 * Small garden beds and buildings read better with a second, smaller unit.
 */
export function formatAreaAuto(sqm, unit = activeAreaUnit) {
  if (!(sqm > 0)) return formatArea(sqm, unit);
  if (unit === 'sqm') return formatArea(sqm, 'sqm');
  // A garden bed reads best in square metres alone.
  if (sqm < 100) return formatArea(sqm, 'sqm');
  if (sqm >= SMALL_AREA_SQM) return formatArea(sqm, unit);
  return `${formatArea(sqm, unit)} (${formatArea(sqm, 'sqm')})`;
}

export function formatLength(metres, unit = activeDistanceUnit) {
  if (!Number.isFinite(metres) || metres <= 0) return `0 ${distanceUnitSymbol(unit)}`;
  if (distanceUnitSymbol(unit) === 'ft') {
    const feet = metres * 3.280839895;
    if (feet < 1) return `${(feet * 12).toFixed(2)} in`;
    return feet >= 5280
      ? `${(feet / 5280).toFixed(2)} mi`
      : `${Math.round(feet).toLocaleString()} ft`;
  }
  if (metres >= 1000) return `${(metres / 1000).toFixed(2)} km`;
  // Under one metre the length reads in centimetres, for garden beds.
  if (metres < 1) return `${(metres * 100).toFixed(2)} cm`;
  return `${Math.round(metres).toLocaleString()} m`;
}

export function areaUnitSymbol(unit = activeAreaUnit) {
  return areaUnitInfo(unit).short;
}

export function featureDetail(feature) {
  const category = categoryLabel(feature.category);
  if (feature.geometry_type === 'line') {
    return `${feature.fence_type || 'Fence'} · ${formatLength(feature.length_m)}`;
  }
  const fence = feature.fence_type ? ` · ${feature.fence_type}` : '';
  if (ASSET_CATEGORIES.includes(feature.category)) {
    const asset = feature.category === 'water' && feature.asset_type === 'Tank'
      ? 'Water tank'
      : feature.asset_type;
    if (asset) return `${asset} · ${formatAreaAuto(feature.area_sqm)}${fence}`;
  }
  const watering = [
    feature.irrigation_type ? `${feature.irrigation_type} irrigation` : '',
    feature.water_supply_type || '',
  ].filter(Boolean);
  const water = watering.length ? ` · ${watering.join(' · ')}` : '';
  if (feature.category === 'crop') {
    return `Crop${feature.crop_type ? ` · ${feature.crop_type}` : ''} · ${formatAreaAuto(feature.area_sqm)}${water}${fence}`;
  }
  if (feature.category === 'garden') {
    return `Garden${feature.crop_type ? ` · ${feature.crop_type}` : ''} · ${formatAreaAuto(feature.area_sqm)}${water}${fence}`;
  }
  if (feature.category === 'tree') {
    return `Tree or shrub${feature.crop_type ? ` · ${feature.crop_type}` : ''} · ${formatAreaAuto(feature.area_sqm)}`;
  }
  return `${category} · ${formatAreaAuto(feature.area_sqm)}${water}${fence}`;
}

export function featureMeasure(feature) {
  return feature.geometry_type === 'line' ? formatLength(feature.length_m) : formatArea(feature.area_sqm);
}

export function healthColor(health) {
  return (HEALTH[health] || HEALTH.healthy).color;
}

export function healthLabel(health) {
  return (HEALTH[health] || HEALTH.healthy).label;
}

export function fenceDash(fenceType) {
  switch (String(fenceType || '').toLowerCase()) {
    case 'electric': return [2, 5];
    case 'barbed wire': return [7, 3];
    case 'mesh':
    case 'wallaby mesh': return [1, 4];
    case 'hedge': return [10, 4];
    default: return [];
  }
}

export function spreadPosition(center, index, total, radiusMetres = 22) {
  if (total <= 1) return [center[0], center[1]];
  const angle = (Math.PI * 2 * index) / total - Math.PI / 2;
  const dLat = (Math.cos(angle) * radiusMetres) / 111320;
  const dLng = (Math.sin(angle) * radiusMetres) / (111320 * Math.max(Math.cos((center[0] * Math.PI) / 180), 0.01));
  return [center[0] + dLat, center[1] + dLng];
}

/** The metres per degree of longitude at this latitude. */
export function metresPerLng(lat) {
  return 111320 * Math.cos((lat * Math.PI) / 180);
}

/** The length of an edge in metres and its direction, clockwise from north. */
export function edgeLengthAndBearing(from, to) {
  const plane = localPlane([from]);
  const [east, north] = plane.toLocal(to);
  return {
    length: Math.hypot(east, north),
    bearing: ((Math.atan2(east, north) * 180) / Math.PI + 360) % 360,
  };
}

/** The point at a distance and direction from a start point. */
export function pointAtEdge(from, lengthMetres, bearingDegrees) {
  const plane = localPlane([from]);
  const radians = (Number(bearingDegrees) * Math.PI) / 180;
  const length = Number(lengthMetres);
  return plane.toLatLng([length * Math.sin(radians), length * Math.cos(radians)]);
}

/** A copy of the points with the chosen points moved north and east in metres. */
export function movePointsByOffset(points, indexes, northMetres, eastMetres) {
  if (!Array.isArray(points) || !points.length) return [];
  const chosen = new Set(Array.isArray(indexes) ? indexes : []);
  const plane = localPlane(points);
  const north = Number(northMetres) || 0;
  const east = Number(eastMetres) || 0;
  return points.map((point, index) => {
    if (!chosen.has(index)) return [point[0], point[1]];
    const [x, y] = plane.toLocal(point);
    return plane.toLatLng([x + east, y + north]);
  });
}

/** A four point area made into a rectangle with the same centre and first edge direction. */
export function resizeRectangle(points, widthMetres, heightMetres) {
  if (!Array.isArray(points) || points.length !== 4) return points;
  const width = Number(widthMetres);
  const height = Number(heightMetres);
  if (!Number.isFinite(width) || !Number.isFinite(height) || width <= 0 || height <= 0) return points;
  const plane = localPlane(points);
  const xy = points.map(plane.toLocal);
  const cx = xy.reduce((sum, point) => sum + point[0], 0) / 4;
  const cy = xy.reduce((sum, point) => sum + point[1], 0) / 4;
  let ux = xy[1][0] - xy[0][0];
  let uy = xy[1][1] - xy[0][1];
  const firstLength = Math.hypot(ux, uy);
  if (firstLength < 1e-9) {
    ux = 1;
    uy = 0;
  } else {
    ux /= firstLength;
    uy /= firstLength;
  }
  let vx = -uy;
  let vy = ux;
  if ((xy[3][0] - xy[0][0]) * vx + (xy[3][1] - xy[0][1]) * vy < 0) {
    vx = -vx;
    vy = -vy;
  }
  const halfWidth = width / 2;
  const halfHeight = height / 2;
  return [
    [cx - ux * halfWidth - vx * halfHeight, cy - uy * halfWidth - vy * halfHeight],
    [cx + ux * halfWidth - vx * halfHeight, cy + uy * halfWidth - vy * halfHeight],
    [cx + ux * halfWidth + vx * halfHeight, cy + uy * halfWidth + vy * halfHeight],
    [cx - ux * halfWidth + vx * halfHeight, cy - uy * halfWidth + vy * halfHeight],
  ].map(plane.toLatLng);
}

function pointsBBox(points) {
  let minLat = Infinity;
  let maxLat = -Infinity;
  let minLng = Infinity;
  let maxLng = -Infinity;
  for (const [lat, lng] of points) {
    if (lat < minLat) minLat = lat;
    if (lat > maxLat) maxLat = lat;
    if (lng < minLng) minLng = lng;
    if (lng > maxLng) maxLng = lng;
  }
  return { minLat, maxLat, minLng, maxLng };
}

function boxesOverlap(a, b, pad = 0) {
  return a.minLat <= b.maxLat + pad && a.maxLat >= b.minLat - pad
    && a.minLng <= b.maxLng + pad && a.maxLng >= b.minLng - pad;
}

/** Matching vertices of edges that two shapes share. */
export function sharedEdgeLinks(pointsA, ringA, pointsB, ringB, toleranceMetres = 0.05) {
  if (!Array.isArray(pointsA) || !Array.isArray(pointsB) || pointsA.length < 2 || pointsB.length < 2) return [];
  const pad = toleranceMetres / 110000 + 1e-12;
  if (!boxesOverlap(pointsBBox(pointsA), pointsBBox(pointsB), pad)) return [];
  const plane = localPlane(pointsA);
  const a = pointsA.map(plane.toLocal);
  const b = pointsB.map(plane.toLocal);
  const near = (p, q) => Math.hypot(p[0] - q[0], p[1] - q[1]) <= toleranceMetres;
  const links = new Map();
  const edgesA = ringA ? a.length : a.length - 1;
  const edgesB = ringB ? b.length : b.length - 1;
  for (let i = 0; i < edgesA; i += 1) {
    const a1 = a[i];
    const a2 = a[(i + 1) % a.length];
    for (let j = 0; j < edgesB; j += 1) {
      const b1 = b[j];
      const b2 = b[(j + 1) % b.length];
      if (near(a1, b1) && near(a2, b2)) {
        links.set(i, j);
        links.set((i + 1) % a.length, (j + 1) % b.length);
      } else if (near(a1, b2) && near(a2, b1)) {
        links.set(i, (j + 1) % b.length);
        links.set((i + 1) % a.length, j);
      }
    }
  }
  // Also link single points that share the same place, so a shared corner
  // moves with its neighbour even when the two shapes do not share a whole edge.
  const usedA = new Set(links.keys());
  const usedB = new Set(links.values());
  for (let i = 0; i < a.length; i += 1) {
    if (usedA.has(i)) continue;
    for (let j = 0; j < b.length; j += 1) {
      if (usedB.has(j)) continue;
      if (!near(a[i], b[j])) continue;
      links.set(i, j);
      usedA.add(i);
      usedB.add(j);
      break;
    }
  }
  return [...links.entries()]
    .map(([aIndex, bIndex]) => ({ a: aIndex, b: bIndex }))
    .sort((left, right) => left.a - right.a);
}

/**
 * Add matching points to two touching shapes so their shared edges line up.
 * A vertex of one shape that lies on an edge of the other shape is added to
 * that edge, then near-equal corners are set to the same place.
 * It returns { a, b, changed }.
 */
export function healSharedRings(pointsA, ringA, pointsB, ringB, toleranceMetres = 0.3) {
  if (!Array.isArray(pointsA) || !Array.isArray(pointsB) || pointsA.length < 2 || pointsB.length < 2) {
    return { a: pointsA, b: pointsB, changed: false };
  }
  const pad = (toleranceMetres * 2) / 110000 + 1e-12;
  if (!boxesOverlap(pointsBBox(pointsA), pointsBBox(pointsB), pad)) {
    return { a: pointsA, b: pointsB, changed: false };
  }
  const plane = localPlane(pointsA);
  const aXy = pointsA.map(plane.toLocal);
  const bXy = pointsB.map(plane.toLocal);
  const insertOnEdges = (own, other, ring) => {
    const edges = ring ? own.length : own.length - 1;
    const out = [];
    const used = new Set();
    for (let i = 0; i < edges; i += 1) {
      const from = own[i];
      const to = own[(i + 1) % own.length];
      out.push([from[0], from[1]]);
      const dx = to[0] - from[0];
      const dy = to[1] - from[1];
      const len2 = dx * dx + dy * dy;
      if (len2 < 1e-9) continue;
      const hits = [];
      for (let j = 0; j < other.length; j += 1) {
        if (used.has(j)) continue;
        const point = other[j];
        const t = ((point[0] - from[0]) * dx + (point[1] - from[1]) * dy) / len2;
        if (t < 0.02 || t > 0.98) continue;
        const dist = Math.hypot(point[0] - (from[0] + dx * t), point[1] - (from[1] + dy * t));
        if (dist <= toleranceMetres) hits.push({ t, j, point: [point[0], point[1]] });
      }
      hits.sort((left, right) => left.t - right.t);
      for (const hit of hits) {
        if (used.has(hit.j)) continue;
        used.add(hit.j);
        out.push(hit.point);
      }
    }
    return out;
  };
  let nextA = insertOnEdges(aXy, bXy, ringA);
  let nextB = insertOnEdges(bXy, aXy, ringB);
  // Put near-equal corners on the same place, halfway between the two.
  for (const pointA of nextA) {
    let best = null;
    let bestDist = toleranceMetres;
    for (const pointB of nextB) {
      const dist = Math.hypot(pointA[0] - pointB[0], pointA[1] - pointB[1]);
      if (dist > 0.001 && dist <= bestDist) {
        best = pointB;
        bestDist = dist;
      }
    }
    if (!best) continue;
    pointA[0] = (pointA[0] + best[0]) / 2;
    pointA[1] = (pointA[1] + best[1]) / 2;
    best[0] = pointA[0];
    best[1] = pointA[1];
  }
  const dedupe = (ring) => {
    const out = [];
    for (const point of ring) {
      const last = out[out.length - 1];
      if (last && Math.hypot(last[0] - point[0], last[1] - point[1]) < 0.001) continue;
      out.push(point);
    }
    if (ring && out.length > 1 && Math.hypot(out[0][0] - out[out.length - 1][0], out[0][1] - out[out.length - 1][1]) < 0.001) {
      out.pop();
    }
    return out;
  };
  nextA = dedupe(nextA);
  nextB = dedupe(nextB);
  const latLngA = nextA.map(plane.toLatLng);
  const latLngB = nextB.map(plane.toLatLng);
  const same = (one, two) => one.length === two.length
    && one.every((point, index) => Math.abs(point[0] - two[index][0]) < 1e-12 && Math.abs(point[1] - two[index][1]) < 1e-12);
  const changed = !same(latLngA, pointsA) || !same(latLngB, pointsB);
  return { a: latLngA, b: latLngB, changed };
}

function properSegmentsCross(a, b, c, d) {
  const eps = 1e-9;
  const o1 = crossProduct(a, b, c);
  const o2 = crossProduct(a, b, d);
  const o3 = crossProduct(c, d, a);
  const o4 = crossProduct(c, d, b);
  return ((o1 > eps && o2 < -eps) || (o1 < -eps && o2 > eps))
    && ((o3 > eps && o4 < -eps) || (o3 < -eps && o4 > eps));
}

function pointInRingXY(point, ring) {
  let inside = false;
  for (let i = 0, j = ring.length - 1; i < ring.length; j = i, i += 1) {
    const [xi, yi] = ring[i];
    const [xj, yj] = ring[j];
    if (((yi > point[1]) !== (yj > point[1]))
      && point[0] < ((xj - xi) * (point[1] - yi)) / (yj - yi) + xi) inside = !inside;
  }
  return inside;
}

function pointSegmentDistanceXY(point, a, b) {
  const dx = b[0] - a[0];
  const dy = b[1] - a[1];
  const lengthSq = dx * dx + dy * dy;
  const t = lengthSq
    ? clamp(((point[0] - a[0]) * dx + (point[1] - a[1]) * dy) / lengthSq, 0, 1) : 0;
  return Math.hypot(point[0] - (a[0] + dx * t), point[1] - (a[1] + dy * t));
}

function pointStrictlyInsideRing(point, ring, eps = 0.02) {
  if (!pointInRingXY(point, ring)) return false;
  for (let i = 0; i < ring.length; i += 1) {
    if (pointSegmentDistanceXY(point, ring[i], ring[(i + 1) % ring.length]) <= eps) return false;
  }
  return true;
}

/** 'cross' when edges cross, 'overlap' when one area sits inside another, else null. */
export function shapeCollision(pointsA, ringA = true, pointsB, ringB = true) {
  if (!Array.isArray(pointsA) || !Array.isArray(pointsB)) return null;
  if (pointsA.length < (ringA ? 3 : 2) || pointsB.length < (ringB ? 3 : 2)) return null;
  if (!boxesOverlap(pointsBBox(pointsA), pointsBBox(pointsB), 1e-12)) return null;
  const plane = localPlane(pointsA);
  const a = pointsA.map(plane.toLocal);
  const b = pointsB.map(plane.toLocal);
  const edgesA = ringA ? a.length : a.length - 1;
  const edgesB = ringB ? b.length : b.length - 1;
  for (let i = 0; i < edgesA; i += 1) {
    const a1 = a[i];
    const a2 = a[(i + 1) % a.length];
    for (let j = 0; j < edgesB; j += 1) {
      const b1 = b[j];
      const b2 = b[(j + 1) % b.length];
      if (properSegmentsCross(a1, a2, b1, b2)) return 'cross';
    }
  }
  if (ringA && ringB) {
    const centreA = plane.toLocal(polygonCentroid(pointsA));
    const centreB = plane.toLocal(polygonCentroid(pointsB));
    if (a.some((point) => pointStrictlyInsideRing(point, b))
      || pointStrictlyInsideRing(centreA, b)
      || b.some((point) => pointStrictlyInsideRing(point, a))
      || pointStrictlyInsideRing(centreB, a)) return 'overlap';
  }
  return null;
}

export function clamp(value, min, max) {
  return Math.min(max, Math.max(min, value));
}

/** The gate widths in metres. */
export const GATE_SIZES = [0.9, 1.8, 2.4, 3.0, 3.6, 4.2, 4.8, 6.0];

/** A gate width in words, such as "2.4 m". */
export function gateLabel(width) {
  const value = Number(width) || GATE_SIZES[2];
  return `${value.toFixed(1)} m`;
}

/** The smallest gap between two points of one shape, in metres. */
const MIN_POINT_GAP_M = 0.05;

function crossProduct(a, b, c) {
  return (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]);
}

function pointOnSegment(a, b, p, eps = 1e-9) {
  return p[0] >= Math.min(a[0], b[0]) - eps && p[0] <= Math.max(a[0], b[0]) + eps
    && p[1] >= Math.min(a[1], b[1]) - eps && p[1] <= Math.max(a[1], b[1]) + eps;
}

function segmentsTouch(a, b, c, d) {
  const eps = 1e-9;
  if (properSegmentsCross(a, b, c, d)) return true;
  const d1 = crossProduct(a, b, c);
  const d2 = crossProduct(a, b, d);
  const d3 = crossProduct(c, d, a);
  const d4 = crossProduct(c, d, b);
  return (Math.abs(d1) <= eps && pointOnSegment(a, b, c))
    || (Math.abs(d2) <= eps && pointOnSegment(a, b, d))
    || (Math.abs(d3) <= eps && pointOnSegment(c, d, a))
    || (Math.abs(d4) <= eps && pointOnSegment(c, d, b));
}

/**
 * Check a shape and list the edges that cross.
 * Returns { problem, crossingEdges }: problem is the reason the shape cannot
 * be saved (or null), and crossingEdges holds the edge indexes that cross.
 */
export function shapeCheck(points, ring = true) {
  const fail = (problem) => ({ problem, crossingEdges: [] });
  const minimum = ring ? 3 : 2;
  if (!Array.isArray(points) || points.length < minimum) {
    return fail(ring ? 'An area needs at least 3 points.' : 'A fence needs at least 2 points.');
  }
  if (points.some((point) =>
    !Array.isArray(point) || !Number.isFinite(point[0]) || !Number.isFinite(point[1]))) {
    return fail('A point has no place on the map.');
  }
  const plane = localPlane(points);
  const xy = points.map(plane.toLocal);
  for (let i = 0; i < xy.length; i += 1) {
    for (let j = i + 1; j < xy.length; j += 1) {
      if (Math.hypot(xy[j][0] - xy[i][0], xy[j][1] - xy[i][1]) <= MIN_POINT_GAP_M) {
        return fail('Two points are too close together. Move them apart or remove one.');
      }
    }
  }
  const edges = ring ? xy.length : xy.length - 1;
  const crossing = new Set();
  for (let i = 0; i < edges; i += 1) {
    const a = xy[i];
    const b = xy[(i + 1) % xy.length];
    for (let j = i + 1; j < edges; j += 1) {
      const adjacent = ring ? j === i + 1 || (i === 0 && j === edges - 1) : j === i + 1;
      if (adjacent) continue;
      const c = xy[j];
      const d = xy[(j + 1) % xy.length];
      if (segmentsTouch(a, b, c, d)) {
        crossing.add(i);
        crossing.add(j);
      }
    }
  }
  if (crossing.size) {
    return {
      problem: ring
        ? 'Two edges cross. Move a point to fix the shape.'
        : 'The fence line crosses itself. Move a point to fix the line.',
      crossingEdges: [...crossing].sort((a, b) => a - b),
    };
  }
  if (ring && polygonAreaSqm(points) < 0.01) {
    return fail('The area has no size. Move a point to make a shape.');
  }
  return { problem: null, crossingEdges: [] };
}

/**
 * The reason a shape cannot be saved, or null when it is sound.
 * The shape needs enough points, points that are not too close, no crossing
 * edges and, for an area, some surface size.
 */
export function shapeProblem(points, ring = true) {
  return shapeCheck(points, ring).problem;
}

function samePoint(a, b) {
  return Math.abs(a[0] - b[0]) < 1e-10 && Math.abs(a[1] - b[1]) < 1e-10;
}

/** The edge under a fraction of the boundary, and the place along that edge. */
function edgeAt(walk, fraction) {
  const { segments, total } = walk;
  if (!(total > 0) || !segments.length) return null;
  const distance = clamp(Number(fraction) || 0, 0, 1) * total;
  let index = segments.length - 1;
  if (distance < total) {
    for (let i = 0; i < segments.length; i += 1) {
      if (distance <= segments[i].start + segments[i].length) {
        index = i;
        break;
      }
    }
  }
  const segment = segments[index];
  return {
    index,
    t: segment.length ? clamp((distance - segment.start) / segment.length, 0, 1) : 0,
    segment,
  };
}

/** The boundary fraction at a place on one edge. */
function fractionOnEdge(walk, index, t) {
  if (!(walk.total > 0) || !walk.segments.length) return 0;
  const segment = walk.segments[clamp(index, 0, walk.segments.length - 1)];
  return clamp((segment.start + segment.length * clamp(t, 0, 1)) / walk.total, 0, 1);
}

function findInsertedIndex(oldPoints, newPoints) {
  if (newPoints.length !== oldPoints.length + 1) return -1;
  for (let removed = 0; removed < newPoints.length; removed += 1) {
    let same = true;
    for (let i = 0; i < oldPoints.length; i += 1) {
      if (!samePoint(oldPoints[i], newPoints[i < removed ? i : i + 1])) {
        same = false;
        break;
      }
    }
    if (same) return removed;
  }
  return -1;
}

function findRemovedIndex(oldPoints, newPoints) {
  if (newPoints.length !== oldPoints.length - 1) return -1;
  for (let removed = 0; removed < oldPoints.length; removed += 1) {
    let same = true;
    for (let i = 0; i < newPoints.length; i += 1) {
      if (!samePoint(newPoints[i], oldPoints[i < removed ? i : i + 1])) {
        same = false;
        break;
      }
    }
    if (same) return removed;
  }
  return -1;
}

/**
 * Move each gate with its boundary edge when the shape changes.
 * A moved corner keeps the gate at the same place along its edge. An added
 * point keeps the gate on the split edge. A removed point joins the two edges
 * and keeps the gate as near as it can to its old place.
 */
export function reanchorGates(oldPoints, newPoints, gates = [], ring = true) {
  if (!Array.isArray(oldPoints) || !Array.isArray(newPoints) || !Array.isArray(gates) || !gates.length) {
    return gates;
  }
  const minimum = ring ? 3 : 2;
  if (oldPoints.length < minimum || newPoints.length < minimum) return gates;
  const oldPlane = localPlane(oldPoints);
  const newPlane = localPlane(newPoints);
  const oldXy = oldPoints.map(oldPlane.toLocal);
  const newXy = newPoints.map(newPlane.toLocal);
  const oldWalk = perimeterWalk(oldXy, ring);
  const newWalk = perimeterWalk(newXy, ring);
  if (!(oldWalk.total > 0) || !(newWalk.total > 0)) return gates;
  const oldSegments = oldWalk.segments;
  const newSegments = newWalk.segments;

  let mapEdge = null;
  if (oldPoints.length === newPoints.length) {
    mapEdge = (index, t) => ({ index, t });
  } else {
    const inserted = findInsertedIndex(oldPoints, newPoints);
    if (inserted >= 0) {
      const oldLength = oldPoints.length;
      const newLength = newPoints.length;
      const newIndex = (index) => (index < inserted ? index : index + 1);
      mapEdge = (oldIndex, t) => {
        const a = newIndex(oldIndex);
        const b = newIndex((oldIndex + 1) % oldLength);
        const adjacent = ring ? b === (a + 1) % newLength : b === a + 1;
        if (adjacent) return { index: a, t };
        const path = [];
        let cursor = a;
        for (let guard = 0; guard < newLength; guard += 1) {
          if (cursor < 0 || cursor >= newSegments.length) break;
          path.push(newSegments[cursor]);
          const endsAt = ring ? (cursor + 1) % newLength : cursor + 1;
          if (endsAt === b) break;
          cursor = ring ? (cursor + 1) % newLength : cursor + 1;
        }
        if (!path.length) return null;
        const total = path.reduce((sum, segment) => sum + segment.length, 0);
        let distance = clamp(t, 0, 1) * total;
        for (let i = 0; i < path.length; i += 1) {
          const segment = path[i];
          if (distance <= segment.length || i === path.length - 1) {
            return { index: segment.index, t: segment.length ? clamp(distance / segment.length, 0, 1) : 0 };
          }
          distance -= segment.length;
        }
        return null;
      };
    } else {
      const removed = findRemovedIndex(oldPoints, newPoints);
      if (removed >= 0) {
        const oldLength = oldPoints.length;
        const newLength = newPoints.length;
        const newIndex = (index) => (index < removed ? index : index > removed ? index - 1 : -1);
        mapEdge = (oldIndex, t) => {
          const a = newIndex(oldIndex);
          const b = newIndex((oldIndex + 1) % oldLength);
          if (a >= 0 && b >= 0) {
            const adjacent = ring ? b === (a + 1) % newLength : b === a + 1;
            if (adjacent) return { index: a, t };
          }
          const oldSegment = oldSegments[oldIndex];
          if (!oldSegment) return null;
          if (a >= 0) {
            const edgeIndex = ring ? a : (a < newSegments.length ? a : -1);
            if (edgeIndex < 0 || edgeIndex >= newSegments.length) return null;
            const edge = newSegments[edgeIndex];
            const distance = clamp(t, 0, 1) * oldSegment.length;
            return { index: edgeIndex, t: edge.length ? clamp(distance / edge.length, 0, 1) : 0 };
          }
          if (b >= 0) {
            const edgeIndex = ring ? (b - 1 + newLength) % newLength : b - 1;
            if (edgeIndex < 0 || edgeIndex >= newSegments.length) return null;
            const edge = newSegments[edgeIndex];
            const distance = clamp(1 - t, 0, 1) * oldSegment.length;
            return { index: edgeIndex, t: edge.length ? clamp(1 - distance / edge.length, 0, 1) : 0 };
          }
          return null;
        };
      }
    }
  }

  return gates.map((gate) => {
    const place = edgeAt(oldWalk, gate.at);
    if (!place) return gate;
    const mapped = mapEdge ? mapEdge(place.index, place.t) : null;
    if (!mapped) {
      const centre = gateGeometry(oldPoints, gate, { ring })?.centre;
      if (!centre) return gate;
      return { ...gate, at: perimeterFractionNear(newPoints, centre, ring) };
    }
    const at = fractionOnEdge(newWalk, mapped.index, mapped.t);
    return Math.abs(at - Number(gate.at || 0)) > 1e-9 ? { ...gate, at } : gate;
  });
}

/** A flat plane in metres about the first point, for work on one area. */
function localPlane(points) {
  const [lat0, lng0] = points[0];
  const perLng = metresPerLng(lat0);
  const perLat = 110574;
  return {
    toLocal: ([lat, lng]) => [(lng - lng0) * perLng, (lat - lat0) * perLat],
    toLatLng: ([x, y]) => [lat0 + y / perLat, lng0 + x / perLng],
  };
}

/**
 * Each edge with its length and the distance along to its start.
 * A ring closes back to the first point. A line stops at the last point.
 */
function perimeterWalk(xy, ring = true) {
  const segments = [];
  let total = 0;
  const edges = ring ? xy.length : xy.length - 1;
  for (let i = 0; i < edges; i += 1) {
    const a = xy[i];
    const b = xy[(i + 1) % xy.length];
    const length = Math.hypot(b[0] - a[0], b[1] - a[1]);
    segments.push({ index: segments.length, a, b, length, start: total });
    total += length;
  }
  return { segments, total };
}

/** The place at a fraction of the way along, and the edge direction. */
function perimeterPosition(xy, fraction, ring = true) {
  const place = edgeAt(perimeterWalk(xy, ring), fraction);
  if (!place) return null;
  const { segment, t } = place;
  return {
    point: [
      segment.a[0] + (segment.b[0] - segment.a[0]) * t,
      segment.a[1] + (segment.b[1] - segment.a[1]) * t,
    ],
    dir: segment.length
      ? [(segment.b[0] - segment.a[0]) / segment.length, (segment.b[1] - segment.a[1]) / segment.length]
      : [1, 0],
  };
}

/** The fraction of the way round the area, or along the line, nearest to this place. */
export function perimeterFractionNear(points, target, ring = true) {
  if (!Array.isArray(points) || points.length < (ring ? 3 : 2) || !Array.isArray(target)) return 0;
  const plane = localPlane(points);
  const xy = points.map(plane.toLocal);
  const here = plane.toLocal(target);
  const { segments, total } = perimeterWalk(xy, ring);
  let best = { distance: Infinity, at: 0 };
  for (const segment of segments) {
    const dx = segment.b[0] - segment.a[0];
    const dy = segment.b[1] - segment.a[1];
    const lengthSq = dx * dx + dy * dy;
    const t = lengthSq ? clamp(((here[0] - segment.a[0]) * dx + (here[1] - segment.a[1]) * dy) / lengthSq, 0, 1) : 0;
    const distance = Math.hypot(here[0] - (segment.a[0] + dx * t), here[1] - (segment.a[1] + dy * t));
    if (distance < best.distance) best = { distance, at: (segment.start + segment.length * t) / total };
  }
  return best.at;
}

/** One gate leaf: the hinge, the open tip, the arc and the area it sweeps. */
function gateLeaf(hinge, tip, radius, side) {
  const dx = tip[0] - hinge[0];
  const dy = tip[1] - hinge[1];
  const length = Math.hypot(dx, dy) || 1;
  const closed = [dx / length, dy / length];
  const left = [-closed[1], closed[0]];
  const sign = left[0] * side[0] + left[1] * side[1] >= 0 ? 1 : -1;
  const steps = 12;
  const arc = [];
  const sector = [hinge];
  for (let i = 0; i <= steps; i += 1) {
    const angle = (Math.PI / 2) * (i / steps) * sign;
    const cos = Math.cos(angle);
    const sin = Math.sin(angle);
    const point = [
      hinge[0] + (closed[0] * cos - closed[1] * sin) * radius,
      hinge[1] + (closed[0] * sin + closed[1] * cos) * radius,
    ];
    arc.push(point);
    sector.push(point);
  }
  sector.push(hinge);
  return { hinge, tip: arc[arc.length - 1], arc, sector };
}

/** The length of the boundary edge under a gate, in metres. */
export function gateEdgeLength(points, at, ring = true) {
  if (!Array.isArray(points) || points.length < (ring ? 3 : 2)) return 0;
  const plane = localPlane(points);
  const place = edgeAt(perimeterWalk(points.map(plane.toLocal), ring), at);
  return place ? place.segment.length : 0;
}

/**
 * The opening, the leaf and the swing area of one gate.
 * A gate has an at (0 to 1 round the area or along the line), a width,
 * a swing (in or out) and a hinge side (left or right).
 * A fence line has no inside, so "in" swings to the left of the line.
 */
export function gateGeometry(points, gate = {}, { ring = true } = {}) {
  if (!Array.isArray(points) || points.length < (ring ? 3 : 2)) return null;
  const plane = localPlane(points);
  const place = perimeterPosition(points.map(plane.toLocal), gate.at, ring);
  if (!place) return null;

  const width = clamp(Number(gate.width) || GATE_SIZES[2], 0.5, 12);
  const [dx, dy] = place.dir;
  const left = [-dy, dx];
  // Find the side of the edge that is inside the area.
  const probe = plane.toLatLng([place.point[0] + left[0] * 0.6, place.point[1] + left[1] * 0.6]);
  const insideLeft = ring ? pointInPolygon(probe[0], probe[1], points) : true;
  const inward = insideLeft ? left : [-left[0], -left[1]];
  const swing = gate.swing === 'out' ? 'out' : 'in';
  const side = swing === 'in' ? inward : [-inward[0], -inward[1]];
  const half = width / 2;
  const start = [place.point[0] - dx * half, place.point[1] - dy * half];
  const end = [place.point[0] + dx * half, place.point[1] + dy * half];
  const hingeRight = gate.hinge === 'right';
  const leaf = gateLeaf(hingeRight ? end : start, hingeRight ? start : end, width, side);

  return {
    opening: [plane.toLatLng(start), plane.toLatLng(end)],
    centre: plane.toLatLng(place.point),
    leaf: {
      hinge: plane.toLatLng(leaf.hinge),
      tip: plane.toLatLng(leaf.tip),
      arc: leaf.arc.map((point) => plane.toLatLng(point)),
      sector: leaf.sector.map((point) => plane.toLatLng(point)),
    },
  };
}
