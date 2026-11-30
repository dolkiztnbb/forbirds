const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('public/moderation.js', 'utf8')
  .replace(/^import .*;\n/gm, '')
  .replace('export function moderationUI', 'function moderationUI');
const element = (tag, text, className) => ({
  tag, text, className, children: [], classList: { add() {} },
  append(...children) { this.children.push(...children); },
});
const context = vm.createContext({
  t: text => text,
  document: { createDocumentFragment: () => element('#fragment') },
});
vm.runInContext(source + '\nthis.moderationUI = moderationUI;', context);

let isStaff = false;
const ui = context.moderationUI({
  node: element,
  button: label => element('button', label),
  staff: () => isStaff,
  admin: () => false,
});
const user = { id: 2, username: 'normal', avatar_url: '/avatars/noavatar.png', description: '' };
for (const canManage of [false, true]) {
  const tools = ui.profileTools(user, canManage);
  assert.equal(tools.tag, '#fragment', 'non-staff never see a moderation fieldset or legend');
  assert.equal(tools.children.length, 0);
}
isStaff = true;
const protectedProfile = ui.profileTools(user, false);
assert.equal(protectedProfile.tag, '#fragment', 'staff see no tools on a protected/self profile');
assert.equal(protectedProfile.children.length, 0);
const tools = ui.profileTools(user, true);
assert.equal(tools.tag, 'fieldset');
assert.equal(tools.className, 'mod-tools profile-moderation');
assert.equal(tools.children[0].tag, 'legend');
assert.equal(tools.children[0].text, 'Модерация профиля');
assert.equal(tools.children.filter(child => child.tag === 'button').length, 6);
assert.equal(tools.children[1].disabled, true, 'missing avatar cannot be deleted');
assert.equal(tools.children[4].disabled, true, 'empty description cannot be deleted');
console.log('Profile moderation UI: no panel without staff/target permissions, authorized controls preserved: OK');
