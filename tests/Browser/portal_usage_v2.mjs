import assert from 'node:assert/strict';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { isAbsolute, join } from 'node:path';
import { pathToFileURL } from 'node:url';

// Run only against the dedicated loopback browser database and actual isolated
// NOC bridge. The private fixture contains synthetic ownership and expected
// retained totals; this harness never manufactures or intercepts API responses.
const names = [
    'verified customer opens the actual service without staff permissions',
    'default raw usage preserves the five-minute API and chart',
    'seven-day selection reads actual complete hourly ownership buckets',
    'thirty-day selection reads actual complete daily ownership buckets',
    'retained usage chart and controls fit the mobile viewport',
    'revoked session discards the stale usage request and clears the chart',
    'fresh login restores access to the same owned retained service',
    'no browser runtime errors, unexpected writes or external requests',
];
const cases = names.map(name => ({ name, status: 'not_run' }));
const csrf = new WeakMap();
const metrics = { api_responses: 0, page_errors: 0, external_requests: 0, unexpected_writes: 0, server_errors: 0 };
const observations = {};
let browser;
let result;
let stage = 'configuration';
let artifactDirectory;
let revocableSession;

function required(name) {
    const value = process.env[name];
    assert.ok(value, `Missing synthetic QA input ${name}`);
    return value;
}

function uuid(value) {
    assert.match(value, /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i, 'Expected a synthetic fixture UUID.');
    return value.toLowerCase();
}

async function run(index, operation) {
    stage = names[index];
    try {
        await operation();
        cases[index].status = 'passed';
    } catch (error) {
        cases[index].status = 'failed';
        cases[index].error_type = error?.name ?? 'Error';
        throw error;
    }
}

async function api(page, path, method = 'GET') {
    assert.ok(path.startsWith('/') && !path.startsWith('//'));
    const response = await page.evaluate(async ({ path, method, token }) => {
        const answer = await fetch('/api/v1' + path, {
            method, credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(10000),
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
        });
        return { status: answer.status, payload: await answer.json() };
    }, { path, method, token: csrf.get(page) ?? '' });
    if (response.payload.meta?.csrf_token) csrf.set(page, response.payload.meta.csrf_token);
    return response;
}

async function newPage(base) {
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== base.origin && !['data:', 'blob:'].includes(url.protocol)) {
            metrics.external_requests++;
            await route.abort();
        } else if (!['GET', 'HEAD'].includes(request.method())
            && !(request.method() === 'POST' && url.pathname === '/api/v1/auth/login')
            && !(request.method() === 'DELETE' && revocableSession && url.pathname === '/api/v1/me/sessions/' + revocableSession)) {
            metrics.unexpected_writes++;
            await route.abort();
        } else {
            await route.continue();
        }
    });
    const page = await context.newPage();
    page.setDefaultTimeout(12000);
    page.on('pageerror', () => metrics.page_errors++);
    page.on('response', response => {
        if (new URL(response.url()).pathname.startsWith('/api/v1/')) {
            metrics.api_responses++;
            if (response.status() >= 500) metrics.server_errors++;
        }
    });
    return page;
}

async function login(page, base) {
    await page.goto(base.href, { waitUntil: 'domcontentloaded' });
    await page.getByRole('heading', { name: 'Masuk', exact: true }).waitFor();
    await page.getByLabel('Nomor HP', { exact: true }).fill(required('QA_PORTAL_PHONE'));
    await page.getByLabel('Password', { exact: true }).fill(required('QA_PORTAL_PASSWORD'));
    const [response] = await Promise.all([
        page.waitForResponse(row => new URL(row.url()).pathname === '/api/v1/auth/login' && row.request().method() === 'POST'),
        page.getByRole('button', { name: 'Masuk', exact: true }).click(),
    ]);
    assert.equal(response.status(), 200, 'Verified synthetic portal login must succeed.');
    const payload = await response.json();
    assert.deepEqual(payload.data.organizations, [], 'The customer must have no staff membership.');
    csrf.set(page, payload.meta.csrf_token);
    await page.getByRole('region', { name: 'Portal pelanggan', exact: true }).waitFor();
    await page.locator('.connection-card').first().waitFor();
}

async function usageResponse(page, path, action) {
    const [response] = await Promise.all([
        page.waitForResponse(row => new URL(row.url()).pathname === '/api/v1' + path && row.request().method() === 'GET'),
        action(),
    ]);
    return { response, url: new URL(response.url()), payload: await response.json() };
}

function instant(value) {
    const number = Date.parse(value);
    assert.ok(Number.isFinite(number), 'Expected a real UTC timestamp.');
    return number;
}

function sum(rows, key) {
    return rows.filter(row => row[key] !== null).reduce((total, row) => total + BigInt(row[key]), 0n).toString();
}

async function assertRetained(page, answer, resolution, hours, fixture) {
    assert.equal(answer.response.status(), 200, 'The actual configured NOC bridge must serve retained data.');
    assert.equal(answer.url.searchParams.get('source'), 'radius');
    assert.equal(answer.url.searchParams.get('resolution_seconds'), String(resolution));
    const requestedFrom = instant(answer.url.searchParams.get('from'));
    const requestedUntil = instant(answer.url.searchParams.get('until'));
    assert.equal(requestedUntil - requestedFrom, hours * 3600000);
    assert.equal(requestedUntil % (resolution * 1000), 0, 'UI requests only completed UTC periods.');
    const data = answer.payload.data;
    assert.equal(data.interval_seconds, resolution);
    assert.equal(instant(data.ownership_start), instant(fixture.ownership_start));
    const expectedFrom = Math.ceil(Math.max(requestedFrom, instant(fixture.ownership_start)) / (resolution * 1000)) * resolution * 1000;
    assert.equal(instant(data.from), expectedFrom, 'The backend clamps to the full bucket after current ownership.');
    assert.equal(instant(data.until), requestedUntil);
    assert.ok(Array.isArray(data.buckets) && data.buckets.length > 0 && data.buckets.length <= 500);
    let previous = -Infinity;
    for (const row of data.buckets) {
        const start = instant(row.bucket_utc);
        assert.ok(start > previous && start >= expectedFrom && start + resolution * 1000 <= requestedUntil);
        assert.equal(start % (resolution * 1000), 0);
        assert.ok(Number.isInteger(row.valid_intervals) && row.valid_intervals >= 0);
        for (const key of ['download_bytes', 'upload_bytes']) {
            assert.ok(row[key] === null || /^(0|[1-9][0-9]*)$/.test(row[key]));
        }
        previous = start;
    }
    const expected = fixture.expected[String(resolution)];
    assert.ok(expected && /^[1-9][0-9]*$/.test(expected.download_bytes) && /^[1-9][0-9]*$/.test(expected.upload_bytes), 'The prepared fixture must contain known nonzero retained observations.');
    assert.equal(sum(data.buckets, 'download_bytes'), expected.download_bytes);
    assert.equal(sum(data.buckets, 'upload_bytes'), expected.upload_bytes);
    assert.equal(data.buckets.filter(row => row.valid_intervals > 0).length, expected.valid_buckets);
    assert.equal(data.buckets.reduce((total, row) => total + row.boundary_excluded, 0), expected.boundary_excluded);
    const chart = page.getByRole('region', { name: 'Grafik pemakaian terukur', exact: true });
    await chart.locator('svg.actual-chart').waitFor();
    assert.equal(await chart.locator('svg.actual-chart > g').count(), data.buckets.length);
    assert.equal(await chart.locator('rect.chart-bars').count(), data.buckets.filter(row => row.download_bytes !== null).length);
    assert.equal(await chart.locator('rect.chart-bars-secondary').count(), data.buckets.filter(row => row.upload_bytes !== null).length);
    await chart.getByText(resolution === 3600 ? /^Interval per jam\./ : /^Interval harian\./).waitFor();
    observations[String(resolution)] = {
        returned_buckets: data.buckets.length, valid_buckets: expected.valid_buckets,
        download_bytes: expected.download_bytes, upload_bytes: expected.upload_bytes,
        ownership_boundary_checked: true, complete_utc_buckets_checked: true,
    };
}

try {
    const base = new URL(required('QA_BASE_URL'));
    assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname) && base.pathname === '/');
    assert.equal(base.username + base.password + base.search + base.hash, '');
    const fixturePath = required('QA_PORTAL_USAGE_FIXTURE');
    assert.ok(isAbsolute(fixturePath), 'Fixture metadata must stay in the private QA runtime.');
    const fixture = JSON.parse(await readFile(fixturePath, 'utf8'));
    const binding = uuid(fixture.binding_id);
    const service = uuid(fixture.service_id);
    assert.ok(instant(fixture.ownership_start) < Date.now() - 86400000, 'Retained fixture ownership must precede a completed daily bucket.');
    artifactDirectory = required('QA_ARTIFACT_DIR');
    assert.ok(isAbsolute(artifactDirectory));
    await mkdir(artifactDirectory, { recursive: true, mode: 0o700 });
    const modulePath = required('QA_PLAYWRIGHT_MODULE');
    assert.ok(isAbsolute(modulePath));
    const { chromium } = await import(pathToFileURL(modulePath).href);
    browser = await chromium.launch({ headless: true, executablePath: required('QA_CHROMIUM_EXECUTABLE'),
        args: process.env.QA_BROWSER_NO_SANDBOX === '1' ? ['--no-sandbox', '--disable-dev-shm-usage'] : ['--disable-dev-shm-usage'] });
    const primary = await newPage(base);
    const second = await newPage(base);
    const path = '/me/portal/' + binding + '/services/' + service + '/usage';
    let serviceLabel;
    await run(0, async () => {
        await login(primary, base);
        await login(second, base);
        assert.equal(await primary.getByRole('navigation', { name: 'Menu administrasi organisasi' }).count(), 0);
        const rows = await api(primary, '/me/portal/' + binding + '/services');
        assert.equal(rows.status, 200);
        const owned = rows.payload.data.data.find(row => row.id === service);
        assert.ok(owned && owned.status === fixture.service_status, 'The synthetic service must match its actual owned commercial record.');
        serviceLabel = owned.location_label;
        const inventory = await api(primary, '/me/sessions');
        assert.equal(inventory.status, 200, 'Use database-backed sessions in the isolated browser runtime.');
        revocableSession = inventory.payload.data.find(row => row.current)?.id;
        assert.match(revocableSession, /^[a-f0-9]{64}$/);
    });
    const card = page => page.locator('.connection-card').filter({ has: page.getByText(serviceLabel, { exact: true }) });
    await run(1, async () => {
        assert.equal(await card(primary).count(), 1);
        const answer = await usageResponse(primary, path, () => card(primary).getByRole('button', { name: 'Lihat pemakaian', exact: true }).click());
        assert.equal(answer.response.status(), 200);
        assert.equal(answer.url.searchParams.has('resolution_seconds'), false);
        assert.equal(answer.payload.data.interval_seconds, 300);
        await primary.getByRole('region', { name: 'Grafik pemakaian terukur', exact: true }).waitFor();
    });
    const select = async (page, hours) => {
        await page.getByRole('combobox', { name: /^Rentang/ }).selectOption(String(hours));
        return usageResponse(page, path, () => page.getByRole('button', { name: 'Tampilkan', exact: true }).click());
    };
    await run(2, async () => {
        await assertRetained(primary, await select(primary, 168), 3600, 168, fixture);
        await primary.screenshot({ path: join(artifactDirectory, 'portal-usage-weekly-desktop.png'), fullPage: true });
    });
    await run(3, async () => {
        await assertRetained(primary, await select(primary, 720), 86400, 720, fixture);
        await primary.screenshot({ path: join(artifactDirectory, 'portal-usage-monthly-desktop.png'), fullPage: true });
    });
    await run(4, async () => {
        await primary.setViewportSize({ width: 390, height: 844 });
        assert.ok(await primary.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'Usage controls and chart must stay within the mobile viewport.');
        assert.equal(await primary.getByRole('button', { name: 'Tampilkan', exact: true }).isEnabled(), true);
        await primary.screenshot({ path: join(artifactDirectory, 'portal-usage-monthly-mobile.png'), fullPage: true });
    });
    await run(5, async () => {
        let release;
        let intercepted;
        const held = new Promise(resolve => { release = resolve; });
        const reached = new Promise(resolve => { intercepted = resolve; });
        const urlPattern = base.origin + '/api/v1' + path + '?*';
        const holdRead = async route => {
            intercepted();
            await held;
            await route.continue();
        };
        // Only pause forwarding. The real app decides the response after a
        // second real session revokes this browser's persisted session.
        await primary.route(urlPattern, holdRead);
        let pending;
        try {
            pending = usageResponse(primary, path, () => primary.getByRole('button', { name: 'Tampilkan', exact: true }).click());
            await Promise.race([reached, pending.then(() => { throw new Error('Usage request did not enter the bounded hold.'); })]);
            await primary.locator('svg.actual-chart').waitFor({ state: 'detached' });
            assert.equal(await primary.locator('svg.actual-chart').count(), 0, 'A pending refresh must clear the old chart.');
            const revoked = await api(second, '/me/sessions/' + revocableSession, 'DELETE');
            assert.equal(revoked.status, 200);
            release();
            const answer = await pending;
            assert.equal(answer.response.status(), 401);
            assert.equal(answer.payload.data?.buckets, undefined, 'Revoked session must receive no usage result.');
            await primary.getByText('Sesi berakhir. Muat ulang halaman untuk masuk kembali.', { exact: true }).waitFor();
            assert.equal(await primary.locator('svg.actual-chart').count(), 0);
            await primary.screenshot({ path: join(artifactDirectory, 'portal-usage-revoked-session.png'), fullPage: true });
        } finally {
            release();
            await primary.unroute(urlPattern, holdRead);
            if (pending) await pending.catch(() => {});
        }
    });
    await run(6, async () => {
        await login(primary, base);
        const initial = await usageResponse(primary, path, () => card(primary).getByRole('button', { name: 'Lihat pemakaian', exact: true }).click());
        assert.equal(initial.response.status(), 200);
        await assertRetained(primary, await select(primary, 720), 86400, 720, fixture);
    });
    await run(7, async () => {
        assert.equal(metrics.page_errors, 0);
        assert.equal(metrics.external_requests, 0);
        assert.equal(metrics.unexpected_writes, 0);
        assert.equal(metrics.server_errors, 0);
        assert.ok(metrics.api_responses >= 15);
    });
    result = { status: 'passed', cases, observations, ...metrics };
} catch (error) {
    result = { status: 'failed', stage, error_type: error?.name ?? 'Error', message: error?.message ?? 'Portal usage acceptance failed', cases, observations, ...metrics };
    process.exitCode = 1;
} finally {
    if (browser) await browser.close();
    if (artifactDirectory && isAbsolute(artifactDirectory)) {
        await mkdir(artifactDirectory, { recursive: true, mode: 0o700 });
        await writeFile(join(artifactDirectory, 'portal-usage-v2-results.json'), JSON.stringify(result, null, 2) + '\n', { mode: 0o600 });
    }
    console.log(JSON.stringify(result));
}
