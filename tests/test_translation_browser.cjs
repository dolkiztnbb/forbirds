const assert = require('node:assert/strict');
const { chromium } = require('playwright-core');
(async () => {
  let options = { headless: true };
  if (process.env.FORBIRDS_SERVERLESS_BROWSER === '1') {
    const packaged = require('@sparticuz/chromium').default;
    options = { ...options, executablePath: await packaged.executablePath(), args: packaged.args.filter(arg => arg !== '--single-process' && !arg.includes('disable-web-security') && !arg.includes('allow-running-insecure-content')) };
  }
  const browser = await chromium.launch(options);
  const base = process.env.FORBIRDS_TEST_URL, { topic, reply } = JSON.parse(process.env.FORBIRDS_TRANSLATION_FIXTURE);
  const errors = [], requests = [];
  try {
    const context = await browser.newContext();
    await context.addInitScript(() => { if (!localStorage.getItem('forbirds-language')) localStorage.setItem('forbirds-language', 'ru'); });
    const page = await context.newPage();
    page.on('pageerror', error => errors.push(error.message));
    page.on('request', request => { if (request.url().includes('/translation?')) requests.push(request.url()); });
    await page.goto(base + '/post.html?id=' + topic.thread_id);
    const root = page.locator('#post-' + topic.post_id), answer = page.locator('#post-' + reply.post_id);
    const translate = root.getByRole('button', { name: 'Перевести на английский', exact: true });
    await translate.waitFor();
    await answer.getByRole('button', { name: 'Перевести на английский', exact: true }).waitFor();
    assert.equal(requests.length, 0, 'no automatic translation');
    await translate.click();
    await root.getByRole('button', { name: 'Показать оригинал', exact: true }).waitFor();
    assert.match(await root.locator('.post-translation-text').innerText(), /Translated: Привет!/);
    assert.equal(await root.locator('.post-body').isVisible(), false);
    assert.equal(await root.locator('.post-translation').getAttribute('lang'), 'en');
    assert.match(requests[0], /target=en$/);
    assert.equal(await page.evaluate(() => window.TRANSLATION_XSS), undefined);
    assert.equal(await root.locator('.post-translation script').count(), 0);
    assert.equal(await answer.locator('.post-body').isVisible(), true, 'other posts unchanged');
    await root.getByRole('button', { name: 'Показать оригинал', exact: true }).click();
    assert.equal(await root.locator('.post-body').isVisible(), true);
    assert.equal(await root.locator('.post-translation').isVisible(), false);
    // Error leaves original intact, re-enables retry and is inline, not an alert.
    await page.route('**/translation?*', route => route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ error: { message: 'Translation unavailable' } }) }));
    await translate.click();
    await root.locator('[role=status]').filter({ hasText: 'Translation unavailable' }).waitFor();
    assert.equal(await root.locator('.post-body').isVisible(), true);
    assert.equal(await translate.isEnabled(), true);
    await page.unroute('**/translation?*');
    await translate.click();
    await root.getByRole('button', { name: 'Показать оригинал', exact: true }).waitFor();
    await page.locator('#language-switch').click();
    const toRussian = root.getByRole('button', { name: 'Translate to Russian', exact: true });
    await toRussian.waitFor();
    await toRussian.click();
    await root.getByRole('button', { name: 'Show original', exact: true }).waitFor();
    assert.equal(await root.locator('.post-translation').getAttribute('lang'), 'ru');
    assert.match(requests.at(-1), /target=ru$/);
    await page.setViewportSize({ width: 390, height: 844 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    assert.deepEqual(errors, []);
    console.log('Post translation: RU/EN direction, real PHP proxy, inline text-only output, original toggle, per-post isolation, errors/retry and mobile: OK');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
