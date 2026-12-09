const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

// Small DOM double: inspect what builders actually create, not just source strings.
function element(tag, text, className) {
  return {
    tag, textContent: text || '', className, children: [], dataset: {}, attributes: {},
    classList: { add() {} },
    append(...nodes) { nodes.forEach(node => { node.parent = this; }); this.children.push(...nodes); },
    prepend(...nodes) { this.children.unshift(...nodes); },
    replaceChildren(...nodes) { this.children = nodes; },
    setAttribute(key, value) { this.attributes[key] = value; },
    addEventListener() {},
    querySelectorAll(selectors) { return this.children.flatMap(flatten).filter(node => selectors.split(',').some(selector => selector.trim() === '#' + node.id)); },
    querySelector(selectors) { return this.querySelectorAll(selectors)[0] || null; },
    remove() { if (this.parent) this.parent.children = this.parent.children.filter(node => node !== this); },
    get lastChild() { return this.children.at(-1); },
  };
}
const flatten = node => [node, ...node.children.flatMap(flatten)];
const load = (path, name, globals) => {
  const source = fs.readFileSync(path, 'utf8').replace(/^import .*;\n/gm, '').replace(`export function ${name}`, `function ${name}`);
  const context = vm.createContext({ t: text => text, URLSearchParams, ...globals });
  vm.runInContext(source + `\nthis.factory = ${name};`, context);
  return context.factory;
};
(async () => {
  let viewer = null, presentation = false;
  const staff = () => !presentation && !!viewer && !viewer.is_banned && ['moderator', 'admin'].includes(viewer.role);
  const admin = () => staff() && viewer.role === 'admin';
  const requests = [];
  const api = async path => { requests.push(path); return { items: [] }; };
  const document = { createDocumentFragment: () => element('#fragment') };
  const factory = load('public/moderation.js', 'moderationUI', { document, location: { search: '' } });
  const ui = factory({ node: element, button: text => element('button', text), link: text => element('a', text), staff, admin, api });
  const user = { id: 2, username: 'normal', avatar_url: '/avatars/noavatar.png' };
  const deniedViewers = [null, { role: 'user' }, { role: 'moderator', is_banned: true }, { role: 'admin', is_banned: true }];
  for (const identity of [...deniedViewers, { role: 'moderator' }, { role: 'admin' }]) {
    viewer = identity;
    presentation = !!identity && !identity.is_banned && identity.role !== 'user';
    for (const result of [ui.fileTools({}), ui.profileTools(user, true), ui.postControls({}), ui.moveButton({}), ui.identityBadge(1)]) {
      assert.equal(result.tag, '#fragment', 'unauthorized builders must not create even an empty moderation panel');
      assert.equal(result.children.length, 0);
    }
    const nav = element('nav'); ui.navigation(nav);
    assert.equal(nav.children.length, 0, 'no moderator navigation for guests/users/banned/presentation');
    await assert.rejects(ui.bans(element('div'), 'media-bans'));
  }
  assert.equal(requests.length, 0, 'denied UI must not fetch moderation data');
  presentation = false; viewer = { role: 'moderator' };
  assert.equal(ui.fileTools({}).children.length, 5);
  assert.equal(ui.fileTools({ moderation_state: 'deleted' }).tag, '#fragment');
  assert.equal(ui.postControls({}).children.length, 3);
  assert.equal(ui.moveButton({}).tag, 'button');
  assert.equal(ui.profileTools(user, true).children.length, 7);
  assert.equal(ui.profileTools(user, false).tag, '#fragment');
  assert.equal(ui.identityBadge(1).tag, '#fragment', 'IP controls are admin-only');
  await assert.rejects(ui.bans(element('div'), 'identity-bans'));
  await assert.rejects(ui.bans(element('div'), 'network-bans'));
  assert.equal(requests.length, 0);
  const nav = element('nav'); ui.navigation(nav);
  assert.equal(nav.children[0].className, 'moderation-console');
  assert.ok(!flatten(nav).some(node => node.id === 'show-identity'));
  viewer = { role: 'admin' };
  assert.equal(ui.identityBadge(1).className, 'post-identity');
  const adminNav = element('nav'); ui.navigation(adminNav);
  assert.ok(flatten(adminNav).some(node => node.id === 'show-identity'));

  // Administrative markup is hidden even before JavaScript/session loading.
  assert.match(fs.readFileSync('public/app.css', 'utf8'), /\[hidden\]\s*\{\s*display:\s*none\s*!important/);
  for (const page of ['index', 'dashboard', 'post', 'profile', 'community']) {
    const html = fs.readFileSync(`public/${page}.html`, 'utf8');
    for (const tag of html.matchAll(/<[^>]+\bid="(?:queue-link|section-admin|publish-flags|falseflag-controls)"[^>]*>/g)) {
      assert.match(tag[0], /\shidden(?:\s|>)/, `${page}: administrative elements must be hidden on first paint`);
    }
  }
  // Exercise real dashboard routing with denied viewers: no privileged read or form.
  const appSource = fs.readFileSync('public/app.js', 'utf8');
  const dashboardNodes = Object.fromEntries(['#dashboard-content', '#composer', '#section-admin'].map(id => [id, element('div')]));
  const dashboard = vm.createContext({
    t: text => text, node: element, empty: (parent, text) => parent.replaceChildren(element('p', text)),
    $: id => dashboardNodes[id], staff, admin, api, moderation: ui, paginate() {},
    presentation: () => presentation, readOnly: false, composer: {}, sections: [],
  });
  vm.runInContext(appSource.slice(appSource.indexOf('async function loadDashboard()'), appSource.indexOf('async function loadProfile()')), dashboard);
  for (const identity of deniedViewers) {
    viewer = identity; dashboard.me = identity; presentation = false;
    for (const mode of ['new', 'queue', 'audit', 'archive', 'restricted', 'updates', 'falseflags', 'media-bans', 'description-bans', 'identity-bans', 'network-bans']) {
      dashboard.params = new URLSearchParams({ mode });
      try { await dashboard.loadDashboard(); } catch (error) { assert.match(error.message, /права модератора/); }
      assert.equal(dashboardNodes['#section-admin'].hidden, true);
      assert.ok(flatten(dashboardNodes['#dashboard-content']).every(node => !['form', 'fieldset', 'button', 'a'].includes(node.tag)));
    }
  }
  assert.equal(requests.length, 0, 'direct dashboard URLs do not request any privileged data');

  // Direct links to staff reports must not render filters, evidence or edit forms.
  const root = element('main'), title = element('h1');
  let siteNav = element('nav');
  const communityLocation = { search: '?view=reports&report=1' };
  const communityFactory = load('public/community.js', 'communityUI', {
    window: { addEventListener() {} },
    document: { createElement: element, addEventListener() {}, querySelector: selector => ({ '#community-content': root, '#page-title': title, '.site-nav': siteNav })[selector] || siteNav.querySelector(selector) },
    location: communityLocation,
  });
  const community = communityFactory({ api, viewer: () => viewer, restricted: () => false, presentation: () => presentation });
  for (const identity of deniedViewers) {
    viewer = identity; presentation = false; siteNav = element('nav');
    community.navigation();
    assert.ok(!flatten(siteNav).some(node => node.id === 'reports-link'));
    await community.load();
    assert.ok(!flatten(root).some(node => node.tag === 'form' || node.className === 'report-detail'));
    assert.ok(!flatten(root).some(node => node.href?.includes('view=reports')));
  }
  for (const role of ['moderator', 'admin']) {
    viewer = { role }; presentation = true; siteNav = element('nav');
    community.navigation(); await community.load();
    assert.ok(!flatten(siteNav).some(node => node.id === 'reports-link'));
    assert.ok(!flatten(root).some(node => node.href?.includes('view=reports')));
    presentation = false; siteNav = element('nav'); community.navigation();
    assert.ok(flatten(siteNav).some(node => node.id === 'reports-link'), 'authorized staff retain their reports link');
  }
  // Existing navigation is also scrubbed on role revocation, not only on reload.
  viewer = { role: 'user' }; community.navigation();
  assert.equal(siteNav.querySelector('#reports-link'), null);
  assert.equal(siteNav.querySelectorAll('#people-link').length, 1);
  assert.equal(siteNav.querySelectorAll('#my-reports-link').length, 1);
  viewer = null; community.navigation();
  assert.equal(siteNav.querySelector('#inbox-link'), null);
  assert.equal(siteNav.querySelector('#my-reports-link'), null);
  assert.ok(requests.every(path => path === '/community/state'), 'no privileged request from a denied reports route');
  // Config getter must not be shadowed by the incoming-message settings button.
  const messaging = communityFactory({
    api: async path => {
      if (path === '/community/state') return { dm_enabled: true, revision: 'one' };
      if (path === '/users/2') return { id: 2, username: 'peer' };
      if (path.startsWith('/conversations?')) return { items: [], page: 1, has_more: false };
      throw Error('Unexpected request: ' + path);
    },
    viewer: () => ({ id: 1, role: 'user', username: 'normal' }),
    restricted: () => false, presentation: () => false,
    settings: () => ({ dm_body_max: 321 }),
  });
  communityLocation.search = '?view=messages&to=2';
  await messaging.load();
  const composer = flatten(root).find(node => node.className === 'message-composer community-form');
  assert.ok(composer, 'new-conversation composer must render');
  const textarea = flatten(composer).find(node => node.tag === 'textarea');
  assert.equal(textarea.maxLength, 321, 'composer uses configured message limit');

  console.log('Moderation visibility: guest/user/banned/presentation fail closed; staff/admin controls and reports navigation: OK');
})().catch(error => { console.error(error); process.exitCode = 1; });
