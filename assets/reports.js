/*
 * Build the data lists for the QR label sheet and the sale-ready report.
 * The editor draws these lists; this module keeps the filter and sort rules
 * separate from the page code.
 */

/** The gate value in a QR link: the stable id, or the old position as a fallback. */
function gateQrValue(gate, index) {
  const id = String(gate?.id || '').trim();
  return id || index + 1;
}

/** Labels for areas, water lines and gates, sorted by feature name. */
export function buildQrLabels(features, { categoryLabel, itemUrlFor }) {
  const labels = [];
  for (const feature of (features || []).slice().sort((a, b) => String(a.name).localeCompare(String(b.name)))) {
    if (feature.geometry_type !== 'line') {
      const detail = feature.asset_type || categoryLabel(feature.category);
      labels.push({ key: `feature-${feature.id}`, title: feature.name, detail: detail || 'Area', url: itemUrlFor('feature', feature.id) });
    } else if (feature.category === 'water' || feature.asset_type) {
      labels.push({ key: `feature-${feature.id}`, title: feature.name, detail: feature.asset_type || 'Water line', url: itemUrlFor('feature', feature.id) });
    }
    (feature.gates || []).forEach((gate, index) => {
      labels.push({
        key: `gate-${feature.id}-${index}`,
        title: String(gate.name || '').trim() || `Gate ${index + 1}`,
        detail: `${feature.name} · ${Number(gate.width).toFixed(1)} m`,
        url: itemUrlFor('feature', feature.id, { gate: gateQrValue(gate, index) }),
      });
    });
  }
  return labels;
}

/** Active animals with a target weight, with sale status and gap to target. */
export function buildSaleRows(animals) {
  return (animals || []).filter((animal) => (!animal.status || animal.status === 'active')
    && Number(animal.target_weight_kg) > 0).map((animal) => {
    const target = Number(animal.target_weight_kg);
    const weight = Number(animal.weight_kg) || 0;
    const gap = Math.max(0, Math.round((target - weight) * 10) / 10);
    const withdrawal = Boolean(animal.withdrawal?.active);
    const status = withdrawal ? 'Withdrawal' : (weight >= target ? 'Ready' : 'Under target');
    return { animal, target, weight, gap, status };
  }).sort((a, b) => (a.status === 'Ready' ? 0 : 1) - (b.status === 'Ready' ? 0 : 1)
    || a.gap - b.gap || String(a.animal.name || a.animal.eid).localeCompare(String(b.animal.name || b.animal.eid)));
}
