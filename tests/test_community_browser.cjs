const assert = require('node:assert/strict');
const { chromium } = require('playwright-core');
(async () => {
  let options = { headless: true };
  if (process.env.FORBIRDS_SERVERLESS_BROWSER === '1') {
    const packaged = require('@sparticuz/chromium').default;
    options = { ...options, executablePath: await packaged.executablePath(), args: packaged.args.filter(arg => arg !== '--single-process' && !arg.includes('disable-web-security') && !arg.includes('allow-running-insecure-content')) };
  }
  const browser = await chromium.launch(options);
  const base = process.env.FORBIRDS_TEST_URL, data = JSON.parse(process.env.FORBIRDS_COMMUNITY_FIXTURE);
  const errors = [], dialogs = [];
  async function user(name) {
    const ctx = await browser.newContext();
    await ctx.addInitScript(() => { if (!localStorage.getItem('forbirds-language')) localStorage.setItem('forbirds-language', 'en'); });
    const page = await ctx.newPage();
    const authTrace = [];
    page.on('response', async response => {
      if (!/\/api\/(?:session|auth\/login)$/.test(response.url())) return;
      try {
        const data = await response.json();
        // Deliberately omit tokens, credentials and cookies from CI diagnostics.
        authTrace.push({ path: new URL(response.url()).pathname, status: response.status(), user: data.data?.user?.id, error: data.error?.code });
      } catch { /* The response may be interrupted by navigation. */ }
    });
    page.on('pageerror', e => errors.push(e.message));
    page.on('dialog', async d => { dialogs.push(d.type()); await d.dismiss(); });
    if (name) {
      let releaseSession, releaseBootstrap, sawLogin = false, bootstrapStarted;
      const hold = new Promise(resolve => { releaseSession = resolve; });
      const bootstrapHold = new Promise(resolve => { releaseBootstrap = resolve; });
      const bootstrapRequest = new Promise(resolve => { bootstrapStarted = resolve; });
      if (name === 'normal') {
        let first = true;
        await ctx.route('**/api/session', async route => { if (first) { first = false; await hold; } await route.continue(); });
        await ctx.route('**/api/reactions', async route => { bootstrapStarted(); await bootstrapHold; await route.continue(); });
        page.on('request', request => { if (request.url().endsWith('/api/auth/login')) sawLogin = true; });
      }
      await page.goto(base + '/community.html?view=messages');
      await page.locator('#auth-form [name=username]').fill(name);
      await page.locator('#auth-form [name=password]').fill(process.env.FORBIRDS_TEST_PASSWORD);
      await page.locator('#auth-form button[value=login]').click();
      if (name === 'normal') {
        await page.waitForTimeout(100);
        assert.equal(sawLogin, false, 'login must wait for initial session/CSRF');
        releaseSession();
        await bootstrapRequest;
        await page.waitForTimeout(100);
        assert.equal(sawLogin, false, 'login must drain bootstrap reads before rotating the session');
        releaseBootstrap();
      }
      try { await page.locator('#account-name').getByRole('link', { name, exact: true }).waitFor(); }
      catch (error) { console.error('Login diagnostics:', name, await page.locator('#notice').textContent(), errors, authTrace); throw error; }
    }
    return page;
  }
  try {
    const normal = await user('normal'), recipient = await user('trusted'), staff = await user('moderator'), guest = await user(null);
    await guest.goto(base + '/community.html?view=people&q=normal&sort=posts');
    await guest.locator('.person-card').waitFor();
    assert.equal(await guest.locator('.person-card').count(), 1);
    assert.equal(await guest.getByRole('link', { name: 'Send a message', exact: true }).count(), 0);
    await normal.goto(base + '/profile.html?id=' + data.trusted);
    await normal.locator('#profile-actions').getByRole('link', { name: 'Send a message', exact: true }).click();
    const draft = normal.locator('.message-composer textarea');
    await draft.fill('Private message <script>window.DM_XSS=1</script>');
    await normal.getByRole('button', { name: 'Send message', exact: true }).click();
    await normal.waitForURL(/conversation=/);
    await normal.locator('.direct-message').waitFor();
    const conversationUrl = normal.url();
    assert.equal(await normal.evaluate(() => window.DM_XSS), undefined);
    assert.equal(await normal.locator('.direct-message script').count(), 0);
    await recipient.goto(conversationUrl);
    await recipient.locator('.direct-message').waitFor();
    await recipient.locator('.message-composer textarea').fill('Reply without review');
    await recipient.getByRole('button', { name: 'Send message', exact: true }).click();
    await recipient.getByText('Message sent.', { exact: true }).waitFor();
    assert.equal(await recipient.locator('.direct-message').count(), 2);
    await normal.reload();
    await normal.locator('.direct-message').filter({ hasText: 'Reply without review' }).waitFor();
    await recipient.locator('.direct-message').first().getByRole('button', { name: 'Report', exact: true }).click();
    const dialog = recipient.locator('.community-dialog');
    await dialog.getByLabel('Describe the issue (10–4000 bytes)').fill('Please review this specific message');
    await dialog.getByLabel('Share only this direct message with moderators. The rest of the conversation stays private.').check();
    await dialog.getByRole('button', { name: 'Submit report', exact: true }).click();
    await dialog.getByRole('link', { name: 'View my report', exact: true }).click();
    await recipient.locator('.report-detail').waitFor();
    await staff.goto(base + '/community.html?view=reports');
    await staff.locator('.report-list-item').first().click();
    await staff.locator('.report-detail').waitFor();
    assert.match(await staff.locator('.report-evidence').innerText(), /Private message/);
    assert.ok(!(await staff.locator('.report-evidence').innerText()).includes('Reply without review'));
    await staff.getByLabel('Report status', { exact: true }).last().selectOption('resolved');
    await staff.getByLabel('Assignee', { exact: true }).selectOption('me');
    await staff.getByLabel('Reply to reporter', { exact: true }).fill('Reviewed by the moderation team');
    await staff.getByLabel('Internal note (staff only)', { exact: true }).fill('Private staff case note');
    await staff.getByRole('button', { name: 'Save decision', exact: true }).click();
    await staff.locator('.report-detail').getByText('Resolved', { exact: true }).first().waitFor();
    await recipient.reload();
    await recipient.getByText('Reviewed by the moderation team', { exact: true }).waitFor();
    assert.ok(!(await recipient.locator('.report-detail').innerText()).includes('Private staff case note'));
    await staff.goto(conversationUrl);
    await staff.locator('#notice.error').waitFor();
    assert.equal(await staff.locator('.direct-message').count(), 0);
    await recipient.goto(conversationUrl);
    await recipient.getByRole('button', { name: 'Block person', exact: true }).click();
    await recipient.getByRole('button', { name: 'Unblock person', exact: true }).waitFor();
    assert.equal(await recipient.getByRole('button', { name: 'Send message', exact: true }).isDisabled(), true);
    await recipient.getByRole('button', { name: 'Unblock person', exact: true }).click();
    await recipient.getByRole('button', { name: 'Block person', exact: true }).waitFor();
    await recipient.getByRole('button', { name: 'Archive conversation', exact: true }).click();
    await recipient.waitForURL(/view=messages$/);
    assert.equal(await recipient.locator('.conversation-item').count(), 0);
    await normal.goto(base + '/post.html?id=' + data.root.thread_id);
    await normal.locator('#post-' + data.root.post_id).getByRole('button', { name: 'Report', exact: true }).click();
    await normal.locator('.community-dialog').waitFor();
    await normal.getByRole('button', { name: 'Cancel', exact: true }).click();
    await normal.goto(base + '/community.html?view=people');
    await normal.locator('.person-card').first().waitFor();
    await normal.getByRole('button', { name: 'Find people', exact: true }).waitFor();
    await normal.setViewportSize({ width: 390, height: 844 });
    assert.equal(await normal.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    await normal.locator('#language-switch').click();
    try { await normal.getByRole('button', { name: 'Найти пользователей', exact: true }).waitFor(); }
    catch (error) {
      console.error('Language switch diagnostics:', await normal.evaluate(() => ({
        lang: document.documentElement.lang, saved: localStorage.getItem('forbirds-language'),
        switcher: document.querySelector('#language-switch')?.textContent,
        notice: document.querySelector('#notice')?.textContent,
        buttons: [...document.querySelectorAll('#community-content button')].map(b => b.textContent),
      })), { errors, dialogs });
      throw error;
    }
    assert.deepEqual(dialogs, []);
    assert.deepEqual(errors, []);
    console.log('Community directory, profile entry, private messaging, reports/consent, staff workflow, privacy, blocks, archive, RU/EN and mobile: OK');
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
