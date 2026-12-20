import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFile } from 'node:fs/promises';

const source = await readFile(new URL('../../public/lots/board.js', import.meta.url), 'utf8');

function mount(response, privateBoard = false) {
  const posts = {innerHTML:'<p>Old posts</p>', dataset:{lotsFeed:'/game/1/board/village/feed', lotsPrivate: privateBoard ? 'true' : undefined}};
  const status = {textContent:''};
  const draft = {value:'Unfinished post'};
  let interval;
  let calls = 0;
  const document = {
    hidden:false,
    querySelector:key => ({'[data-lots-feed]':posts, '#lots-board-refresh-status':status, 'textarea':draft})[key],
    addEventListener() {},
  };
  vm.runInNewContext(source, {
    URL, document,
    window:{location:new URL('https://lots.example/game/1/board/village'), setInterval: fn => { interval = fn; return 1; },
      clearInterval() {}},
    fetch: async () => { calls++; return response; },
  });
  return {posts, status, draft, document, calls: () => calls, tick: async () => {
    interval(); await new Promise(resolve => setImmediate(resolve));
  }};
}

test('visible board refresh replaces only the posts, leaving a typed draft intact', async () => {
  const app = mount({ok:true, status:200, headers:{get: () => 'text/html'}, text: async () => '<p>New posts</p>'});
  app.document.hidden = true;
  await app.tick();
  assert.equal(app.calls(), 0);
  app.document.hidden = false;
  await app.tick();
  assert.equal(app.posts.innerHTML, '<p>New posts</p>');
  assert.equal(app.draft.value, 'Unfinished post');
});

test('leaving the location or losing auth stops refresh without inserting the response', async () => {
  const app = mount({ok:false, status:404});
  await app.tick();
  assert.equal(app.posts.innerHTML, '<p>Old posts</p>');
  assert.match(app.status.textContent, /Live updates stopped/);
  await app.tick();
  assert.equal(app.calls(), 1);
});

test('losing access clears the displayed text of the private back room board', async () => {
  const app = mount({ok:false, status:404}, true);
  await app.tick();
  assert.equal(app.posts.textContent, '');
  assert.match(app.status.textContent, /Live updates stopped/);
});
