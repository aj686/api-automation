// Phase 14: the master prompt section 99 path, clicked in real Chromium.
// Run with scripts/browser-e2e.sh (throwaway Playwright container). /demo is the
// app's demo/ folder (read-only), /out receives screenshots.
import { chromium } from 'playwright';

const BASE = 'http://api-automation.local';
const PROJECT = 'Zz Browser E2E';
const SLUG = 'zz-browser-e2e';

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
// E2E_THEME=dark (or light) runs the same steps in that theme, for screenshots of both.
if (process.env.E2E_THEME) await page.addInitScript((theme) => { try { localStorage.setItem('theme', theme) } catch (e) {} }, process.env.E2E_THEME);
const problems = [];
// With E2E_ALLOW_HOT=1 a running `npm run dev` is tolerated: only errors for its own
// origin (unreachable from this container) are ignored; anything else still fails.
const hotOrigin = process.env.E2E_HOT_ORIGIN || '';
page.on('console', (m) => {
  if (m.type() !== 'error') return;
  if (hotOrigin && (m.location().url || '').startsWith(hotOrigin)) return;
  problems.push('console: ' + m.text() + (m.location().url ? ' (' + m.location().url + ')' : ''));
});
page.on('pageerror', (e) => problems.push('pageerror: ' + e.message));
// E2E_DEBUG=1: print every Livewire call (methods only, never payloads) and its HTTP status.
if (process.env.E2E_DEBUG) {
  page.on('request', (r) => { if (r.url().includes('/livewire') && r.method() === 'POST') { const m = (r.postData() || '').match(/"method":"[a-zA-Z]+"/g); console.log('   -> livewire', m ? m.join(',') : '(property updates)'); } });
  page.on('response', (r) => { if (r.url().includes('/livewire') && r.request().method() === 'POST') console.log('   <-', r.status()); });
}

let n = 0;
const shot = async (name) => page.screenshot({ path: `/out/${String(++n).padStart(2, '0')}-${name}.png`, fullPage: true });
const step = async (name, fn) => {
  const t = Date.now();
  try {
    await fn();
    console.log(`PASS  ${name} (${Date.now() - t} ms)`);
  } catch (e) {
    console.log(`FAIL  ${name}: ${e.message.split('\n')[0]}`);
    await shot('FAILED-' + name.replace(/\W+/g, '-'));
    throw e;
  }
};
const rail = () => page.getByRole('navigation', { name: 'Main' });
const sidePanel = () => page.getByRole('complementary', { name: 'Sidebar' });
const expectText = (text, timeout = 15000) => page.getByText(text, { exact: false }).first().waitFor({ timeout });

try {
  await step('dashboard loads with Runner OK', async () => {
    await page.goto(BASE + '/');
    await expectText('Runner OK');
    await shot('dashboard');
  });

  await step('keyboard: first Tab focuses the skip link with a visible outline', async () => {
    await page.keyboard.press('Tab');
    const focus = await page.evaluate(() => {
      const el = document.activeElement;
      const cs = getComputedStyle(el);
      return { text: el.textContent.trim(), outline: cs.outlineStyle, width: cs.outlineWidth };
    });
    if (focus.text !== 'Skip to content' || focus.outline === 'none' || focus.width === '0px') {
      throw new Error('focus ' + JSON.stringify(focus));
    }
    await page.keyboard.press('Tab');
    const second = await page.evaluate(() => ({ text: document.activeElement.textContent.trim(), outline: getComputedStyle(document.activeElement).outlineStyle }));
    if (second.outline === 'none') throw new Error('second focus has no outline ' + JSON.stringify(second));
    await shot('focus-ring');
  });

  await step('create project', async () => {
    await page.goto(BASE + '/projects');
    await page.locator('#name').fill(PROJECT);
    await page.getByRole('button', { name: 'Create project' }).click();
    await page.waitForURL(`**/projects/${SLUG}`);
    await expectText('needs at least one');
  });

  await step('create environment and import the demo environment file', async () => {
    // Workspace shell (D-040): the rail switches the side panel; its "New" link opens the form.
    await rail().getByRole('button', { name: 'Environments' }).click();
    await sidePanel().getByRole('link', { name: 'New' }).click();
    await page.waitForURL(`**/projects/${SLUG}/environments**`);
    await page.locator('#name').fill('Docker');
    await page.getByRole('button', { name: 'Create environment' }).click();
    await page.waitForURL(`**/projects/${SLUG}/environments/docker`);
    await page.locator('#importFile').setInputFiles('/demo/environments/webstack-docker.postman_environment.json');
    await page.waitForTimeout(1500); // upload finishes in the background
    await page.getByRole('button', { name: 'Import', exact: true }).click();
    await expectText('Imported: 2 added, 0 updated.');
    await expectText('http://nginx');
    // The new environment is the active one, top right.
    if (! (await page.locator('#active-environment').innerText()).includes('Docker')) throw new Error('Docker is not the active environment');
    await shot('environment');
  });

  await step('import the demo collection', async () => {
    await rail().getByRole('button', { name: 'Collections' }).click();
    await sidePanel().getByRole('link', { name: /Import/ }).first().click();
    await page.waitForURL(`**/projects/${SLUG}/collections**`);
    await page.locator('#collectionFile').setInputFiles('/demo/collections/api-automation-self-check.postman_collection.json');
    await page.waitForTimeout(1500);
    // <x-dropdown> (D-040): pick by clicking the option.
    await page.locator('#kind').click();
    await page.getByRole('listbox').getByRole('option', { name: 'smoke' }).click();
    if (! (await page.locator('#kind').innerText()).includes('smoke')) throw new Error('kind dropdown did not take "smoke"');
    // Keyboard: ArrowDown opens it, Escape closes it and returns focus.
    await page.locator('#kind').focus();
    await page.keyboard.press('ArrowDown');
    await page.getByRole('listbox').waitFor();
    await page.keyboard.press('Escape');
    await page.getByRole('listbox').waitFor({ state: 'hidden' });
    await page.getByRole('button', { name: 'Import collection' }).click();
    await expectText('Imported API Automation self-check (3 requests).');
    await page.reload();
    await sidePanel().getByText('API Automation self-check').waitFor();
    await shot('collections');
  });

  await step('press Run and get PASS 6/6', async () => {
    await rail().getByRole('link', { name: 'Overview' }).click();
    await page.waitForURL(`**/projects/${SLUG}`);
    await page.getByRole('button', { name: 'Run', exact: true }).click();
    await expectText('QUEUED', 10000).catch(() => {}); // may already have moved on
    await expectText('6/6 passed', 90000);
    await shot('run-passed');
  });

  await step('open the run: request cards with payloads, filters, log (D-037)', async () => {
    await page.locator('#main').getByRole('link', { name: /API Automation self-check → Docker/ }).first().click();
    await page.waitForURL('**/runs/*');
    await expectText('Results');
    const cards = () => page.locator('article[wire\\:key^="request-"]');
    if ((await cards().count()) !== 3) throw new Error(`expected 3 request cards, saw ${await cards().count()}`);

    // The response body is readable without clicking anything.
    const refused = cards().filter({ hasText: 'API refuses a call without a token' });
    await refused.getByText('Missing or invalid API token.').waitFor({ timeout: 5000 });
    if (!(await refused.getByText('Missing or invalid API token.').isVisible())) throw new Error('response body not visible without a click');
    await refused.getByText('401 Unauthorized').waitFor();

    // Tabs switch in the browser.
    await refused.getByRole('tab', { name: 'Response headers' }).click();
    await refused.getByText('Content-Type', { exact: true }).waitFor({ timeout: 5000 });
    if (await refused.getByText('Missing or invalid API token.').isVisible()) throw new Error('body still visible on the headers tab');
    await refused.getByRole('tab', { name: 'Request' }).click();
    await refused.getByText('Request headers').waitFor();

    // Accordion: the header folds the card; "Expand all" opens every card again.
    await refused.getByRole('button', { name: /API refuses a call without a token/ }).click();
    await page.waitForFunction(() => [...document.querySelectorAll('article[wire\\:key^="request-"]')].some((a) => a.querySelector('[aria-expanded="false"]')), null, { timeout: 5000 });
    await refused.getByText('Request headers').waitFor({ state: 'hidden', timeout: 5000 }); // folded card hides its payload
    await page.getByRole('button', { name: 'Collapse all' }).click();
    await page.waitForFunction(() => document.querySelectorAll('article[wire\\:key^="request-"] [aria-expanded="true"]').length === 0, null, { timeout: 5000 });
    await page.getByRole('button', { name: 'Expand all' }).click();
    await page.waitForFunction(() => document.querySelectorAll('article[wire\\:key^="request-"] [aria-expanded="false"]').length === 0, null, { timeout: 5000 });
    await refused.getByText('Request headers').waitFor();

    await page.locator('label:has(input[name="resultFilter"])', { hasText: 'Failed' }).click();
    await expectText('No results match this filter.');
    await page.locator('label:has(input[name="resultFilter"])', { hasText: 'Passed' }).click();
    await page.waitForFunction(() => document.querySelectorAll('article[wire\\:key^="request-"]').length === 3, null, { timeout: 10000 });
    await page.getByText('Execution log').click();
    await expectText('status is 200');
    await shot('run-detail');
  });

  await step('collection workbench: tree, request tabs, Ctrl+S save, Send shows the response (D-038)', async () => {
    // Open the collection from the side panel's tree, then switch requests there (no page load).
    await rail().getByRole('button', { name: 'Collections' }).click();
    const tree = sidePanel();
    await tree.getByRole('link', { name: 'API Automation self-check', exact: true }).click();
    await page.waitForURL('**/collections/api-automation-self-check**');
    await tree.getByText('API refuses a call without a token').waitFor();
    await tree.getByText('Unknown API path is a clean 404').waitFor();
    await tree.getByRole('link', { name: /Health page/ }).click();
    await page.waitForFunction(() => document.querySelector('#form-name')?.value === 'Health page', null, { timeout: 10000 });
    const openTabs = page.getByRole('navigation', { name: 'Open tabs' });
    await openTabs.getByRole('link', { name: /Health page/ }).waitFor({ timeout: 5000 });

    for (const tab of ['Authorization', 'Headers', 'Body']) {
      await page.getByRole('tab', { name: new RegExp('^' + tab) }).click();
      await page.locator(`#panel-${{ Authorization: 'auth', Headers: 'headers', Body: 'body' }[tab]}`).waitFor({ state: 'visible', timeout: 5000 });
    }
    await page.getByRole('tab', { name: /^Scripts/ }).click();
    if (!(await page.locator('#script-test').inputValue()).includes('pm.test')) throw new Error('test script not shown');

    await page.locator('#form-name').fill('Health page (edited)');
    await page.locator('#form-name').blur();
    // In the page, not the tab bar (its hidden ", unsaved changes" label also matches).
    await page.locator('#main').getByText('Unsaved').first().waitFor({ timeout: 15000 });
    await page.keyboard.press('Control+s');
    await expectText('Saved Health page (edited).');

    await page.getByRole('button', { name: 'Send', exact: true }).click();
    await page.getByRole('heading', { name: 'Response' }).waitFor({ timeout: 10000 });
    await page.locator('article[wire\\:key^="request-"]').first().waitFor({ timeout: 60000 });
    await page.locator('article[wire\\:key^="request-"]').first().getByText('200 OK').waitFor({ timeout: 10000 });
    await shot('workbench-send');
  });

  await step('runner: drag, untick, move up, stop on error, run in the chosen order (D-038)', async () => {
    await page.getByRole('navigation', { name: 'Collection' }).getByRole('button', { name: /Runner/ }).click();
    await expectText('Run 3 of 3 requests');
    await page.getByRole('navigation', { name: 'Open tabs' }).getByRole('link', { name: /Runner/ }).waitFor({ timeout: 5000 });
    const rows = page.locator('ol[aria-label="Requests in run order"] > li');
    const order = async () => (await rows.allInnerTexts()).map((t) => (t.match(/(Health page \(edited\)|API refuses a call without a token|Unknown API path is a clean 404)/) || [t])[0]);

    // Drag by the handle (SortableJS via wire:sort), at human speed: faster moves
    // fall inside Sortable's 150 ms animation and only the first swap counts.
    // The first drag after load must work too (it did not before D-040).
    const drag = async (fromIdx, toIdx) => {
      const h = await rows.nth(fromIdx).locator('[wire\\:sort\\:handle]').boundingBox();
      const t = await rows.nth(toIdx).boundingBox();
      const x = h.x + h.width / 2, y0 = h.y + h.height / 2, y1 = t.y + t.height / 4;
      await page.mouse.move(x, y0);
      await page.mouse.down();
      for (let i = 1; i <= 20; i++) { await page.mouse.move(x, y0 + (y1 - y0) * (i / 20)); await page.waitForTimeout(40); }
      await page.mouse.up();
      await page.waitForTimeout(1000);
    };
    await drag(2, 0);
    let now = await order();
    if (now.join('|') !== 'Unknown API path is a clean 404|Health page (edited)|API refuses a call without a token') throw new Error('drag gave ' + now.join(' | '));

    await rows.filter({ hasText: 'Unknown API path' }).locator('input[type="checkbox"]').uncheck();
    await expectText('Run 2 of 3 requests');
    await page.getByRole('button', { name: 'Move API refuses a call without a token up' }).click();
    await page.waitForFunction(() => document.querySelectorAll('ol[aria-label="Requests in run order"] > li')[1]?.innerText.includes('API refuses'), null, { timeout: 5000 });
    await page.getByLabel(/Stop run if an error occurs/).check();
    await shot('runner');

    await page.getByRole('button', { name: /Run 2 of 3 requests/ }).click();
    await page.waitForURL('**/runs/*');
    await expectText('API refuses a call without a token → Health page (edited) · stop on error');
    await expectText('Results', 90000);
    const cards = page.locator('article[wire\\:key^="request-"]');
    await page.waitForFunction(() => document.querySelectorAll('article[wire\\:key^="request-"]').length === 2, null, { timeout: 90000 });
    if (!(await cards.nth(0).innerText()).includes('API refuses')) throw new Error('first card is not the first chosen request');
    if (!(await cards.nth(1).innerText()).includes('Health page (edited)')) throw new Error('second card is not the edited Health page');
    await shot('run-sequence');
  });

  await step('workspace: close a tab, drag the side panel and the request/response divider (D-040)', async () => {
    await page.goto(`${BASE}/projects/${SLUG}/collections/api-automation-self-check?pane=runner`);
    const openTabs = page.getByRole('navigation', { name: 'Open tabs' });
    await openTabs.getByRole('link', { name: /Runner/ }).waitFor({ timeout: 5000 });
    const before = await openTabs.getByRole('link').count();
    await page.getByRole('button', { name: /^Close Runner/ }).click();
    await page.waitForFunction((n) => document.querySelectorAll('nav[aria-label="Open tabs"] a').length === n - 1, before, { timeout: 10000 });

    const width = async () => (await page.locator('#sidebar-panel').boundingBox()).width;
    const start = await width();
    const sep = await page.getByRole('separator', { name: 'Resize the side panel' }).boundingBox();
    await page.mouse.move(sep.x + 3, sep.y + 200); await page.mouse.down();
    await page.mouse.move(sep.x + 90, sep.y + 200, { steps: 8 }); await page.mouse.up();
    if ((await width()) < start + 60) throw new Error(`side panel did not widen (${start} → ${await width()})`);

    await page.locator('nav[aria-label="Open tabs"] a', { hasText: 'Health page' }).first().click();
    const split = page.getByRole('separator', { name: 'Resize request and response' });
    await split.waitFor({ timeout: 10000 });
    // Response sits under the request; dragging the divider down makes the request taller.
    const body = page.locator('[data-stack-body]');
    const h0 = (await body.boundingBox()).height;
    const s = await split.boundingBox();
    const response = await page.locator('[aria-label="Resize request and response"] + div').boundingBox();
    if (response.y < s.y + s.height) throw new Error('response is not below the request');
    await page.mouse.move(s.x + s.width / 2, s.y + s.height / 2); await page.mouse.down();
    await page.mouse.move(s.x + s.width / 2, s.y + s.height / 2 + 100, { steps: 8 }); await page.mouse.up();
    const h1 = (await body.boundingBox()).height;
    if (h1 < h0 + 60) throw new Error(`request pane did not grow (${h0} → ${h1})`);
    await shot('workspace');
  });

  await step('capture URL: create, enable, receive a call, credential header kept as [present]', async () => {
    await page.goto(`${BASE}/projects/${SLUG}/captures`);
    await page.locator('#name').fill('Hook');
    await page.getByRole('button', { name: 'Create capture URL' }).click();
    await expectText('shown only once');
    const url = (await page.locator('dt:has-text("From your PC") + dd code').innerText()).trim();
    if (!/\/capture\/\d+\/[A-Za-z0-9]{40}$/.test(url)) throw new Error('unexpected URL ' + url);

    // Disabled: refused.
    const refused = await fetch(url + '/orders/paid', { method: 'POST' });
    if (refused.status !== 404) throw new Error('disabled bucket answered ' + refused.status);

    await page.getByRole('button', { name: 'Enable', exact: true }).click();
    await expectText('Enabled');
    const res = await fetch(url + '/orders/paid', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: 'Bearer YOUR_ACCESS_TOKEN_e2e' },
      body: JSON.stringify({ order: 7, status: 'paid', amount: 25.5 }),
    });
    if (res.status !== 200) throw new Error('capture answered ' + res.status);

    await expectText('/orders/paid', 15000); // page polls every 5 s
    await page.locator('#main details summary').first().click();
    await expectText('[present]');
    const html = await page.content();
    if (html.includes('YOUR_ACCESS_TOKEN_e2e')) throw new Error('credential value rendered');
    await shot('captures');
  });

  await step('settings page shows the API state without the token', async () => {
    await page.goto(BASE + '/settings');
    await expectText('Automation API (n8n)');
    await shot('settings');
  });

  // wire:confirm opens a native confirm(); accept the next one only.
  const acceptNextDialog = () => page.once('dialog', (d) => d.accept());

  await step('environment variables: add, add secret, edit, disable, enable, delete', async () => {
    await page.goto(`${BASE}/projects/${SLUG}/environments/docker`);
    const row = (key) => page.locator('tbody tr', { has: page.locator('th', { hasText: new RegExp('^' + key + '$') }) });

    await page.locator('#newKey').fill('e2e_note');
    await page.locator('#newValue').fill('first value');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await row('e2e_note').getByText('first value').waitFor({ timeout: 10000 });

    await page.locator('#newKey').fill('e2e_secret');
    await page.getByLabel('Secret', { exact: true }).check();
    await page.locator('#newValue').fill('YOUR_PASSWORD_e2e');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await row('e2e_secret').getByLabel('hidden secret value').waitFor({ timeout: 10000 });
    if ((await page.content()).includes('YOUR_PASSWORD_e2e')) throw new Error('secret value rendered after saving');

    await row('e2e_note').getByRole('button', { name: 'Edit' }).click();
    await page.locator('#editValue').fill('second value');
    await page.getByRole('button', { name: 'Save variable' }).click();
    await row('e2e_note').getByText('second value').waitFor({ timeout: 10000 });

    // A secret's edit form never shows the value; leaving it empty keeps it.
    await row('e2e_secret').getByRole('button', { name: 'Edit' }).click();
    if ((await page.locator('#editValue').inputValue()) !== '') throw new Error('secret value prefilled in the edit form');
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.locator('#editValue').waitFor({ state: 'detached', timeout: 5000 });

    await row('e2e_note').getByRole('button', { name: 'Disable' }).click();
    await row('e2e_note').getByText('Disabled', { exact: true }).waitFor({ timeout: 10000 });
    await row('e2e_note').getByRole('button', { name: 'Enable' }).click();
    await row('e2e_note').getByText('Disabled', { exact: true }).waitFor({ state: 'detached', timeout: 10000 });

    for (const key of ['e2e_note', 'e2e_secret']) {
      acceptNextDialog();
      await row(key).getByRole('button', { name: 'Delete' }).click();
      await row(key).waitFor({ state: 'detached', timeout: 10000 });
    }
    // The demo variables are untouched.
    await row('base_url').waitFor();
    await shot('variables');
  });

  await step('side panel tree: add, rename, duplicate, move, delete (request and folder)', async () => {
    await page.goto(`${BASE}/projects/${SLUG}/collections/api-automation-self-check`);
    await rail().getByRole('button', { name: 'Collections' }).click();
    const tree = sidePanel();
    const names = async () => (await tree.locator('li[wire\\:key^="panel-"] span.truncate').allInnerTexts()).map((t) => t.trim());
    const menu = async (name, action) => {
      await tree.getByLabel('Actions for ' + name, { exact: true }).first().click();
      await tree.locator('details[open]').getByRole('button', { name: action, exact: true }).click();
    };
    const waitNames = async (want, label) => {
      const end = Date.now() + 10000;
      let now = [];
      while (Date.now() < end) { now = await names(); if (want(now)) return now; await page.waitForTimeout(200); }
      throw new Error(label + ': tree is ' + now.join(' | '));
    };

    await menu('API Automation self-check', 'Add request');
    await waitNames((n) => n.includes('New request'), 'add request');

    await menu('New request', 'Rename');
    await tree.locator('#panel-rename').fill('E2E temp');
    await tree.locator('#panel-rename').press('Enter');
    await waitNames((n) => n.includes('E2E temp') && !n.includes('New request'), 'rename');

    await menu('E2E temp', 'Duplicate');
    await waitNames((n) => n.includes('E2E temp copy'), 'duplicate');

    // The copy sits right after the original; Move up swaps them.
    let n = await names();
    if (n.indexOf('E2E temp copy') !== n.indexOf('E2E temp') + 1) throw new Error('copy not after the original: ' + n.join(' | '));
    await menu('E2E temp copy', 'Move up');
    await waitNames((m) => m.indexOf('E2E temp copy') === m.indexOf('E2E temp') - 1, 'move up');
    await menu('E2E temp copy', 'Move down');
    await waitNames((m) => m.indexOf('E2E temp copy') === m.indexOf('E2E temp') + 1, 'move down');

    // Add folder starts the rename at once.
    await menu('API Automation self-check', 'Add folder');
    await tree.locator('#panel-rename').waitFor({ timeout: 10000 });
    await tree.locator('#panel-rename').fill('E2E folder');
    await tree.getByRole('button', { name: 'OK', exact: true }).click();
    await waitNames((m) => m.includes('E2E folder'), 'add folder');
    await menu('E2E folder', 'Add request');
    await waitNames((m) => m.filter((x) => x === 'New request').length === 1, 'add request in folder');
    await shot('tree-actions');

    // Deleting the folder deletes what is in it.
    for (const name of ['E2E folder', 'E2E temp copy', 'E2E temp']) {
      acceptNextDialog();
      await menu(name, 'Delete');
      await waitNames((m) => !m.includes(name), 'delete ' + name);
    }
    n = await names();
    if (n.includes('New request')) throw new Error('request inside the deleted folder is still there');
    for (const kept of ['Health page (edited)', 'API refuses a call without a token', 'Unknown API path is a clean 404']) {
      if (!n.includes(kept)) throw new Error(kept + ' is gone: ' + n.join(' | '));
    }
  });

  await step('runs list: status filters, show sends, project filter', async () => {
    // This project has: the 6/6 run (PASS), one Send (PASS, trigger send), the run sequence (PASS).
    await page.goto(BASE + '/runs');
    const rows = page.locator('tbody tr[wire\\:key^="run-"]');
    const countIs = (want) => page.waitForFunction((w) => document.querySelectorAll('tbody tr[wire\\:key^="run-"]').length === w, want, { timeout: 10000 });
    await page.locator('#projectFilter').click();
    await page.getByRole('listbox').getByRole('option', { name: PROJECT }).click();
    await countIs(2);
    for (const text of await rows.allInnerTexts()) if (!text.includes(PROJECT)) throw new Error('row from another project: ' + text);

    await page.getByLabel('Show sends').check();
    await countIs(3);
    await rows.filter({ hasText: 'send' }).first().waitFor();
    await page.getByLabel('Show sends').uncheck();
    await countIs(2);

    const status = (label) => page.locator('label:has(input[name="status"])', { hasText: label }).click();
    await status('Passed');
    await countIs(2);
    await status('Failed');
    await expectText('No runs match this filter.');
    await status('Errors');
    await expectText('No runs match this filter.');
    await status('All');
    await countIs(2);
    await shot('runs-filters');
  });

  await step('replace the collection file, then cancel a slow run', async () => {
    await page.goto(`${BASE}/projects/${SLUG}/collections`);
    await page.getByRole('button', { name: 'Replace file' }).click();
    await page.locator('#replacementFile').setInputFiles('/browser/fixtures/slow.postman_collection.json');
    await page.waitForTimeout(1500); // upload finishes in the background
    await page.getByRole('button', { name: 'Replace', exact: true }).click();
    await expectText('Replaced the file of API Automation self-check.');
    // The tree now shows the new file's single request.
    // Off the collection's own page its tree starts folded.
    await rail().getByRole('button', { name: 'Collections' }).click();
    await sidePanel().getByLabel('Show or hide the requests of API Automation self-check').click();
    await sidePanel().getByText('Slow health page').waitFor({ timeout: 10000 });
    if (await sidePanel().getByText('Unknown API path is a clean 404').count()) throw new Error('old requests still in the tree');

    await rail().getByRole('link', { name: 'Overview' }).click();
    await page.waitForURL(`**/projects/${SLUG}`);
    // Open the new run, not the newest one before it.
    const firstRun = page.locator('#main').getByRole('link', { name: /API Automation self-check → Docker/ }).first();
    const before = await firstRun.getAttribute('href');
    await page.getByRole('button', { name: 'Run', exact: true }).click();
    await page.waitForFunction((old) => {
      const a = [...document.querySelectorAll('#main a')].find((x) => /API Automation self-check → Docker/.test(x.textContent));
      return a && a.getAttribute('href') !== old;
    }, before, { timeout: 15000 });
    await firstRun.click();
    await page.waitForURL('**/runs/*');
    await expectText('RUNNING', 30000);
    await page.getByRole('button', { name: 'Cancel run' }).click();
    await expectText('CANCELLED', 30000);
    // The side panel's History follows without a reload (it polls while a run is active).
    await rail().getByRole('button', { name: 'History' }).click();
    await sidePanel().locator('li[wire\\:key^="panel-run-"]').first().getByText('CANCELLED').waitFor({ timeout: 15000 });
    await shot('run-cancelled');
  });

  // D-047: needs an app that runs an older release than GitHub's latest (see browser-e2e.sh).
  if (process.env.E2E_EXPECT_UPDATE) await step("what's new: pill, notes in English and Malay, Escape, hide until the next version", async () => {
    await page.goto(BASE + '/settings');
    const pill = page.locator('[data-update-notice]');
    await pill.waitFor({ timeout: 15000 }); // deferred: loads after the page
    await page.locator('#main').getByText(/is available\./).waitFor();
    await pill.click();
    const dialog = page.getByRole('dialog', { name: "What's new" });
    await dialog.waitFor({ timeout: 5000 });
    await dialog.getByRole('button', { name: 'Bahasa Melayu' }).click();
    if ((await dialog.getByRole('button', { name: 'Bahasa Melayu' }).getAttribute('aria-pressed')) !== 'true') throw new Error('language button not pressed');
    await shot('whats-new');
    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'hidden', timeout: 5000 });
    await page.getByRole('button', { name: /^Hide the notice for v/ }).click();
    await pill.waitFor({ state: 'hidden', timeout: 5000 });
    await page.reload();
    await page.locator('#main').getByText(/is available\./).waitFor({ timeout: 15000 });
    if (await pill.isVisible()) throw new Error('hidden pill came back after a reload');
    await page.evaluate(() => { localStorage.removeItem('update-dismissed'); localStorage.removeItem('release-notes-lang'); });
  });

  await step('delete the project by typing its name', async () => {
    await page.goto(`${BASE}/projects/${SLUG}`);
    await page.locator('#confirmName').fill(PROJECT);
    await page.getByRole('button', { name: 'Delete project' }).click();
    await page.waitForURL('**/projects');
    await expectText(`Deleted project ${PROJECT}. Its run history was kept.`);
  });
} finally {
  await browser.close();
  if (problems.length) {
    console.log('BROWSER ERRORS:\n  ' + problems.join('\n  '));
    process.exitCode = 1;
  } else {
    console.log('no browser console errors');
  }
}
