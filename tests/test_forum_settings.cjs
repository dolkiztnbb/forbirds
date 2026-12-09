const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const input = {}, footer = {}, uploads = {}, bio = {}, avatar = {};
const nodes = {
  '[data-forum-footer]': [footer], '[data-upload-limits]': [uploads],
  '#post-form [name=body]': [input],
};
const context = vm.createContext({
  t: (text, values) => text.replace(/\{(\w+)\}/g, (_, key) => values[key]),
  document: {
    querySelectorAll: selector => nodes[selector] || [],
    querySelector: selector => ({ '#profile-bio-help': bio, '#profile-avatar-help': avatar })[selector],
  },
});
vm.runInContext(fs.readFileSync('public/forum-settings.js', 'utf8')
  .replace(/^import .*;\n/gm, '').replace(/export /g, '') + '\nthis.apply = applyForumSettings;', context);
context.apply({ forum_name: '<Custom forum>', forum_footer: '<Footer>', post_body_max: 999,
  title_max: 100, description_max: 123, max_files: 3, max_file_bytes: 111, max_post_bytes: 222, avatar_max_bytes: 333 });
assert.equal(context.document.title, '<Custom forum>');
assert.equal(footer.textContent, '<Footer>', 'branding assigned as text, not HTML');
assert.equal(input.maxLength, 999);
assert.match(uploads.textContent, /3.*111.*222/);
assert.match(bio.textContent, /123/);
assert.match(avatar.textContent, /333/);
console.log('Public forum settings: branding uses text, form constraints and displayed limits follow server settings: OK');
