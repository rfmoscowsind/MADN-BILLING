import assert from 'node:assert/strict';
import { mkdir, realpath, stat, writeFile } from 'node:fs/promises';
import { writeFileSync } from 'node:fs';
import { isAbsolute, join, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const names = [
    'owner logs in through the UI and reads the existing synthetic baseline',
    'configured initial anchor is saved through the organization policy form',
    'activation-day selection survives a policy save and UI reload',
    'a compatible API update omitting anchor_mode preserves the selected mode',
    'explicit customer day is saved through the UI and takes precedence',
    'clearing the customer day through the UI restores activation-day inheritance',
    'real billing-preview UI resolves January 31 without changing ledger or services',
    'read-only UI and server reject policy writes with no browser or scope errors',
];
const cases = names.map(name => ({ name, status: 'not_run' }));
const csrf = new WeakMap();
const metrics = { api_responses: 0, page_errors: 0, external_requests: 0, blocked_mutations: 0, policy_write_attempts: 0, preview_requests: 0 };
let browser;
let browserClosed = false;
let artifactPath;
let stage = 'configuration';
let step = 'validate isolated synthetic runtime';
let activeCase = null;
let fixtureCounts = {};
let baselinePolicyVersion = null;
let finalPolicyVersion = null;
let readerGrants = null;
let lastSelectorProbe = null;

function safeFailure(error) {
    // Playwright messages can contain filled values or API payloads. Retain
    // only our static assertion messages and this harness's source locations.
    const diagnostic = { error_type: error?.name ?? 'Error' };
    if (error?.code === 'ERR_ASSERTION') {
        diagnostic.assertion_reason = error.generatedMessage === false
            ? String(error.message).split('\n')[0].slice(0, 240)
            : 'An assertion comparison failed; inspect the bounded source frames.';
        diagnostic.assertion_operator = String(error.operator ?? '').slice(0, 32);
        for (const key of ['actual', 'expected']) {
            if (typeof error[key] === 'boolean' || (typeof error[key] === 'number' && Number.isFinite(error[key]))) {
                diagnostic['assertion_' + key] = error[key];
            }
        }
    }
    diagnostic.source_frames = [...String(error?.stack ?? '').matchAll(/activation_anchor\.mjs:\d+:\d+/g)]
        .slice(0, 6).map(match => match[0]);
    return diagnostic;
}

function report(extra) {
    const reported = cases.map((item, index) => item.status !== 'not_run' ? item : {
        ...item, status: index === activeCase ? 'failed' : 'skipped',
        reason: index === activeCase ? 'The active step did not complete.' : 'A prior required step did not complete.',
    });
    return {
        ...extra, cases: reported, passed: reported.filter(item => item.status === 'passed').length,
        failed: reported.filter(item => item.status === 'failed').length,
        skipped: reported.filter(item => item.status === 'skipped').length,
        ...metrics, fixture_counts: fixtureCounts, baseline_policy_version: baselinePolicyVersion,
        final_policy_version: finalPolicyVersion, reader_grants: readerGrants, browser_closed: browserClosed,
        selector_probe: lastSelectorProbe,
        evidence: 'real Chromium form interactions and same-origin API readback; omitted-field compatibility and forbidden write are explicit API probes',
        fixture_cleanup: 'Private launcher owns exact synthetic fixture cleanup. Only its billing policies are changed; no activation, device or financial write is permitted by this runner.',
    };
}

const watchdog = setTimeout(() => {
    const result = report({ ok: false, failed_stage: stage, failed_step: step, error_type: 'GlobalTimeout',
        cleanup_error: 'The private launcher must stop any remaining browser process after the bounded timeout.' });
    if (artifactPath) {
        try { writeFileSync(artifactPath, JSON.stringify(result, null, 2) + '\n', { mode: 0o600 }); } catch { /* stdout retains the failure summary */ }
    }
    console.log(JSON.stringify(result, null, 2));
    process.exit(124);
}, 180000);

function required(name) {
    const value = process.env[name];
    assert.ok(value, `Missing synthetic QA input: ${name}`);
    return value;
}

function uuid(value) {
    assert.match(value, /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i, 'Expected a synthetic fixture UUID.');
    return value.toLowerCase();
}

async function run(index, operation) {
    activeCase = index;
    stage = names[index];
    try {
        await operation();
        cases[index].status = 'passed';
    } catch (error) {
        cases[index].status = 'failed';
        Object.assign(cases[index], safeFailure(error));
        throw error;
    } finally { activeCase = null; }
}

async function api(page, path, method = 'GET', body) {
    assert.ok(path.startsWith('/') && !path.startsWith('//'));
    const result = await page.evaluate(async ({ path, method, body, token }) => {
        const response = await fetch('/api/v1' + path, {
            method, credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(10000),
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        return { status: response.status, payload: await response.json() };
    }, { path, method, body, token: csrf.get(page) ?? '' });
    if (result.payload.meta?.csrf_token) csrf.set(page, result.payload.meta.csrf_token);
    return result;
}

async function readAll(page, path) {
    const rows = [];
    let last = 1;
    for (let index = 1; index <= last; index++) {
        const response = await api(page, path + '?page=' + index);
        assert.equal(response.status, 200);
        const data = response.payload.data;
        assert.ok(Array.isArray(data.data));
        assert.equal(data.current_page, index);
        assert.ok(Number.isSafeInteger(data.last_page) && data.last_page >= 1 && data.last_page <= 8, 'The synthetic fixture must remain bounded.');
        last = data.last_page;
        rows.push(...data.data);
        if (index === last) assert.equal(rows.length, data.total);
    }
    return rows;
}

async function snapshot(page, organizationPath, servicesPath) {
    const invoices = await readAll(page, organizationPath + '/invoices');
    const payments = await readAll(page, organizationPath + '/payments');
    const summary = await api(page, organizationPath + '/finance/summary');
    assert.equal(summary.status, 200);
    const subscriptions = await readAll(page, servicesPath);
    // Ageing buckets can legitimately change at WIB midnight. Compare the
    // complete invoice/payment rows and every stable financial total instead.
    const stableSummary = Object.fromEntries(Object.entries(summary.payload.data)
        .filter(([key]) => !['as_of_wib', 'due_today_idr', 'overdue_idr'].includes(key)));
    return { invoices, payments, summary: stableSummary, subscriptions };
}

async function newPage(base, policyPath, customerPolicyPath, previewPath) {
    const context = await browser.newContext({ viewport: { width: 1365, height: 900 } });
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== base.origin && !['data:', 'blob:'].includes(url.protocol)) {
            metrics.external_requests++;
            await route.abort();
            return;
        }
        const method = request.method();
        const policyWrite = method === 'PUT' && [policyPath, customerPolicyPath].some(path => url.pathname === '/api/v1' + path);
        const preview = method === 'POST' && url.pathname === '/api/v1' + previewPath;
        const login = method === 'POST' && url.pathname === '/api/v1/auth/login';
        if (!['GET', 'HEAD'].includes(method) && !policyWrite && !preview && !login) {
            metrics.blocked_mutations++;
            await route.abort();
            return;
        }
        if (policyWrite) metrics.policy_write_attempts++;
        if (preview) metrics.preview_requests++;
        await route.continue();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    page.setDefaultNavigationTimeout(10000);
    page.on('pageerror', () => metrics.page_errors++);
    page.on('response', response => { if (new URL(response.url()).pathname.startsWith('/api/v1/')) metrics.api_responses++; });
    return page;
}

async function login(page, base, phone, password) {
    await page.goto(base.href, { waitUntil: 'domcontentloaded' });
    await page.getByRole('heading', { name: 'Masuk', exact: true }).waitFor();
    await page.getByLabel('Nomor HP', { exact: true }).fill(phone);
    await page.getByLabel('Password', { exact: true }).fill(password);
    const [response] = await Promise.all([
        page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/auth/login' && response.request().method() === 'POST'),
        page.getByRole('button', { name: 'Masuk', exact: true }).click(),
    ]);
    assert.equal(response.status(), 200, 'The synthetic fixture must log in without an MFA challenge.');
    const payload = await response.json();
    csrf.set(page, payload.meta.csrf_token);
    await page.locator('#identity-heading').filter({ hasText: /^Halo,/ }).waitFor();
    return payload.data;
}

async function selectOrganization(page, organization) {
    const picker = page.getByRole('combobox', { name: 'Organisasi', exact: true });
    if (await picker.count()) await picker.selectOption(String(organization));
}

async function policyReady(panel) {
    await panel.locator('button:enabled').filter({ hasText: /^Muat ulang$/ }).waitFor();
    await panel.getByText(/^(Berlaku:|Default organisasi belum ditentukan\.)/).waitFor();
}

async function policySelect(panel, label) {
    step = 'locate organization policy select: ' + label;
    const expectedLabels = ['Sumber tanggal awal billing', 'Pembulatan', 'Penerbitan invoice postpaid', 'Reaktivasi'];
    assert.ok(expectedLabels.includes(label), 'The policy selector must use a known static control label.');
    const form = panel.locator(':scope > form.identity-form');
    const formCount = await form.count();
    lastSelectorProbe = { requested_label: label, form_count: formCount };
    assert.equal(formCount, 1, 'The policy panel must contain one editable form.');
    const selects = form.locator(':scope > label > select');
    const selectCount = await selects.count();
    lastSelectorProbe.native_select_count = selectCount;
    assert.equal(selectCount, expectedLabels.length, 'The organization policy form must expose its four native select controls.');
    // Wrapping labels include option text in accessible-name lookup. Match the
    // parent's direct text exactly, using the native select as the selector
    // root so no relative :has selector can broaden or lose the control scope.
    const texts = await selects.evaluateAll(elements => elements.map(element =>
        [...element.parentElement.childNodes].filter(node => node.nodeType === Node.TEXT_NODE)
            .map(node => node.textContent).join('').replace(/\s+/g, ' ').trim()));
    lastSelectorProbe.labels = texts.map(text => expectedLabels.includes(text) ? text : '<unrecognized static label>');
    const matches = texts.flatMap((text, index) => text === label ? [index] : []);
    lastSelectorProbe.match_count = matches.length;
    assert.equal(matches.length, 1, 'The named policy label must identify exactly one select.');
    const select = selects.nth(matches[0]);
    assert.equal(await select.count(), 1, 'The selected policy control must remain unique.');
    return select;
}

async function openOrganizationPolicy(page, organization) {
    await selectOrganization(page, organization);
    await page.getByRole('navigation', { name: 'Menu administrasi organisasi' }).getByRole('button', { name: 'Keuangan', exact: true }).click();
    const panel = page.getByRole('heading', { name: 'Pengaturan billing', exact: true }).locator('xpath=ancestor::section[1]');
    await policyReady(panel);
    return panel;
}

async function openCustomer(page, organization, customer) {
    await selectOrganization(page, organization);
    await page.getByRole('navigation', { name: 'Menu administrasi organisasi' }).getByRole('button', { name: 'Pelanggan', exact: true }).click();
    const workspace = page.locator('.customer-workspace');
    await workspace.getByLabel('Pencarian', { exact: true }).fill(customer.name);
    await Promise.all([
        page.waitForResponse(response => {
            const url = new URL(response.url());
            return url.pathname === `/api/v1/organizations/${organization}/customers` && url.searchParams.get('q') === customer.name;
        }),
        workspace.getByRole('button', { name: 'Cari', exact: true }).click(),
    ]);
    const row = workspace.locator(':scope > ul.admin-records > li').filter({ has: page.getByText(customer.name, { exact: true }) });
    await row.getByRole('button', { name: 'Lokasi', exact: true }).click();
    const panel = page.getByRole('heading', { name: 'Kebijakan billing pelanggan', exact: true }).locator('xpath=ancestor::section[1]');
    await policyReady(panel);
    return { workspace, panel };
}

async function panelRequest(page, panel, path, method, button) {
    const [response] = await Promise.all([
        page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + path && response.request().method() === method),
        panel.getByRole('button', { name: button, exact: true }).click(),
    ]);
    const payload = await response.json();
    await policyReady(panel);
    return { status: response.status(), payload };
}

function compatiblePolicy(policy) {
    return Object.fromEntries(['anchor_day', 'lead_days', 'grace_days', 'rounding', 'resume_mode', 'postpaid_issuance'].map(key => [key, policy[key]]));
}

let result;
try {
    const base = new URL(required('QA_BASE_URL'));
    assert.ok(['http:', 'https:'].includes(base.protocol) && ['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Browser QA requires loopback.');
    assert.equal(base.username + base.password + base.search + base.hash, '');
    assert.equal(base.pathname, '/');
    const organization = Number(required('QA_ORGANIZATION_ID'));
    assert.ok(Number.isSafeInteger(organization) && organization > 0);
    const customerId = uuid(required('QA_CUSTOMER_ID'));
    const locationId = uuid(required('QA_LOCATION_ID'));
    const subscriptionId = uuid(required('QA_SERVICE_IDS').split(',')[0]);
    const path = '/organizations/' + organization;
    const policyPath = path + '/settings/billing';
    const customerPolicyPath = path + '/customers/' + customerId + '/billing-policy';
    const servicesPath = path + '/customers/' + customerId + '/locations/' + locationId + '/subscriptions';
    const previewPath = path + '/subscriptions/' + subscriptionId + '/billing-preview';
    const readerPhone = required('QA_READER_PHONE');
    const readerPassword = required('QA_READER_PASSWORD');
    const artifactDirectory = required('QA_ARTIFACT_DIR');
    assert.ok(isAbsolute(artifactDirectory));
    await mkdir(artifactDirectory, { recursive: true, mode: 0o700 });
    const privateDirectory = await realpath(artifactDirectory);
    const checkout = await realpath(fileURLToPath(new URL('../../', import.meta.url)));
    assert.ok(privateDirectory !== checkout && !privateDirectory.startsWith(checkout + sep), 'Keep browser evidence outside the checkout.');
    assert.equal((await stat(privateDirectory)).mode & 0o077, 0, 'Browser evidence requires a private directory.');
    artifactPath = join(privateDirectory, 'activation-anchor-result.json');
    const modulePath = required('QA_PLAYWRIGHT_MODULE');
    assert.ok(isAbsolute(modulePath));
    const { chromium } = await import(pathToFileURL(modulePath).href);
    browser = await chromium.launch({
        headless: true, timeout: 10000, executablePath: required('QA_CHROMIUM_EXECUTABLE'),
        args: process.env.QA_BROWSER_NO_SANDBOX === '1' ? ['--no-sandbox', '--disable-dev-shm-usage'] : ['--disable-dev-shm-usage'],
    });
    const owner = await newPage(base, policyPath, customerPolicyPath, previewPath);
    let baseline;
    let policy;
    let panel;
    let customerPanel;
    let customerWorkspace;
    let customer;
    let location;
    let subscription;

    await run(0, async () => {
        step = 'owner login and scoped synthetic fixture reads';
        const identity = await login(owner, base, required('QA_PHONE'), required('QA_PASSWORD'));
        const membership = identity.organizations.find(item => item.id === organization);
        assert.ok(membership && ['billing.read', 'billing.configure', 'payments.read', 'customers.read', 'subscriptions.read'].every(permission => membership.permissions.includes(permission)));
        const customerResponse = await api(owner, path + '/customers/' + customerId);
        const locations = await readAll(owner, path + '/customers/' + customerId + '/locations');
        assert.equal(customerResponse.status, 200);
        customer = customerResponse.payload.data;
        assert.equal(customer.id, customerId);
        location = locations.find(item => item.id === locationId);
        assert.ok(location);
        baseline = await snapshot(owner, path, servicesPath);
        subscription = baseline.subscriptions.find(item => item.id === subscriptionId);
        assert.ok(subscription && subscription.status !== 'cancelled');
        assert.ok(['prepaid', 'postpaid'].includes(subscription.billing_mode));
        fixtureCounts = { invoices: baseline.invoices.length, payments: baseline.payments.length, subscriptions: baseline.subscriptions.length };
        const existing = await api(owner, policyPath);
        assert.equal(existing.status, 200);
        policy = existing.payload.data;
        baselinePolicyVersion = policy?.version ?? 0;
        step = 'open organization billing policy UI';
        panel = await openOrganizationPolicy(owner, organization);
    });

    await run(1, async () => {
        step = 'save configured calendar through form controls';
        await (await policySelect(panel, 'Sumber tanggal awal billing')).selectOption('configured');
        await panel.getByLabel('Tanggal default (1–31)', { exact: true }).fill('10');
        await panel.getByLabel('Terbit H- (hari)', { exact: true }).fill(String(policy?.lead_days ?? 7));
        await panel.getByLabel('Grace (hari)', { exact: true }).fill(String(policy?.grace_days ?? 3));
        await (await policySelect(panel, 'Pembulatan')).selectOption(policy?.rounding ?? 'half_up');
        await (await policySelect(panel, 'Reaktivasi')).selectOption(policy?.resume_mode ?? 'fixed_prorata');
        await (await policySelect(panel, 'Penerbitan invoice postpaid')).selectOption(policy?.postpaid_issuance ?? 'earned');
        step = 'submit configured policy and verify its persisted response';
        const saved = await panelRequest(owner, panel, policyPath, 'PUT', 'Simpan kebijakan');
        assert.equal(saved.status, 200);
        policy = saved.payload.data;
        assert.equal(policy.version, baselinePolicyVersion + 1);
        assert.equal(policy.anchor_mode, 'configured');
        assert.equal(policy.anchor_day, 10);
        await panel.getByText(/^Berlaku: tanggal 10 ·/).waitFor();
    });

    await run(2, async () => {
        step = 'save activation mode and reload persisted UI state';
        await (await policySelect(panel, 'Sumber tanggal awal billing')).selectOption('activation_day');
        step = 'submit activation-day policy and reload persisted UI state';
        const saved = await panelRequest(owner, panel, policyPath, 'PUT', 'Simpan kebijakan');
        assert.equal(saved.status, 200);
        assert.equal(saved.payload.data.version, policy.version + 1);
        policy = saved.payload.data;
        assert.equal(policy.anchor_mode, 'activation_day');
        const reloaded = await panelRequest(owner, panel, policyPath, 'GET', 'Muat ulang');
        assert.equal(reloaded.status, 200);
        assert.deepEqual(reloaded.payload.data, policy);
        assert.equal(await (await policySelect(panel, 'Sumber tanggal awal billing')).inputValue(), 'activation_day');
        await panel.getByText(/^Berlaku: tanggal aktivasi layanan \(WIB\)/).waitFor();
    });

    await run(3, async () => {
        step = 'explicit API compatibility check without the new optional field';
        const update = compatiblePolicy(policy);
        assert.equal(Object.hasOwn(update, 'anchor_mode'), false);
        const saved = await api(owner, policyPath, 'PUT', { ...update, expected_version: policy.version });
        assert.equal(saved.status, 200);
        assert.equal(saved.payload.data.version, policy.version + 1);
        assert.equal(saved.payload.data.anchor_mode, 'activation_day');
        policy = saved.payload.data;
        await panelRequest(owner, panel, policyPath, 'GET', 'Muat ulang');
        assert.equal(await (await policySelect(panel, 'Sumber tanggal awal billing')).inputValue(), 'activation_day');
        finalPolicyVersion = policy.version;
    });

    await run(4, async () => {
        step = 'open customer policy and save an explicit day through its UI';
        ({ panel: customerPanel, workspace: customerWorkspace } = await openCustomer(owner, organization, customer));
        const before = await api(owner, customerPolicyPath);
        assert.equal(before.status, 200);
        await customerPanel.getByLabel('Tanggal pelanggan (1–31) — kosong mengikuti default', { exact: true }).fill('12');
        const saved = await panelRequest(owner, customerPanel, customerPolicyPath, 'PUT', 'Simpan kebijakan');
        assert.equal(saved.status, 200);
        assert.equal(saved.payload.data.anchor_day, 12);
        assert.equal(saved.payload.data.version, (before.payload.data.override?.version ?? 0) + 1);
        const effective = await api(owner, customerPolicyPath);
        assert.equal(effective.status, 200);
        assert.equal(effective.payload.data.effective.anchor_mode, 'configured');
        assert.equal(effective.payload.data.effective.anchor_day, 12);
        await customerPanel.getByText(/^Berlaku: tanggal 12 ·/).waitFor();
    });

    await run(5, async () => {
        step = 'clear explicit customer day and reload inherited mode';
        await customerPanel.getByLabel('Tanggal pelanggan (1–31) — kosong mengikuti default', { exact: true }).fill('');
        const saved = await panelRequest(owner, customerPanel, customerPolicyPath, 'PUT', 'Simpan kebijakan');
        assert.equal(saved.status, 200);
        assert.equal(saved.payload.data.anchor_day, null);
        const inherited = await panelRequest(owner, customerPanel, customerPolicyPath, 'GET', 'Muat ulang');
        assert.equal(inherited.status, 200);
        assert.equal(inherited.payload.data.effective.anchor_mode, 'activation_day');
        assert.equal(await customerPanel.getByLabel('Tanggal pelanggan (1–31) — kosong mengikuti default', { exact: true }).inputValue(), '');
        await customerPanel.getByText(/^Berlaku: tanggal aktivasi layanan \(WIB\)/).waitFor();
    });

    await run(6, async () => {
        step = 'open the actual subscription preview UI';
        const locations = customerWorkspace.locator('section[aria-labelledby="customer-locations-heading"]');
        const locationRow = locations.locator(':scope > ul.admin-records > li').filter({ has: owner.getByText(location.label, { exact: true }) });
        await locationRow.getByRole('button', { name: 'Layanan', exact: true }).click();
        const serviceRow = owner.locator('li').filter({ has: owner.getByText(subscriptionId, { exact: true }) });
        await serviceRow.getByRole('button', { name: 'Simulasi billing', exact: true }).click();
        const preview = owner.getByRole('heading', { name: 'Simulasi tagihan bulanan', exact: true }).locator('xpath=ancestor::section[1]');
        await preview.getByLabel('Bulan jatuh tempo', { exact: true }).fill(subscription.billing_mode === 'prepaid' ? '2028-01' : '2028-02');
        await preview.getByLabel('Asumsi tanggal aktivasi', { exact: true }).fill('2028-01-31');
        await preview.getByLabel('Nilai diskon', { exact: true }).fill('0');
        step = 'submit UI preview and inspect its actual response';
        const [response] = await Promise.all([
            owner.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + previewPath && response.request().method() === 'POST'),
            preview.getByRole('button', { name: 'Hitung simulasi', exact: true }).click(),
        ]);
        assert.equal(response.status(), 200);
        const calculation = (await response.json()).data;
        assert.equal(calculation.configured_anchor_mode, 'activation_day');
        assert.equal(calculation.resolved_anchor_day, 31);
        assert.equal(calculation.anchor_source, 'activation_day');
        assert.equal(calculation.hypothetical_activation, true);
        assert.equal(calculation.period_start, '2028-01-31');
        assert.equal(calculation.period_end_exclusive, '2028-02-29');
        assert.equal(calculation.total_idr, subscription.monthly_price_idr);
        await preview.getByText('2028-01-31 – 2028-02-29 (eksklusif)', { exact: true }).waitFor();
        await preview.getByText(/Tidak ada invoice yang dibuat\./).waitFor();
        step = 'compare complete bounded ledger and service snapshots';
        assert.deepEqual(await snapshot(owner, path, servicesPath), baseline);
    });

    await run(7, async () => {
        step = 'reader login and actual read-only policy UI';
        const reader = await newPage(base, policyPath, customerPolicyPath, previewPath);
        const identity = await login(reader, base, readerPhone, readerPassword);
        const membership = identity.organizations.find(item => item.id === organization);
        assert.ok(membership && membership.permissions.includes('billing.read') && !membership.permissions.includes('billing.configure'));
        readerGrants = { billing_read: true, billing_configure: false };
        const readPanel = await openOrganizationPolicy(reader, organization);
        assert.equal(await readPanel.getByRole('button', { name: 'Simpan kebijakan', exact: true }).count(), 0);
        assert.equal(await readPanel.locator(':scope > form.identity-form').count(), 0);
        assert.equal(await readPanel.locator('select').count(), 0);
        await readPanel.getByText(/^Berlaku: tanggal aktivasi layanan \(WIB\)/).waitFor();
        step = 'explicit unauthorized API write must return 403 and preserve policy';
        const denied = await api(reader, policyPath, 'PUT', { ...compatiblePolicy(policy), anchor_mode: 'configured', expected_version: policy.version });
        assert.equal(denied.status, 403);
        const preserved = await api(owner, policyPath);
        assert.equal(preserved.status, 200);
        assert.deepEqual(preserved.payload.data, policy);
        assert.deepEqual(await snapshot(owner, path, servicesPath), baseline);
        step = 'verify bounded outbound and mutation guards';
        assert.equal(metrics.page_errors, 0);
        assert.equal(metrics.external_requests, 0);
        assert.equal(metrics.blocked_mutations, 0);
        assert.equal(metrics.policy_write_attempts, 6);
        assert.equal(metrics.preview_requests, 1);
    });
    result = { ok: cases.every(item => item.status === 'passed') };
} catch (error) {
    result = { ok: false, failed_stage: stage, failed_step: step, ...safeFailure(error) };
} finally {
    if (browser) {
        let timer;
        try {
            await Promise.race([
                browser.close(),
                new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('BrowserCloseTimeout')), 5000); }),
            ]);
            browserClosed = true;
        } catch {
            result = { ...result, ok: false, cleanup_error: 'Browser shutdown did not finish within five seconds; private launcher must stop it.' };
        } finally { clearTimeout(timer); }
    }
}
clearTimeout(watchdog);
result = report(result);
if (artifactPath) await writeFile(artifactPath, JSON.stringify(result, null, 2) + '\n', { mode: 0o600 });
console.log(JSON.stringify(result, null, 2));
if (browser && !browserClosed) process.exit(1);
process.exitCode = result.ok ? 0 : 1;
