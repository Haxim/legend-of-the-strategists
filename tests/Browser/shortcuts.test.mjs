import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import test from 'node:test';
import {runInNewContext} from 'node:vm';

const script = readFileSync(new URL('../../public/lots/shortcuts.js', import.meta.url), 'utf8');

function harness({visible = true, dialog = false, editing = false} = {}) {
  let listener;
  let selected;
  let prevented = false;
  class Element {
    closest() { return editing ? this : null; }
  }
  const button = (id, shown = true) => ({
    dataset: {lotsClassicKey: 'f'},
    getClientRects: () => shown ? [{}] : [],
    click: () => { selected = id; },
  });
  runInNewContext(script, {
    Element,
    document: {
      addEventListener(type, callback) { if (type === 'keydown') listener = callback; },
      querySelector: () => dialog ? {} : null,
      querySelectorAll: selector => {
        assert.match(selector, /data-lots-shortcut-scope/);
        return [button('hidden', false), button('visible', visible)];
      },
    },
  });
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
});

test('typing and open dialogs take precedence over game keys', () => {
  assert.deepEqual(harness({dialog: true}), [undefined, false]);
  assert.deepEqual(harness({editing: true}), [undefined, false]);
});
