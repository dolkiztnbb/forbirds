/* Optional real-browser CSS regression; no backend data or network required. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright-core');
(async () => {
  let options = { headless: true };
  if (process.env.FORBIRDS_SERVERLESS_BROWSER === '1') {
    const packaged = require('@sparticuz/chromium').default;
    options = { ...options, executablePath: await packaged.executablePath(), args: packaged.args.filter(arg => arg !== '--single-process' && !arg.includes('disable-web-security') && !arg.includes('allow-running-insecure-content')) };
  }
  const browser = await chromium.launch(options);
  const css = ['general', 'app'].map(name => fs.readFileSync('public/' + name + '.css', 'utf8')).join('\n');
  const components = `
    <fieldset class="mod-tools"><legend>Moderation</legend><button>Approve</button><button>Move post</button><button>Block attachment</button></fieldset>
    <div class="thread-live"><span>Connected</span><button>Reconnect</button></div>
    <div class="profile-flag-picker"><label>Flag</label><select><option>Country name</option></select></div>
    <div class="post-reactions"><button class="reaction-button"><img alt="" width="24" height="24">12</button><button class="reaction-add">+</button></div>
    <div class="composer-emoji-options"><button class="composer-emoji"><img alt="" width="24" height="24">Emoji</button></div>
    <div class="reaction-picker-header"><strong>Choose a reaction</strong><button>Close</button></div>
    <div class="reaction-picker-options"><button class="reaction-option"><img alt="" width="32" height="32">Reaction name</button></div>
    <div class="image-viewer-header"><strong>${'long-filename'.repeat(12)}.png</strong><a href="#">Download</a><button>Close</button></div>
    <div class="move-dialog"><div class="move-search"><input aria-label="Search"><button>Search</button></div><div class="move-actions"><button>Cancel</button><button>Move</button></div></div>
    <div class="post-translation-controls"><button>Translate</button><select><option>English</option></select><small>Translation help</small></div>
    <nav class="dashboard-personal"><a href="#">My profile</a><a href="#">My posts</a></nav>
    <div class="moderation-privacy"><label><input type="checkbox">${'Identity setting '.repeat(8)}</label></div>
    <nav class="community-tabs"><a href="#">Directory</a><a href="#">Private messages</a><a href="#">Reports</a></nav>
    <div class="community-filters"><label>Filter <select><option>All statuses</option></select></label><button>Apply</button></div>
    <div class="community-actions"><button>Send a message</button><a class="community-primary-link" href="#">View report</a></div>
    <form class="community-form"><label><input type="checkbox">${'Checkbox explanation '.repeat(8)}</label></form>
    <div class="message-history"><article class="direct-message">Received message</article><article class="direct-message own">Sent message</article></div>
    <a class="report-list-item" href="#"><b>Report title</b><span class="community-badge">Open</span><small>Updated recently</small></a>
    <div class="community-live"><span>Connected</span><button>Retry</button></div>`;
  const page = await browser.newPage();
  await page.route('**/*', route => route.abort());
  try {
    for (const name of ['index', 'post', 'dashboard', 'profile', 'community']) {
      const html = fs.readFileSync('public/' + name + '.html', 'utf8')
        .replace(/<script\b[^>]*>[\s\S]*?<\/script>/gi, '')
        .replace(/<link\b[^>]*>/gi, '').replace('</head>', '<style>' + css + '</style></head>');
      for (const width of [1280, 375, 320]) {
        await page.setViewportSize({ width, height: 900 });
        await page.setContent(html);
        for (const loggedIn of [false, true]) {
          await page.evaluate(loggedIn => {
            document.querySelector('#auth-form').hidden = loggedIn;
            document.querySelector('#account').hidden = !loggedIn;
            document.querySelector('#account-name').textContent = 'Username';
            document.querySelector('#language-switch').hidden = false;
            document.querySelector('#language-switch').textContent = 'English';
            for (const selector of ['#profile-link', '#my-link', '#queue-link']) {
              const link = document.querySelector(selector); if (link) link.hidden = !loggedIn;
            }
          }, loggedIn);
          const header = await page.locator('header .sub').evaluate(el => {
            const style = getComputedStyle(el), box = el.getBoundingClientRect();
            return { display: style.display, align: style.textAlign, color: style.color, padding: style.paddingLeft,
              gradient: style.backgroundImage, height: box.height, right: box.right,
              overflow: [...el.querySelectorAll('*')].filter(child => {
                const rect = child.getBoundingClientRect();
                return rect.width && (rect.right > box.right + 1 || rect.bottom > box.bottom + 1 || rect.left < box.left - 1);
              }).map(child => child.outerHTML) };
          });
          assert.equal(header.display, 'block');
          assert.equal(header.align, 'center');
          assert.equal(header.color, 'rgb(255, 255, 255)');
          assert.equal(header.padding, '5px');
          assert.match(header.gradient, /rgb\(233, 234, 235\).*rgb\(134, 135, 135\)/);
          assert.ok(header.height >= 30);
          assert.ok(header.right <= width);
          assert.deepEqual(header.overflow, [], `${name}/${width}/${loggedIn}: header controls remain inside the strip`);
          assert.equal(await page.locator('#auth-form').isVisible(), !loggedIn);
          assert.equal(await page.locator('#account').isVisible(), loggedIn);
        }
        assert.deepEqual(await page.evaluate(() => [...document.querySelectorAll('*')].filter(el => /^(inline-)?flex$/.test(getComputedStyle(el).display)).map(el => el.outerHTML)), []);
      }
    }
    for (const width of [1280, 375, 320]) {
      await page.setViewportSize({ width, height: 900 });
      await page.setContent('<style>' + css + '</style>' + components);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `components overflow at ${width}px`);
      const messages = await page.locator('.direct-message').evaluateAll(els => els.map(el => {
        const r = el.getBoundingClientRect(); return { left: r.left, right: r.right };
      }));
      assert.ok(messages[1].left > messages[0].left, 'own messages remain on the right');
      assert.deepEqual(await page.evaluate(() => [...document.querySelectorAll('*')].filter(el => /^(inline-)?flex$/.test(getComputedStyle(el).display)).map(el => el.outerHTML)), []);
    }
    console.log('Original .sub colors/centering, wrapping guest/staff controls, no flex, component overflow and message alignment at 1280/375/320px: OK');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
