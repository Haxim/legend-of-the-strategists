(() => {
  const posts = document.querySelector('[data-lots-feed]');
  if (!posts) return;
  const status = document.querySelector('#lots-board-refresh-status');
  const url = new URL(posts.dataset.lotsFeed, window.location.href);
  if (url.origin !== window.location.origin) return;

  let previous = posts.innerHTML.trim();
  let stopped = false;
  let pending = false;
  async function refresh() {
    if (stopped || pending || document.hidden) return;
    pending = true;
    try {
      const response = await fetch(url, {mode:'same-origin', credentials:'same-origin', cache:'no-store',
        headers:{Accept:'text/html'}});
      if (response.redirected || [401, 403, 404].includes(response.status)) {
        stopped = true;
        if (posts.dataset.lotsPrivate === 'true') posts.textContent = '';
        status.textContent = 'Live updates stopped. Reopen the board from the game.';
        return;
      }
      if (!response.ok || !response.headers.get('content-type')?.includes('text/html')) {
        throw new Error('Board feed unavailable');
      }
      const next = (await response.text()).trim();
      if (next !== previous) {
        posts.innerHTML = next; // Same-origin fragment rendered through Twig's autoescaping.
        previous = next;
        status.textContent = 'Posts refreshed.';
      } else if (status.textContent.startsWith('Could not refresh')) {
        status.textContent = 'Live updates resumed.';
      }
    } catch {
      status.textContent = 'Could not refresh posts. Retrying…';
    } finally {
      pending = false;
    }
  }
  const timer = window.setInterval(() => {
    if (stopped) window.clearInterval(timer);
    else void refresh();
  }, 10000);
  document.addEventListener('visibilitychange', () => void refresh());
})();
