/* AuroraToastr — a Toastr-compatible facade over AuroraToasts.
 *
 * Load auroratoasts.js first, then this script. It sets `toastr` on the page (and
 * `module.exports` in CommonJS) with the common Toastr calls:
 *
 *   toastr.options.positionClass = 'toast-bottom-right';
 *   toastr.options.timeOut = 3000;
 *   toastr.success('Saved', 'Draft');
 *   toastr.error('Save failed');
 *   toastr.clear();
 *
 * A `title` is put before the message as `title: message`, because a card has one text line.
 * The third argument may set `timeOut` for that call, as milliseconds or a per-kind object,
 * and may override the lifecycle callbacks for that card. The `max` option is accepted as
 * another name for `maxOpened`.
 */
(function (root, factory) {
  var api = factory(typeof module === 'object' && module && module.exports
    ? (function () {
        try { return require('./auroratoasts.js'); }
        catch (err) { return require('../auroratoasts.js'); }
      })() : (root && root.AuroraToasts));
  if (typeof module === 'object' && module && module.exports) module.exports = api;
  if (root) root.toastr = api;
})(typeof globalThis !== 'undefined' ? globalThis : (typeof window !== 'undefined' ? window : this), function (AuroraToasts) {
  'use strict';

  var POSITIONS = {
    'toast-top-right': 'top-right',
    'toast-bottom-right': 'bottom-right',
    'toast-top-left': 'top-left',
    'toast-bottom-left': 'bottom-left',
    'top-right': 'top-right',
    'bottom-right': 'bottom-right',
    'top-left': 'top-left',
    'bottom-left': 'bottom-left'
  };
  var hasOwn = Object.prototype.hasOwnProperty;
  var manager = null;
  var pendingShown = null;
  var hiddenByCard = typeof WeakMap === 'function' ? new WeakMap() : null;
  var clickByCard = typeof WeakMap === 'function' ? new WeakMap() : null;
  var watchedCards = typeof WeakSet === 'function' ? new WeakSet() : null;

  function ensure() {
    if (!AuroraToasts) throw new Error('AuroraToastr needs auroratoasts.js on the page');
    if (!manager) manager = AuroraToasts.create({});
    return manager;
  }

  // Returns undefined when the object has no such key, null when it names a null callback,
  // and the function itself otherwise. Lowercase aliases are accepted alongside Toastr's names.
  function callbackOf(obj, names) {
    if (!obj || typeof obj !== 'object') return undefined;
    for (var i = 0; i < names.length; i++) {
      if (hasOwn.call(obj, names[i])) {
        return typeof obj[names[i]] === 'function' ? obj[names[i]] : null;
      }
    }
    return undefined;
  }

  function callSafely(fn, args) {
    if (typeof fn !== 'function') return;
    try { fn.apply(null, args); }
    catch (err) {
      if (typeof console !== 'undefined' && console.error) {
        console.error('AuroraToastr callback failed:', err);
      }
    }
  }

  function globalCallback(names) {
    var fn = callbackOf(toastr.options, names);
    return typeof fn === 'function' ? fn : null;
  }

  function dispatchShown(card) {
    callSafely(pendingShown, [card]);
  }

  function dispatchHidden(card, reason) {
    var fn = hiddenByCard && hiddenByCard.has(card)
      ? hiddenByCard.get(card)
      : globalCallback(['onHidden', 'onhidden']);
    callSafely(fn, [card, reason]);
  }

  function watchCard(card) {
    if (!card || (watchedCards && watchedCards.has(card))) return;
    if (watchedCards) watchedCards.add(card);
    card.addEventListener('click', function (event) {
      var fn = clickByCard && clickByCard.has(card)
        ? clickByCard.get(card)
        : globalCallback(['onClick', 'onclick']);
      callSafely(fn, [event]);
    });
  }

  function baseConfig() {
    var base = toastr.options || {};
    var maxValue = base.maxOpened !== undefined ? base.maxOpened : base.max;
    var label = base.closeLabel;
    return {
      position: POSITIONS[base.positionClass] || 'top-right',
      max: maxValue === undefined ? 4 : Number(maxValue),
      timeOut: base.timeOut,
      newestAtEdge: base.newestAtEdge === true,
      history: base.history,
      labels: base.labels,
      // Always set it, with null meaning the manager's default, so deleting the option resets it.
      closeLabel: label == null ? null : String(label),
      onShow: dispatchShown,
      onClose: dispatchHidden
    };
  }

  function callTimeOut(override, kind) {
    if (override.timeOut == null) return null;
    if (typeof override.timeOut !== 'object') return override.timeOut;
    return typeof override.timeOut[kind] === 'number' ? override.timeOut[kind] : null;
  }

  function fire(kind, message, title, override) {
    var o = override && typeof override === 'object' ? override : {};
    var shownFn = callbackOf(o, ['onShown', 'onshown']);
    var hiddenFn = callbackOf(o, ['onHidden', 'onhidden']);
    var clickFn = callbackOf(o, ['onClick', 'onclick']);
    var text = title == null || title === '' ? String(message == null ? '' : message)
      : String(title) + ': ' + String(message == null ? '' : message);
    var m = ensure();
    m.configure(baseConfig());
    var previousShown = pendingShown;
    pendingShown = shownFn !== undefined ? shownFn : globalCallback(['onShown', 'onshown']);
    var card = null;
    try {
      card = m.show(text, kind, callTimeOut(o, kind));
    } finally {
      pendingShown = previousShown;
    }
    if (card) {
      if (hiddenByCard) {
        if (hiddenFn !== undefined) hiddenByCard.set(card, hiddenFn);
        else hiddenByCard.delete(card);
      }
      if (clickByCard) {
        if (clickFn !== undefined) clickByCard.set(card, clickFn);
        else clickByCard.delete(card);
      }
      watchCard(card);
    }
    return card;
  }

  var toastr = {
    options: {
      positionClass: 'toast-top-right',
      maxOpened: 4
    },
    success: function (message, title, override) { return fire('ok', message, title, override); },
    info: function (message, title, override) { return fire('info', message, title, override); },
    warning: function (message, title, override) { return fire('warning', message, title, override); },
    error: function (message, title, override) { return fire('error', message, title, override); },
    clear: function () { return manager ? manager.clear() : 0; },
    close: function (target) { return manager ? manager.close(target) : false; },
    destroy: function () {
      if (manager) { manager.destroy(); manager = null; }
    }
  };
  return toastr;
});
