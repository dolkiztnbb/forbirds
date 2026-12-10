const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/app.js', 'utf8');
const composerSource = source.slice(source.indexOf('class Composer {'), source.indexOf('\nfunction adminSections()'));
const tick = () => new Promise(resolve => setImmediate(resolve));
function harness({ invalid = false, challengeError = null, holdChallenge = null, publishError = null } = {}) {
  const nodes = new Map();
  const $ = selector => { if (!nodes.has(selector)) nodes.set(selector, { textContent: '', value: '1', disabled: false }); return nodes.get(selector); };
  const workers = [], calls = [];
  class Worker {
    constructor(path) { assert.equal(path, '/pow-worker.js'); workers.push(this); }
    terminate() { this.terminated = true; }
    postMessage(challenge) { this.challenge = challenge; }
  }
  const context = vm.createContext({
    $, Worker, FormData, Date, Error, me: null, readOnly: false,
    t: (text, values = {}) => text.replace(/\{(\w+)\}/g, (_, key) => values[key]),
    staff: () => false, admin: () => false, locale: () => 'en-GB',
    labels: { pending: 'pending' }, notify() {},
    post: async (path, body) => {
      calls.push({ path, body });
      if (path === '/pow/challenge') {
        if (challengeError) throw challengeError;
        if (holdChallenge) await holdChallenge;
        return { id: 'challenge', difficulty: 8, expires_at: Math.ceil(Date.now() / 1000) + 300 };
      }
      if (publishError) throw publishError;
      assert.equal(body.get('pow_id'), 'challenge');
      assert.equal(body.get('pow_nonce'), '42');
      return { post_id: 2, thread_id: 1, status: 'pending' };
    },
    api: async () => ({ interval_seconds: 30, retry_after: 30 }),
    loadThread: async () => {}, loadSections: async () => {},
  });
  vm.runInContext(composerSource + '\nthis.Composer = Composer;', context);
  const composer = Object.create(context.Composer.prototype);
  Object.assign(composer, {
    threadId: 1, files: [], worker: null, proof: null, ready: true, busy: false, until: 0, interval: 30,
    form: { reportValidity: () => !invalid, elements: { body: { value: 'draft' }, sage: { checked: false } } },
    resetAttribution() {}, renderFiles() {},
  });
  return { composer, workers, calls, nodes, context };
}
(async () => {
  for (const name of ['dashboard', 'post']) {
    const html = fs.readFileSync(`public/${name}.html`, 'utf8');
    assert.match(html, /id="post-submit"[^>]*>Post<\/button>/);
    assert.doesNotMatch(html, /id="pow-(?:start|cancel)"/);
    assert.doesNotMatch(html, /Turnstile-проверка/);
  }
  const h = harness();
  h.composer.controls();
  assert.equal(h.calls.length, 0, 'displaying/editing the form must not compute proof');
  const pending = h.composer.submit();
  await tick();
  assert.equal(h.calls.length, 1, 'one click requests one challenge');
  assert.equal(h.calls[0].path, '/pow/challenge');
  assert.equal(h.nodes.get('#post-submit').disabled, true);
  await h.composer.submit();
  assert.equal(h.calls.length, 1, 'double click must not duplicate challenge or submission');
  h.workers[0].onmessage({ data: { type: 'progress', attempts: 100 } });
  assert.equal(h.calls.length, 1, 'progress is not a successful proof');
  h.workers[0].onmessage({ data: { type: 'solved', nonce: '42' } });
  await pending;
  assert.equal(h.calls.length, 2);
  assert.equal(h.calls[1].path, '/threads/1/replies', 'proof completion submits without a second click');
  assert.equal(h.composer.form.elements.body.value, '');
  assert.equal(h.workers[0].terminated, true);
  assert.equal(h.composer.busy, false);
  await h.composer.submit();
  assert.equal(h.calls.length, 2, 'cooldown cannot start another challenge');

  const invalid = harness({ invalid: true });
  await invalid.composer.submit();
  assert.equal(invalid.calls.length, 0, 'invalid form starts no hash work');
  const denied = harness(); denied.context.readOnly = true;
  await denied.composer.submit(); assert.equal(denied.calls.length, 0);

  for (const event of ['worker-error', 'timeout', 'cancel']) {
    const failed = harness();
    const outcome = assert.rejects(failed.composer.submit());
    await tick();
    if (event === 'worker-error') failed.workers[0].onerror();
    if (event === 'timeout') failed.workers[0].onmessage({ data: { type: 'error', code: 'pow_timeout' } });
    if (event === 'cancel') failed.composer.cancel('cancelled');
    await outcome;
    assert.equal(failed.calls.length, 1, 'failed/cancelled proof never posts');
    assert.equal(failed.composer.form.elements.body.value, 'draft', 'failure preserves the draft');
    assert.equal(failed.composer.busy, false);
    assert.equal(failed.workers[0].terminated, true);
    assert.equal(failed.nodes.get('#post-submit').disabled, false, 'explicit retry is available');
  }
  let release;
  const slow = harness({ holdChallenge: new Promise(resolve => { release = resolve; }) });
  const cancelled = assert.rejects(slow.composer.submit(), /отменена/);
  await tick(); slow.composer.cancel('cancelled'); release(); await cancelled;
  assert.equal(slow.workers.length, 0, 'late challenge cannot start work after navigation/reset');
  assert.equal(slow.calls.length, 1);
  const network = harness({ publishError: new Error('offline') });
  const rejectedPost = assert.rejects(network.composer.submit(), /offline/);
  await tick(); network.workers[0].onmessage({ data: { type: 'solved', nonce: '42' } });
  await rejectedPost;
  assert.equal(network.composer.form.elements.body.value, 'draft');
  assert.equal(network.calls.length, 2, 'failed POST is not automatically retried');

  const limited = harness({ challengeError: Object.assign(new Error('cooldown'), { retryAfter: 30, code: 'posting_cooldown' }) });
  await assert.rejects(limited.composer.submit());
  assert.ok(limited.composer.until > Date.now());
  assert.equal(limited.composer.form.elements.body.value, 'draft');
  assert.equal(limited.workers.length, 0);
  console.log('Single Post: proof then publish, no background work/double submission, validation, cooldown, failures and cancellation: OK');
})().catch(error => { console.error(error); process.exitCode = 1; });
