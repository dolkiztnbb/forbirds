/* Script-disabled browser smoke test. This is NOT an actual IE5 execution. */
const assert = require('node:assert/strict');
const { chromium } = require('playwright-core');
(async () => {
  let options = { headless: true };
  if (process.env.FORBIRDS_SERVERLESS_BROWSER === '1') {
    const packaged = require('@sparticuz/chromium').default;
    options = { ...options, executablePath: await packaged.executablePath(), args: packaged.args.filter(arg => arg !== '--single-process' && !arg.includes('disable-web-security') && !arg.includes('allow-running-insecure-content')) };
  }
  const browser = await chromium.launch(options);
  const base = process.env.FORBIRDS_TEST_URL;
  const fixture = JSON.parse(process.env.FORBIRDS_UI_FIXTURE);
  const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 1024, height: 768 } });
  const page = await context.newPage(), failures = [], scripts = [];
  page.on('response', response => { if (response.status() >= 400) failures.push(response.url()); });
  page.on('request', request => { if (request.resourceType() === 'script') scripts.push(request.url()); });
  try {
    await page.goto(base + '/old.html?lang=en');
    await page.getByText('Recent posts', { exact: true }).waitFor();
    assert.equal(await page.locator('script').count(), 0);
    assert.match(await page.locator('.title').first().evaluate(el => getComputedStyle(el).backgroundImage), /\/static\/old\/title.gif/);
    assert.ok(await page.locator('.banner img').evaluateAll(images => images.every(img => img.complete && img.naturalWidth > 0)));
    await page.getByRole('link', { name: 'All topics', exact: true }).click();
    await page.locator('form').first().locator('[name=q]').fill('Legacy browser topic');
    await page.locator('form').first().locator('[type=submit]').click();
    assert.match(page.url(), /old\.html\?/);
    assert.match(page.url(), /lang=en/);
    await page.locator('.post-header').getByRole('link', { name: 'Legacy browser topic', exact: true }).click();
    assert.match(page.url(), /view=thread/);
    await page.getByRole('link', { name: 'Next', exact: true }).click();
    assert.match(page.url(), /page=2/);
    await page.locator('#post-' + fixture.target).waitFor({ state: 'attached' });
    await page.goto(base + '/old.html?view=post&id=' + fixture.target + '&lang=en#post-' + fixture.target);
    await page.locator('#post-' + fixture.target).waitFor({ state: 'attached' });
    await page.getByRole('link', { name: 'Previous', exact: true }).click();
    await page.locator('.post-author').first().getByRole('link', { name: 'admin', exact: true }).click();
    assert.match(page.url(), /view=profile/);
    await page.getByText('User posts', { exact: true }).waitFor();
    await page.getByRole('link', { name: 'People', exact: true }).click();
    await page.getByRole('link', { name: 'normal', exact: true }).click();
    assert.match(page.url(), /view=profile/);
    await page.goto(base + '/old.html?section_id=' + fixture.section + '&lang=en');
    await page.getByText('Recent posts', { exact: true }).waitFor();
    assert.equal(await page.locator('.recent-section').count(), 0);
    await page.getByRole('link', { name: 'Русский', exact: true }).click();
    await page.getByText('Недавние посты', { exact: true }).waitFor();
    assert.match(page.url(), /section_id=/);
    // A modern decoder verifies that the tiny generated GIF strips are valid images.
    const decoded = await page.evaluate(async () => {
      const heights = { title: 25, sub: 30, sidebar: 1024, post: 256, file: 110 };
      const result = [];
      for (const [name, height] of Object.entries(heights)) {
        const image = document.createElement('img'); image.src = '/static/old/' + name + '.gif';
        await image.decode();
        result.push([name, image.naturalWidth === 1 && image.naturalHeight === height]);
      }
      return result;
    });
    assert.ok(decoded.every(([, valid]) => valid), JSON.stringify(decoded));
    assert.deepEqual(scripts, []);
    assert.deepEqual(failures, []);
    console.log('Legacy reader without page JavaScript: navigation, search, pagination, reply anchors, profiles, language and GIF decoding: OK');
  } catch (error) {
    throw new Error(error.message + '\nURL: ' + page.url() + '\n' + (await page.locator('body').innerText()).slice(0, 4000));
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
