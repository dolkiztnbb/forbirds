const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const element = tag => ({
  tag, children: [], textContent: '',
  append(...nodes) { this.children.push(...nodes); },
  replaceChildren(...nodes) { this.children = nodes; },
});
const context = vm.createContext({ t: text => text, document: { createElement: element } });
vm.runInContext(fs.readFileSync('public/recent-posts.js', 'utf8').replace(/^import .*;\n/gm, '').replace('export function', 'function') + '\nthis.render = renderRecentPosts;', context);
const root = element('section');
const item = { title: '😀'.repeat(30), excerpt: '<script>alert(1)</script> ' + 'я'.repeat(100), url: '/post.html?post=7', section_id: 2, section_title: '<Section>' };
context.render(root, Array(12).fill(item), { showSection: true });
let table = root.children[1], rows = table.children[1].children;
assert.equal(rows.length, 10);
assert.equal(table.children[0].children[0].children.length, 3);
assert.equal(rows[0].children.length, 3);
assert.equal(Array.from(rows[0].children[0].children[0].textContent).length, 25);
assert.equal(rows[0].children[0].children[0].href, '/post.html?post=7');
assert.equal(Array.from(rows[0].children[1].textContent).length, 50);
assert.match(rows[0].children[1].textContent, /^<script>/, 'excerpt is text, not inserted markup');
assert.equal(rows[0].children[1].children.length, 0);
assert.equal(rows[0].children[2].children[0].textContent, '<Section>');
assert.equal(rows[0].children[2].children[0].href, '/index.html?section_id=2');
context.render(root, [item], { showSection: false });
assert.equal(root.children[1].children[0].children[0].children.length, 2);
assert.equal(root.children[1].children[1].children[0].children.length, 2);
for (const showSection of [true, false]) {
  context.render(root, [], { showSection });
  assert.equal(root.children[1].children[1].children[0].children[0].colSpan, showSection ? 3 : 2);
}
(async () => {
  const calls = [], nodes = new Map();
  const app = vm.createContext({
    URLSearchParams, t: text => text, sections: [], staff: () => false,
    pageQuery: () => new URLSearchParams('page=3&limit=20'),
    $: id => { if (!nodes.has(id)) nodes.set(id, element('div')); return nodes.get(id); },
    api: async url => { calls.push(url); return { items: [], page: 3 }; },
    renderRecentPosts: () => {}, empty() {}, paginate() {},
  });
  const source = fs.readFileSync('public/app.js', 'utf8');
  vm.runInContext(source.slice(source.indexOf('async function loadFeed()'), source.indexOf('let threadLive =')), app);
  for (const query of ['', 'section_id=2', 'q=search', 'view=all']) {
    calls.length = 0; app.params = new URLSearchParams(query);
    await app.loadFeed();
    const recent = calls.find(url => url.startsWith('/posts/recent?'));
    assert.ok(recent);
    const params = new URLSearchParams(recent.split('?')[1]);
    assert.equal(params.get('section_id'), query === 'section_id=2' ? '2' : null);
    for (const key of ['page', 'limit', 'featured', 'q', 'news']) assert.equal(params.has(key), false, 'recent list is independent of feed filters/pagination');
  }
  assert.match(fs.readFileSync('public/app.css', 'utf8'), /\.recent-section\s*\{\s*width:\s*200px/);
  console.log('Recent posts: ten-row cap, 25/50 Unicode clipping, safe text, home/section columns and independent queries: OK');
})().catch(error => { console.error(error); process.exitCode = 1; });
