import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const script = readFileSync(new URL('../../public/lots/shortcuts.js', import.meta.url), 'utf8');

function harness({visible = true, dialog = false, editing = false, closedDisclosure = false, preferences, storageBlocked = false, flip = false, report} = {}) {
  let listener;
  let changePreference;
  const toggle = {
    hidden: true,
    setAttribute(name, value) { this[name] = value; },
    addEventListener(type, callback) { if (type === 'click') changePreference = callback; },
  };
  let selected;
  let prevented = false;
  class Element {
    closest() { return editing ? this : null; }
  }
  const button = (id, shown = true) => ({
    dataset: {lotsClassicKey: 'f'},
    closest: () => closedDisclosure && id === 'visible' ? {} : null,
    getClientRects: () => shown ? [{}] : [],
    click: () => { selected = id; },
  });
  runInNewContext(script, {
    Element,
    localStorage: {
      getItem(key) {
        if (storageBlocked) throw new Error('storage blocked');
        return preferences?.get(key);
      },
      setItem(key, value) {
        if (storageBlocked) throw new Error('storage blocked');
        preferences?.set(key, value);
      },
    },
    document: {
      addEventListener(type, callback) { if (type === 'keydown') listener = callback; },
      querySelector: selector => selector === '[data-lots-shortcuts-toggle]' ? toggle : dialog ? {} : null,
      querySelectorAll: selector => {
        assert.match(selector, /data-lots-shortcut-scope/);
        return [button('hidden', false), button('visible', visible)];
      },
    },
  });
  if (flip) changePreference();
  report?.(toggle);
  listener({
    key: 'F',
    target: new Element(),
    preventDefault() { prevented = true; },
  });
  return [selected, prevented];
}

test('combat keyboard shortcuts choose only the visible control at each breakpoint', () => {
  assert.deepEqual(harness(), ['visible', true]);
  assert.deepEqual(harness({visible: false}), [undefined, false]);
  assert.deepEqual(harness({closedDisclosure: true}), [undefined, false]);
});

test('typing and open dialogs take precedence over game keys', () => {
  assert.deepEqual(harness({dialog: true}), [undefined, false]);
  assert.deepEqual(harness({editing: true}), [undefined, false]);
});

test('classic shortcuts can be turned off and that preference survives reload', () => {
  const preferences = new Map();
  const report = toggle => {
    assert.equal(toggle.hidden, false);
    assert.equal(toggle['aria-pressed'], 'false');
  };
  assert.deepEqual(harness({preferences, flip: true, report}), [undefined, false]);
  assert.deepEqual(harness({preferences, report}), [undefined, false]);
  assert.deepEqual(harness({preferences, flip: true}), ['visible', true]);
  assert.deepEqual(harness({preferences}), ['visible', true]);
});

test('in-page shortcut toggle still works when storage is blocked', () => {
  assert.deepEqual(harness({storageBlocked: true, flip: true}), [undefined, false]);
});

test('classic shortcut control is restored after Turbo swaps the stage page', () => {
  const events = new Map();
  const prefs = new Map([['lots.classicShortcuts', 'off']]);
  const makeToggle = () => ({
    hidden: true,
    handlerCount: 0,
    setAttribute(name, value) { this[name] = value; },
    addEventListener(type, fn) { this.handlerCount++; this[type] = fn; },
  });
  let toggle = makeToggle();
  runInNewContext(script, {
    localStorage: {getItem: key => prefs.get(key), setItem: (key, value) => prefs.set(key, value)},
    document: {
      querySelector: () => toggle,
      addEventListener: (event, fn) => events.set(event, fn),
    },
  });
  toggle = makeToggle();
  events.get('turbo:render')();
  events.get('turbo:load')();
  assert.equal(toggle.hidden, false);
  assert.equal(toggle['aria-pressed'], 'false');
  assert.equal(toggle.handlerCount, 1);
  toggle.click();
  assert.equal(toggle['aria-pressed'], 'true');
  assert.equal(prefs.get('lots.classicShortcuts'), 'on');
});
