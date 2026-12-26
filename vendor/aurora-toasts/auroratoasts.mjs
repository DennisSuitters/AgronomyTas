// ES module entry: run the browser/CommonJS script for its global, then export the same API.
import './auroratoasts.js';

const api = (typeof globalThis !== 'undefined' && globalThis.AuroraToasts)
  || (typeof window !== 'undefined' && window.AuroraToasts);
export const AuroraToasts = api;
export const toast = api ? api.toast : undefined;
export const config = api ? api.config : undefined;
export default api;
