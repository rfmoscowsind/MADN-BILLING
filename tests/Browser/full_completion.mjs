import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { isAbsolute, join } from 'node:path';
import { pathToFileURL } from 'node:url';

const names = [
    'owner desktop login through the real UI',
    'second owner session through the mobile UI',
    'opaque session inventory and scoped revocation',
    'fresh login and logout invalidate only the current browser session',
    'isolation exception saved through the UI',
    'isolation exception survives panel reload',
    'stale UI save reports conflict and preserves the newer decision',
    'read-only staff can inspect but cannot change an isolation exception',
    'isolation exception can be ended through the UI',
    'no browser runtime errors or requests outside the isolated application',
];
const cases = names.map(name => ({ name, status: 'not_run' }));
const csrf = new WeakMap();
const pageErrors = [];
let externalRequests = 0;
let apiResponses = 0;
let browser;
let stage = 'configuration';
let step = 'validate isolated runtime';
let baselineExceptionVersion = null;
let finalExceptionVersion = null;
let lastVersionCheck = null;

function required(name) {
    const value = process.env[name];
    assert.ok(value, `Required synthetic QA input is missing: ${name}`);
    return value;
}

function uuid(value) {
    assert.match(value, /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i, 'Expected a synthetic fixture UUID.');
    return value.toLowerCase();
}

async function run(index, operation) {
    stage = names[index];
    step = names[index];
    try {
        await operation();
        cases[index].status = 'passed';
    } catch (error) {
        cases[index].status = 'failed';
        cases[index].error_type = error?.name ?? 'Error';
        throw error;
    }
}

function assertExceptionVersion(record, expected) {
    lastVersionCheck = { expected, observed: Number.isSafeInteger(record?.version) ? record.version : null };
    assert.equal(record?.version, expected, 'Isolation exception version must advance exactly once per successful decision.');
}

async function api(page, path, method = 'GET', body) {
    assert.ok(path.startsWith('/') && !path.startsWith('//'));
    const result = await page.evaluate(async ({ path, method, body, token }) => {
        const response = await fetch('/api/v1' + path, {
            method, credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(10000),
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: response.status, payload: await response.json(), cache: response.headers.get('cache-control') };
    }, { path, method, body, token: csrf.get(page) ?? '' });
    if (result.payload.meta?.csrf_token) csrf.set(page, result.payload.meta.csrf_token);
    return result;
}

async function login(page, base, credentials) {
    await page.goto(base.href, { waitUntil: 'domcontentloaded' });
    await page.getByRole('heading', { name: 'Masuk', exact: true }).waitFor();
    await page.getByLabel('Nomor HP', { exact: true }).fill(credentials.phone);
    await page.getByLabel('Password', { exact: true }).fill(credentials.password);
    const [response] = await Promise.all([
        page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/auth/login' && response.request().method() === 'POST'),
        page.getByRole('button', { name: 'Masuk', exact: true }).click(),
    ]);
    assert.equal(response.status(), 200, 'Synthetic fixture login must succeed without an MFA challenge.');
    const payload = await response.json();
    csrf.set(page, payload.meta.csrf_token);
    await page.locator('#identity-heading').filter({ hasText: /^Halo,/ }).waitFor();
    return payload.data;
}

async function newPage(base, viewport) {
    const context = await browser.newContext({ viewport });
    await context.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== base.origin && !['data:', 'blob:'].includes(url.protocol)) {
            externalRequests++;
            await route.abort();
            return;
        }
        await route.continue();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    page.on('pageerror', () => pageErrors.push('pageerror'));
    page.on('response', response => {
        if (new URL(response.url()).pathname.startsWith('/api/v1/')) apiResponses++;
    });
    return { context, page };
}

async function openExceptionPanel(page, organization, customer, location, subscription) {
    const organizationPicker = page.getByRole('combobox', { name: 'Organisasi', exact: true });
    if (await organizationPicker.count()) await organizationPicker.selectOption(String(organization));
    await page.getByRole('navigation', { name: 'Menu administrasi organisasi' })
        .getByRole('button', { name: 'Pelanggan', exact: true }).click();
    const workspace = page.locator('.customer-workspace');
    await workspace.getByLabel('Pencarian', { exact: true }).fill(customer.name);
    await Promise.all([
        page.waitForResponse(response => {
            const url = new URL(response.url());
            return url.pathname === `/api/v1/organizations/${organization}/customers` && url.searchParams.get('q') === customer.name;
        }),
        workspace.getByRole('button', { name: 'Cari', exact: true }).click(),
    ]);
    const customerRow = workspace.locator(':scope > ul.admin-records > li').filter({ has: page.getByText(customer.name, { exact: true }) });
    await customerRow.getByRole('button', { name: 'Lokasi', exact: true }).click();
    const locations = workspace.locator('section[aria-labelledby="customer-locations-heading"]');
    const locationRow = locations.locator(':scope > ul.admin-records > li').filter({ has: page.getByText(location.label, { exact: true }) });
    await locationRow.getByRole('button', { name: 'Layanan', exact: true }).click();
    const serviceRow = page.locator('li').filter({ has: page.getByText(subscription, { exact: true }) });
    await serviceRow.getByRole('button', { name: 'Pengecualian isolir', exact: true }).click();
    const panel = page.getByRole('heading', { name: 'Pengecualian isolir otomatis', exact: true }).locator('xpath=ancestor::section[1]');
    await panel.locator('button:enabled').filter({ hasText: /^Muat ulang$/ }).waitFor({ state: 'visible' });
    await panel.getByText(/^(Pengecualian aktif|Pengecualian kedaluwarsa|Isolir otomatis mengikuti aturan billing)/).waitFor();
    return panel;
}

async function panelRequest(page, panel, path, method, button) {
    const [response] = await Promise.all([
        page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + path && response.request().method() === method),
        panel.getByRole('button', { name: button, exact: true }).click(),
    ]);
    const payload = await response.json();
    // Await the component's finally/render cycle as well as the network response.
    await panel.locator('button:enabled').filter({ hasText: /^Muat ulang$/ }).waitFor({ state: 'visible' });
    return { status: response.status(), payload };
}

let result;
try {
    const base = new URL(required('QA_BASE_URL'));
    assert.ok(['http:', 'https:'].includes(base.protocol) && ['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Browser QA is restricted to loopback.');
    assert.equal(base.username + base.password + base.search + base.hash, '', 'The QA URL cannot contain credentials, query or fragment.');
    assert.equal(base.pathname, '/', 'Use the isolated application root URL.');
    const modulePath = required('QA_PLAYWRIGHT_MODULE');
    assert.ok(isAbsolute(modulePath), 'Use an existing absolute QA Playwright module path.');
    const { chromium } = await import(pathToFileURL(modulePath).href);
    browser = await chromium.launch({
        headless: true, executablePath: required('QA_CHROMIUM_EXECUTABLE'),
        args: process.env.QA_BROWSER_NO_SANDBOX === '1' ? ['--no-sandbox', '--disable-dev-shm-usage'] : ['--disable-dev-shm-usage'],
    });
    const owner = { phone: required('QA_PHONE'), password: required('QA_PASSWORD') };
    const organization = Number(required('QA_ORGANIZATION_ID'));
    assert.ok(Number.isSafeInteger(organization) && organization > 0);
    const customerId = uuid(required('QA_CUSTOMER_ID'));
    const locationId = uuid(required('QA_LOCATION_ID'));
    const subscription = uuid(required('QA_SERVICE_IDS').split(',')[0]);
    const path = `/organizations/${organization}/subscriptions/${subscription}/isolation-exception`;
    const primary = await newPage(base, { width: 1365, height: 900 });
    const victim = await newPage(base, { width: 390, height: 844 });
    let identity;
    let panel;
    let customer;
    let location;
    let currentRecord;
    const initialReason = 'Synthetic browser isolation exception';
    const concurrentReason = 'Synthetic concurrent reviewed decision';

    await run(0, async () => {
        identity = await login(primary.page, base, owner);
        assert.ok(identity.organizations.some(org => org.id === organization && org.permissions.includes('billing.configure')));
    });
    await run(1, async () => {
        const second = await login(victim.page, base, owner);
        assert.equal(second.id, identity.id);
    });
    await run(2, async () => {
        const own = await api(primary.page, '/me/sessions');
        const other = await api(victim.page, '/me/sessions');
        assert.equal(own.status, 200);
        assert.equal(other.status, 200);
        assert.match(own.cache, /no-store/);
        for (const row of own.payload.data) assert.match(row.id, /^[a-f0-9]{64}$/);
        const current = own.payload.data.find(row => row.current);
        const target = other.payload.data.find(row => row.current);
        assert.ok(current && target && current.id !== target.id);
        assert.equal((await api(primary.page, `/me/sessions/${current.id}`, 'DELETE')).status, 409);
        assert.equal((await api(primary.page, `/me/sessions/${target.id}`, 'DELETE')).status, 200);
        assert.equal((await api(victim.page, '/me')).status, 401);
        assert.equal((await api(primary.page, '/me')).status, 200);
        assert.equal((await api(primary.page, `/me/sessions/${target.id}`, 'DELETE')).status, 404);
    });
    await run(3, async () => {
        const renewed = await login(victim.page, base, owner);
        assert.equal(renewed.id, identity.id);
        const oldCookies = await victim.context.cookies();
        const [response] = await Promise.all([
            victim.page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/auth/logout' && response.request().method() === 'POST'),
            victim.page.getByRole('button', { name: 'Keluar', exact: true }).click(),
        ]);
        assert.equal(response.status(), 200);
        await victim.page.getByRole('heading', { name: 'Masuk', exact: true }).waitFor();
        await victim.context.clearCookies();
        await victim.context.addCookies(oldCookies);
        assert.equal((await api(victim.page, '/me')).status, 401);
        assert.equal((await api(primary.page, '/me')).status, 200);
    });
    await run(4, async () => {
        step = 'read the exact customer and service location';
        const account = await api(primary.page, `/organizations/${organization}/customers/${customerId}`);
        const sites = await api(primary.page, `/organizations/${organization}/customers/${customerId}/locations`);
        assert.equal(account.status, 200);
        assert.equal(sites.status, 200);
        customer = account.payload.data;
        location = sites.payload.data.data.find(row => row.id === locationId);
        assert.ok(location, 'The exact synthetic service location must be in the fixture.');
        step = 'read the existing isolation exception version';
        const initial = await api(primary.page, path);
        assert.equal(initial.status, 200);
        assert.equal(initial.payload.data.subscription_id, subscription);
        const version = initial.payload.data.version;
        assert.ok(Number.isSafeInteger(version) && version >= 0 && version <= 2147483644,
            'The synthetic fixture needs room for three versioned decisions.');
        baselineExceptionVersion = version;
        currentRecord = initial.payload.data;
        step = 'open the isolation exception panel with its current version';
        panel = await openExceptionPanel(primary.page, organization, customer, location, subscription);
        step = 'enter the approved synthetic exception through the UI';
        await panel.getByRole('checkbox', { name: 'Beri pengecualian isolir otomatis untuk layanan ini', exact: true }).check();
        await panel.getByLabel('Berlaku sampai (WIB, opsional)', { exact: true }).fill(currentRecord.as_of_wib);
        await panel.getByLabel('Alasan keputusan', { exact: true }).fill(initialReason);
        step = 'save the UI decision at the next version';
        const saved = await panelRequest(primary.page, panel, path, 'PUT', 'Simpan pengecualian');
        assert.equal(saved.status, 200);
        assertExceptionVersion(saved.payload.data, baselineExceptionVersion + 1);
        assert.equal(saved.payload.data.subscription_id, subscription);
        assert.equal(saved.payload.data.enabled, true);
        assert.equal(saved.payload.data.active, true);
        assert.equal(saved.payload.data.expires_on, currentRecord.as_of_wib);
        assert.equal(saved.payload.data.reason, initialReason);
        currentRecord = saved.payload.data;
    });
    await run(5, async () => {
        const loaded = await panelRequest(primary.page, panel, path, 'GET', 'Muat ulang');
        assert.equal(loaded.status, 200);
        assertExceptionVersion(loaded.payload.data, baselineExceptionVersion + 1);
        assert.deepEqual(loaded.payload.data, currentRecord);
        await panel.getByRole('checkbox', { name: 'Beri pengecualian isolir otomatis untuk layanan ini', exact: true }).waitFor();
        assert.equal(await panel.getByRole('checkbox').isChecked(), true);
        assert.equal(await panel.getByLabel('Alasan keputusan', { exact: true }).inputValue(), initialReason);
    });
    await run(6, async () => {
        step = 'save an independent decision at the second new version';
        const newer = await api(primary.page, path, 'PUT', {
            enabled: true, expires_on: currentRecord.expires_on, reason: concurrentReason, expected_version: currentRecord.version,
        });
        assert.equal(newer.status, 200);
        assertExceptionVersion(newer.payload.data, baselineExceptionVersion + 2);
        step = 'submit the stale panel decision and require a conflict';
        await panel.getByLabel('Alasan keputusan', { exact: true }).fill('Synthetic stale UI decision');
        const stale = await panelRequest(primary.page, panel, path, 'PUT', 'Simpan pengecualian');
        assert.equal(stale.status, 409);
        await panel.getByRole('alert').waitFor();
        step = 'read back the complete preserved newer decision';
        const preserved = await api(primary.page, path);
        assert.equal(preserved.status, 200);
        assertExceptionVersion(preserved.payload.data, baselineExceptionVersion + 2);
        assert.deepEqual(preserved.payload.data, newer.payload.data);
        assert.equal(preserved.payload.data.reason, concurrentReason);
        assert.equal(preserved.payload.data.active, true);
        await panelRequest(primary.page, panel, path, 'GET', 'Muat ulang');
        currentRecord = preserved.payload.data;
    });
    if (process.env.QA_READER_PHONE && process.env.QA_READER_PASSWORD) {
        await run(7, async () => {
            const reader = await newPage(base, { width: 1365, height: 900 });
            const readIdentity = await login(reader.page, base, { phone: process.env.QA_READER_PHONE, password: process.env.QA_READER_PASSWORD });
            const member = readIdentity.organizations.find(org => org.id === organization);
            assert.ok(member && !member.permissions.includes('billing.configure'));
            const readPanel = await openExceptionPanel(reader.page, organization, customer, location, subscription);
            assert.equal(await readPanel.getByRole('button', { name: 'Simpan pengecualian', exact: true }).count(), 0);
            assert.equal(await readPanel.getByRole('checkbox').count(), 0);
            await readPanel.getByText(concurrentReason, { exact: true }).waitFor();
            assert.equal((await api(reader.page, path, 'PUT', {
                enabled: false, expires_on: null, reason: 'Synthetic forbidden change', expected_version: currentRecord.version,
            })).status, 403);
            const preserved = await api(primary.page, path);
            assert.equal(preserved.status, 200);
            assertExceptionVersion(preserved.payload.data, baselineExceptionVersion + 2);
            assert.deepEqual(preserved.payload.data, currentRecord);
            assert.equal(preserved.payload.data.active, true);
        });
    } else {
        cases[7].status = 'skipped';
        cases[7].reason = 'Read-only synthetic staff fixture credentials were not supplied.';
    }
    await run(8, async () => {
        step = 'end the exception through the current UI version';
        await panel.getByRole('checkbox', { name: 'Beri pengecualian isolir otomatis untuk layanan ini', exact: true }).uncheck();
        await panel.getByLabel('Alasan keputusan', { exact: true }).fill('End synthetic browser isolation exception');
        const ended = await panelRequest(primary.page, panel, path, 'PUT', 'Simpan pengecualian');
        assert.equal(ended.status, 200);
        assertExceptionVersion(ended.payload.data, baselineExceptionVersion + 3);
        assert.equal(ended.payload.data.subscription_id, subscription);
        assert.equal(ended.payload.data.active, false);
        assert.equal(ended.payload.data.enabled, false);
        assert.equal(ended.payload.data.expires_on, null);
        assert.equal(ended.payload.data.reason, 'End synthetic browser isolation exception');
        finalExceptionVersion = ended.payload.data.version;
    });
    await run(9, async () => {
        assert.equal(pageErrors.length, 0);
        assert.equal(externalRequests, 0);
    });
    result = { ok: cases.every(item => item.status === 'passed'), evidence: 'real Chromium UI and real same-origin API in isolated QA' };
} catch (error) {
    result = { ok: false, failed_stage: stage, failed_step: step, error_type: error?.name ?? 'Error' };
} finally {
    if (browser) await browser.close();
}

for (const item of cases) if (item.status === 'not_run') {
    item.status = 'skipped';
    item.reason = 'A prior required step failed.';
}
result = {
    ...result, cases, passed: cases.filter(item => item.status === 'passed').length,
    failed: cases.filter(item => item.status === 'failed').length,
    skipped: cases.filter(item => item.status === 'skipped').length,
    api_responses: apiResponses, page_errors: pageErrors.length, external_requests: externalRequests,
    isolation_exception_versions: { baseline: baselineExceptionVersion, final: finalExceptionVersion, last_check: lastVersionCheck },
    fixture_cleanup: 'Private launcher owns synthetic database cleanup; this runner does not claim cleanup.',
};
if (process.env.QA_ARTIFACT_DIR) {
    assert.ok(isAbsolute(process.env.QA_ARTIFACT_DIR));
    await mkdir(process.env.QA_ARTIFACT_DIR, { recursive: true, mode: 0o700 });
    await writeFile(join(process.env.QA_ARTIFACT_DIR, 'full-completion-result.json'), JSON.stringify(result, null, 2) + '\n', { mode: 0o600 });
}
console.log(JSON.stringify(result, null, 2));
process.exitCode = result.ok ? 0 : 1;
