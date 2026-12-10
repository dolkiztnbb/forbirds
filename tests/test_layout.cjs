const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
// Vendor players have their own UI; only the forum's first-party styles are owned here.
for (const name of fs.readdirSync('public').filter(name => /\.(css|html|js)$/.test(name))) {
  const source = fs.readFileSync(path.join('public', name), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
  assert.doesNotMatch(source, /display\s*:\s*(?:inline-)?flex\b|\bflex(?:-wrap|-direction|-basis|-grow|-shrink)?\s*:/i, name + ' must not reintroduce forum flex layouts');
}
const general = fs.readFileSync('public/general.css', 'utf8');
const sub = general.match(/\.sub\s*\{([^}]+)\}/)[1];
// The original adfe425 (init) .sub declaration remains the visual base.
for (const rule of ['width: 100%', 'height: 30px', 'background: linear-gradient(180deg, #e9eaeb, #868787)',
  'color: #fff', 'padding-left: 5px', 'box-sizing: border-box', 'text-align: center']) {
  assert.ok(sub.includes(rule), 'preserve init .sub: ' + rule);
}
const app = fs.readFileSync('public/app.css', 'utf8');
assert.match(app, /\[hidden\]\s*\{\s*display:\s*none\s*!important/);
for (const name of ['index', 'post', 'dashboard', 'profile', 'community']) {
  const html = fs.readFileSync('public/' + name + '.html', 'utf8');
  assert.ok(html.indexOf('href="/general.css"') < html.indexOf('href="/app.css"'));
}
assert.match(app, /\.direct-message\.own\s*\{\s*margin-left:\s*auto/);
console.log('Forum CSS: no first-party flex declarations; original init .sub base and hidden controls preserved: OK');
