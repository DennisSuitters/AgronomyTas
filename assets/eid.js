/*
 * Helpers for animal electronic IDs (eIDs) and readers.
 * A reader that acts as a keyboard types the tag into a focused field.
 * A USB serial reader sends tag lines over a serial port.
 */

/** Clean a scanned or typed tag value. */
export function normaliseEid(raw) {
  return String(raw ?? '')
    .replace(/^[\s\u0000-\u001f\u007f]+|[\s\u0000-\u001f\u007f]+$/g, '')
    .slice(0, 40);
}

/** Find an animal by its eID, ignoring case and outer spaces. */
export function findAnimalByEid(animals, raw) {
  const key = normaliseEid(raw).toLowerCase();
  if (!key) return null;
  const direct = (animals || []).find((animal) => normaliseEid(animal?.eid).toLowerCase() === key);
  if (direct) return direct;
  return (animals || []).find((animal) => (Array.isArray(animal?.tag_history) ? animal.tag_history : [])
    .some((entry) => normaliseEid(typeof entry === 'string' ? entry : entry?.eid).toLowerCase() === key)) || null;
}

/** True when this browser can open a USB serial reader. */
export function serialSupported() {
  return typeof navigator !== 'undefined' && Boolean(navigator.serial);
}

/** Keep one USB serial reader open and pass each scanned tag to onTag. */
export class SerialEidReader {
  constructor(onTag, onStatus) {
    this.onTag = onTag;
    this.onStatus = onStatus;
    this.port = null;
    this.reader = null;
    this.running = false;
  }

  async start(baudRate = 9600) {
    if (!serialSupported()) {
      throw new Error('This browser cannot use a USB serial reader. Use a keyboard reader or type the eID.');
    }
    if (this.running) return;
    const port = await navigator.serial.requestPort();
    await port.open({ baudRate: Number(baudRate) || 9600 });
    this.port = port;
    this.reader = port.readable.pipeThrough(new TextDecoderStream()).getReader();
    this.running = true;
    this.onStatus?.('Listening on the USB reader. Read a tag now.');
    void this.readLoop();
  }

  async readLoop() {
    let buffer = '';
    try {
      while (this.running && this.reader) {
        const { value, done } = await this.reader.read();
        if (done) break;
        buffer += value;
        const parts = buffer.split(/[\r\n]+/);
        buffer = parts.pop() || '';
        for (const part of parts) {
          const tag = normaliseEid(part);
          if (tag) this.onTag?.(tag);
        }
      }
    } catch {
      if (this.running) this.onStatus?.('The USB reader stopped. Check the cable and try again.');
    } finally {
      await this.stop(false);
    }
  }

  async stop(notify = true) {
    if (!this.port && !this.reader) return;
    this.running = false;
    const reader = this.reader;
    this.reader = null;
    try { await reader?.cancel(); } catch { /* the reader may already be closed */ }
    try { reader?.releaseLock(); } catch { /* lock already released */ }
    const port = this.port;
    this.port = null;
    try { await port?.close(); } catch { /* the port may already be closed */ }
    if (notify) this.onStatus?.('USB reader stopped.');
  }
}

/** Animals for the clearance report: selected animals, a status filter, or all active animals. */
export function eidReportAnimals(animals, selectedIds = [], status = '') {
  const selected = new Set((selectedIds || []).map(Number));
  const list = (animals || []).filter((animal) => {
    if (status) return String(animal.status || 'active') === status;
    if (selected.size) return selected.has(Number(animal.id));
    return !animal.status || animal.status === 'active';
  });
  return list.slice().sort((a, b) => normaliseEid(a.eid).localeCompare(normaliseEid(b.eid))
    || String(a.name || '').localeCompare(String(b.name || '')));
}

/** Join each animal with its movement and record rows, newest first. */
export function eidReportRows(animals, movements, records) {
  const byDate = (a, b) => String(b.move_date || b.record_date || b.created_at || '')
    .localeCompare(String(a.move_date || a.record_date || a.created_at || ''))
    || Number(b.id) - Number(a.id);
  return (animals || []).map((animal) => ({
    animal,
    movements: (movements || [])
      .filter((row) => Number(row.animal_id) === Number(animal.id))
      .slice().sort(byDate),
    records: (records || [])
      .filter((row) => Number(row.animal_id) === Number(animal.id))
      .slice().sort(byDate),
  }));
}
