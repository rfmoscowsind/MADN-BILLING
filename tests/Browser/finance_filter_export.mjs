import assert from 'node:assert/strict';
import { mkdir, realpath, stat, writeFile } from 'node:fs/promises';
import { writeFileSync } from 'node:fs';
import { isAbsolute, join, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const names = [
    'owner login and nonempty synthetic finance baseline',
    'invoice filters select the expected records through the UI',
    'invoice CSV download contains exactly the filtered records',
    'invoice filter reset restores the baseline list',
    'payment filters select the expected records through the UI',
    'payment CSV download contains exactly the filtered records',
    'payment filter reset restores the baseline list',
    'finance summary remains unchanged by filters and exports',
    'read-only fixture login exposes its actual finance grants',
    'invoice export follows the reader billing permission',
    'payment export follows the reader payments permission',
    'browser remains error-free and performs no financial writes or external requests',
];
const cases = names.map(name => ({ name, status: 'not_run' }));
const invoiceHeaders = ['invoice_id', 'customer_name', 'kind', 'issued_on', 'due_on', 'amount_idr', 'credited_idr', 'net_idr', 'status'];
const paymentHeaders = ['payment_id', 'method', 'reference', 'amount_idr', 'gateway_fee_idr', 'unallocated_idr', 'verified_at'];
const metrics = { api_responses: 0, page_errors: 0, external_requests: 0, blocked_mutations: 0, downloads: 0 };
let browser;
let artifactPath;
let activeCase = null;
let stage = 'configuration';
let step = 'validate isolated runtime';
let browserClosed = false;
let readerGrants = null;
let fixtureCounts = {};

function report(extra) {
    const reported = cases.map((item, index) => item.status !== 'not_run' ? item : {
        ...item, status: index === activeCase ? 'failed' : 'skipped',
        reason: index === activeCase ? 'The active step did not complete.' : 'A prior required step did not complete.',
    });
    return {
        ...extra, cases: reported, passed: reported.filter(item => item.status === 'passed').length,
        failed: reported.filter(item => item.status === 'failed').length,
        skipped: reported.filter(item => item.status === 'skipped').length,
        ...metrics, fixture_counts: fixtureCounts, reader_grants: readerGrants,
        browser_closed: browserClosed,
        evidence: 'real Chromium UI, real same-origin GET responses, and actual CSV download bytes in isolated QA',
        fixture_cleanup: 'Private launcher owns synthetic database cleanup; this runner performs no financial mutations.',
    };
}

const watchdog = setTimeout(() => {
    const result = report({ ok: false, failed_stage: stage, failed_step: step, error_type: 'GlobalTimeout' });
    if (artifactPath) {
        try { writeFileSync(artifactPath, JSON.stringify(result, null, 2) + '\n', { mode: 0o600 }); } catch { /* stdout still records the bounded failure */ }
    }
    console.log(JSON.stringify(result, null, 2));
    process.exit(124);
}, 180000);

function required(name) {
    const value = process.env[name];
    assert.ok(value, `Missing synthetic QA input: ${name}`);
    return value;
}

async function run(index, operation) {
    activeCase = index;
    stage = names[index];
    try {
        await operation();
        cases[index].status = 'passed';
    } catch (error) {
        cases[index].status = 'failed';
        cases[index].error_type = error?.name ?? 'Error';
        throw error;
    } finally {
        activeCase = null;
    }
}

async function get(page, path, csv = false) {
    assert.ok(path.startsWith('/') && !path.startsWith('//'));
    const response = await page.evaluate(async ({ path, csv }) => {
        const response = await fetch('/api/v1' + path, {
            method: 'GET', credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: csv ? 'text/csv' : 'application/json' },
            signal: AbortSignal.timeout(10000),
        });
        return {
            status: response.status, body: await response.text(),
            headers: Object.fromEntries(['content-type', 'content-disposition', 'cache-control'].map(name => [name, response.headers.get(name)])),
        };
    }, { path, csv });
    if (!csv) response.payload = JSON.parse(response.body);
    return response;
}

async function readAll(page, path) {
    const rows = [];
    let last = 1;
    for (let index = 1; index <= last; index++) {
        const response = await get(page, path + '?page=' + index);
        assert.equal(response.status, 200);
        const data = response.payload.data;
        assert.ok(Array.isArray(data.data));
        assert.equal(data.current_page, index);
        assert.ok(Number.isSafeInteger(data.last_page) && data.last_page >= 1 && data.last_page <= 8, 'Use a bounded synthetic finance fixture.');
        last = data.last_page;
        rows.push(...data.data);
        if (index === last) assert.equal(rows.length, data.total);
    }
    return rows;
}

async function newPage(base) {
    const context = await browser.newContext({ viewport: { width: 1365, height: 900 }, acceptDownloads: true });
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== base.origin && !['data:', 'blob:'].includes(url.protocol)) {
            metrics.external_requests++;
            await route.abort();
            return;
        }
        if (!['GET', 'HEAD'].includes(request.method()) && !(request.method() === 'POST' && url.pathname === '/api/v1/auth/login')) {
            metrics.blocked_mutations++;
            await route.abort();
            return;
        }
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
    await page.locator('#identity-heading').filter({ hasText: /^Halo,/ }).waitFor();
    return payload.data;
}

async function ready(workspace) {
    await workspace.locator(':scope > .admin-heading > button:enabled').filter({ hasText: /^Muat ulang$/ }).waitFor();
}

async function openFinance(page, organization) {
    const picker = page.getByRole('combobox', { name: 'Organisasi', exact: true });
    if (await picker.count()) await picker.selectOption(String(organization));
    await page.getByRole('navigation', { name: 'Menu administrasi organisasi' }).getByRole('button', { name: 'Keuangan', exact: true }).click();
    const workspace = page.getByRole('heading', { name: 'Tagihan & penerimaan', exact: true }).locator('xpath=ancestor::div[2]');
    await ready(workspace);
    return workspace;
}

async function filterSelect(workspace, heading, label) {
    const form = workspace.getByRole('heading', { name: heading, exact: true }).locator('xpath=parent::form');
    assert.equal(await form.count(), 1, 'The named filter heading must identify one form.');
    const select = form.locator(':scope > label > select');
    assert.equal(await select.count(), 1, 'The filter form must contain one native select.');
    // getByLabel(..., { exact: true }) also sees the nested option text in
    // this wrapping label. Preserve an exact label assertion independently.
    const actualLabel = await select.locator('xpath=parent::label').evaluate(element =>
        [...element.childNodes].filter(node => node.nodeType === Node.TEXT_NODE)
            .map(node => node.textContent).join('').replace(/\s+/g, ' ').trim());
    assert.equal(actualLabel, label);
    return select;
}

function assertQuery(response, path, expected) {
    const url = new URL(response.url());
    assert.equal(url.pathname, '/api/v1' + path);
    assert.equal(response.request().method(), 'GET');
    assert.deepEqual([...url.searchParams.entries()].sort(), Object.entries(expected).sort());
}

async function clickList(page, workspace, path, query, button) {
    const [response] = await Promise.all([
        page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + path && response.request().method() === 'GET'),
        workspace.getByRole('button', { name: button, exact: true }).click(),
    ]);
    assert.equal(response.status(), 200);
    assertQuery(response, path, query);
    const payload = await response.json();
    await ready(workspace);
    return payload.data;
}

function invoiceStatus(row) { return row.paid_at ? 'paid' : row.waived_at ? 'waived' : 'open'; }

function instant(value) {
    const date = new Date(value.replace(' ', 'T').replace(/([+-][0-9]{2})$/, '$1:00'));
    assert.ok(Number.isFinite(date.getTime()), 'Expected a timestamp in the synthetic payment record.');
    return date;
}

function wibDate(value) {
    const parts = new Intl.DateTimeFormat('en', { timeZone: 'Asia/Jakarta', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(instant(value));
    return ['year', 'month', 'day'].map(type => parts.find(part => part.type === type).value).join('-');
}

function parseCsv(bytes) {
    assert.ok(bytes.length > 0 && bytes.length <= 4 * 1024 * 1024);
    assert.notDeepEqual([...bytes.subarray(0, 3)], [0xef, 0xbb, 0xbf], 'The CSV must not add a BOM.');
    const text = new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    assert.ok(text.endsWith('\r\n'), 'CSV rows use CRLF.');
    const rows = [];
    let row = [];
    let cell = '';
    let mode = 'unquoted';
    for (let index = 0; index < text.length; index++) {
        const character = text[index];
        if (mode === 'quoted') {
            if (character === '"' && text[index + 1] === '"') { cell += '"'; index++; }
            else if (character === '"') mode = 'closed';
            else cell += character;
            continue;
        }
        if (character === ',') { row.push(cell); cell = ''; mode = 'unquoted'; }
        else if (character === '\r' && text[index + 1] === '\n') {
            row.push(cell); rows.push(row); row = []; cell = ''; mode = 'unquoted'; index++;
        } else if (character === '"' && mode === 'unquoted' && cell === '') mode = 'quoted';
        else {
            assert.equal(mode, 'unquoted', 'Unexpected text after a quoted CSV field.');
            assert.ok(character !== '\r' && character !== '\n' && character !== '"', 'Invalid unquoted CSV field.');
            cell += character;
        }
    }
    assert.equal(mode, 'unquoted');
    assert.equal(row.length, 0);
    assert.equal(cell, '');
    return rows;
}

function assertCsv(bytes, kind, expected) {
    const rows = parseCsv(bytes);
    const headers = kind === 'invoices' ? invoiceHeaders : paymentHeaders;
    assert.deepEqual(rows.shift(), headers);
    assert.equal(rows.length, expected.length);
    assert.deepEqual(rows.map(row => row[0]), expected.map(row => row.id));
    rows.forEach((row, index) => {
        assert.equal(row.length, headers.length);
        headers.forEach((column, position) => {
            if (column.endsWith('_idr')) {
                assert.match(row[position], /^-?[0-9]+$/);
                assert.equal(row[position], String(expected[index][column]));
            } else {
                assert.ok(!/\p{Cc}/u.test(row[position]), 'CSV text fields must normalize control characters.');
                assert.ok(!/^[\s\p{Z}\p{Cf}]*[=+\-@]/u.test(row[position]), 'CSV text fields must escape formula prefixes.');
            }
        });
        if (kind === 'invoices') {
            assert.equal(row[2], expected[index].kind);
            assert.equal(row[3], expected[index].issued_on);
            assert.equal(row[4], expected[index].due_on);
            assert.equal(row[8], invoiceStatus(expected[index]));
        } else {
            assert.equal(row[1], expected[index].method);
            assert.equal(instant(row[6]).getTime(), instant(expected[index].verified_at).getTime());
        }
    });
}

function assertCsvHeaders(headers, kind) {
    assert.match(headers['content-type'] ?? '', /^text\/csv\b/i);
    assert.match(headers['content-type'] ?? '', /charset=utf-8/i);
    assert.match(headers['cache-control'] ?? '', /no-store/);
    assert.match(headers['content-disposition'] ?? '', new RegExp('^attachment;.*filename="?madn-' + kind + '\\.csv"?(?:;|$)', 'i'));
}

async function exportDownload(page, workspace, path, query, kind, expected, label) {
    const [response, download] = await Promise.all([
        page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + path && response.request().method() === 'GET'),
        page.waitForEvent('download'),
        workspace.getByRole('button', { name: label, exact: true }).click(),
    ]);
    try {
        assert.equal(response.status(), 200);
        assertQuery(response, path, query);
        assertCsvHeaders(await response.allHeaders(), kind);
        assert.equal(download.suggestedFilename(), 'madn-' + kind + '.csv');
        const stream = await download.createReadStream();
        assert.ok(stream, 'Chromium must produce a real download stream.');
        const chunks = [];
        let size = 0;
        for await (const chunk of stream) {
            size += chunk.length;
            assert.ok(size <= 4 * 1024 * 1024, 'Use a bounded synthetic export.');
            chunks.push(Buffer.from(chunk));
        }
        const bytes = Buffer.concat(chunks);
        assert.deepEqual(bytes, await response.body());
        assertCsv(bytes, kind, expected);
        metrics.downloads++;
    } finally {
        await download.delete();
    }
    await ready(workspace);
}

async function assertInvoiceList(workspace, data, expected) {
    assert.equal(data.total, expected.length);
    assert.deepEqual(data.data.map(row => row.id), expected.slice(0, 50).map(row => row.id));
    assert.deepEqual((await workspace.locator(':scope > ul.admin-records > li .account-id').allTextContents()).map(value => value.trim()), expected.slice(0, 50).map(row => row.id));
}

async function assertPaymentList(page, workspace, data, expected) {
    assert.equal(data.total, expected.length);
    assert.deepEqual(data.data.map(row => row.id), expected.slice(0, 50).map(row => row.id));
    const section = workspace.locator(':scope > section').filter({ has: page.getByRole('heading', { name: 'Penerimaan terbaru', exact: true }) });
    assert.deepEqual((await section.locator(':scope > ul.admin-records > li p').allTextContents()).map(value => value.trim()), expected.slice(0, 50).map(row => row.reference + ' · ' + row.verified_at));
}

let result;
try {
    const base = new URL(required('QA_BASE_URL'));
    assert.ok(['http:', 'https:'].includes(base.protocol) && ['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Browser QA requires loopback.');
    assert.equal(base.username + base.password + base.search + base.hash, '');
    assert.equal(base.pathname, '/');
    const artifactDirectory = required('QA_ARTIFACT_DIR');
    assert.ok(isAbsolute(artifactDirectory));
    await mkdir(artifactDirectory, { recursive: true, mode: 0o700 });
    const privateDirectory = await realpath(artifactDirectory);
    const checkout = await realpath(fileURLToPath(new URL('../../', import.meta.url)));
    assert.ok(privateDirectory !== checkout && !privateDirectory.startsWith(checkout + sep), 'Browser evidence must remain outside the checkout.');
    assert.equal((await stat(privateDirectory)).mode & 0o077, 0, 'Browser evidence requires a private directory.');
    artifactPath = join(privateDirectory, 'finance-filter-export-result.json');
    const modulePath = required('QA_PLAYWRIGHT_MODULE');
    assert.ok(isAbsolute(modulePath));
    const { chromium } = await import(pathToFileURL(modulePath).href);
    browser = await chromium.launch({
        headless: true, timeout: 10000, executablePath: required('QA_CHROMIUM_EXECUTABLE'),
        args: process.env.QA_BROWSER_NO_SANDBOX === '1' ? ['--no-sandbox', '--disable-dev-shm-usage'] : ['--disable-dev-shm-usage'],
    });
    const organization = Number(required('QA_ORGANIZATION_ID'));
    assert.ok(Number.isSafeInteger(organization) && organization > 0);
    const path = '/organizations/' + organization;
    const owner = await newPage(base);
    let identity;
    let workspace;
    let invoices;
    let payments;
    let selectedInvoices;
    let selectedPayments;
    let invoiceQuery;
    let paymentQuery;
    let summary;
    let summaryDom;
    let reader;
    let readerWorkspace;
    let invoiceSelect;
    let paymentSelect;

    await run(0, async () => {
        step = 'owner login and finance read permissions';
        identity = await login(owner, base, required('QA_PHONE'), required('QA_PASSWORD'));
        const membership = identity.organizations.find(item => item.id === organization);
        assert.ok(membership && ['billing.read', 'payments.read'].every(permission => membership.permissions.includes(permission)));
        step = 'read bounded synthetic baseline';
        invoices = await readAll(owner, path + '/invoices');
        payments = await readAll(owner, path + '/payments');
        assert.ok(invoices.length >= 2 && payments.length >= 2, 'Seed at least two synthetic invoices and payments with different filter values.');
        const invoice = invoices.find(row => invoices.some(other => other.due_on !== row.due_on || invoiceStatus(other) !== invoiceStatus(row)));
        const payment = payments.find(row => payments.some(other => other.method !== row.method || wibDate(other.verified_at) !== wibDate(row.verified_at)));
        assert.ok(invoice && payment, 'Each filter must exclude a known synthetic row.');
        invoiceQuery = { status: invoiceStatus(invoice), due_from: invoice.due_on, due_to: invoice.due_on };
        const date = wibDate(payment.verified_at);
        paymentQuery = { method: payment.method, verified_from: date, verified_to: date };
        selectedInvoices = invoices.filter(row => invoiceStatus(row) === invoiceQuery.status && row.due_on === invoiceQuery.due_from);
        selectedPayments = payments.filter(row => row.method === paymentQuery.method && wibDate(row.verified_at) === date);
        fixtureCounts = { invoices: invoices.length, payments: payments.length, filtered_invoices: selectedInvoices.length, filtered_payments: selectedPayments.length };
        const response = await get(owner, path + '/finance/summary');
        assert.equal(response.status, 200);
        summary = response.payload.data;
        step = 'open actual finance workspace';
        workspace = await openFinance(owner, organization);
        summaryDom = await workspace.locator(':scope > dl.finance-totals').innerText();
        assert.ok(summaryDom.length > 0);
    });
    await run(1, async () => {
        step = 'locate exact invoice filter form and status label';
        invoiceSelect = await filterSelect(workspace, 'Filter invoice', 'Status invoice');
        step = 'select invoice status';
        await invoiceSelect.selectOption(invoiceQuery.status);
        step = 'fill invoice due start';
        await workspace.getByLabel('Jatuh tempo mulai', { exact: true }).fill(invoiceQuery.due_from);
        step = 'fill invoice due end';
        await workspace.getByLabel('Jatuh tempo sampai', { exact: true }).fill(invoiceQuery.due_to);
        step = 'submit invoice filters and inspect request query';
        const data = await clickList(owner, workspace, path + '/invoices', { page: '1', ...invoiceQuery }, 'Terapkan filter invoice');
        step = 'compare filtered invoice API and rendered IDs';
        await assertInvoiceList(workspace, data, selectedInvoices);
    });
    await run(2, async () => {
        step = 'invoice download query, headers and bytes';
        await exportDownload(owner, workspace, path + '/invoices/export', invoiceQuery, 'invoices', selectedInvoices, 'Ekspor invoice CSV');
    });
    await run(3, async () => {
        step = 'reset invoice inputs and restored records';
        const data = await clickList(owner, workspace, path + '/invoices', { page: '1' }, 'Reset filter invoice');
        assert.equal(await invoiceSelect.inputValue(), '');
        for (const label of ['Jatuh tempo mulai', 'Jatuh tempo sampai']) assert.equal(await workspace.getByLabel(label, { exact: true }).inputValue(), '');
        await assertInvoiceList(workspace, data, invoices);
    });
    await run(4, async () => {
        step = 'locate exact payment filter form and method label';
        paymentSelect = await filterSelect(workspace, 'Filter penerimaan', 'Metode penerimaan');
        step = 'select payment method';
        await paymentSelect.selectOption(paymentQuery.method);
        step = 'fill payment verified start';
        await workspace.getByLabel('Tanggal verifikasi mulai (WIB)', { exact: true }).fill(paymentQuery.verified_from);
        step = 'fill payment verified end';
        await workspace.getByLabel('Tanggal verifikasi sampai (WIB)', { exact: true }).fill(paymentQuery.verified_to);
        step = 'submit payment filters and inspect request query';
        const data = await clickList(owner, workspace, path + '/payments', { page: '1', ...paymentQuery }, 'Terapkan filter penerimaan');
        step = 'compare filtered payment API and rendered references';
        await assertPaymentList(owner, workspace, data, selectedPayments);
    });
    await run(5, async () => {
        step = 'payment download query, headers and bytes';
        await exportDownload(owner, workspace, path + '/payments/export', paymentQuery, 'payments', selectedPayments, 'Ekspor penerimaan CSV');
    });
    await run(6, async () => {
        step = 'reset payment inputs and restored records';
        const data = await clickList(owner, workspace, path + '/payments', { page: '1' }, 'Reset filter penerimaan');
        assert.equal(await paymentSelect.inputValue(), '');
        for (const label of ['Tanggal verifikasi mulai (WIB)', 'Tanggal verifikasi sampai (WIB)']) assert.equal(await workspace.getByLabel(label, { exact: true }).inputValue(), '');
        await assertPaymentList(owner, workspace, data, payments);
    });
    await run(7, async () => {
        step = 'compare all-time API summary and rendered totals';
        const response = await get(owner, path + '/finance/summary');
        assert.equal(response.status, 200);
        assert.deepEqual(response.payload.data, summary);
        assert.equal(await workspace.locator(':scope > dl.finance-totals').innerText(), summaryDom);
    });
    const readerPhone = process.env.QA_FINANCE_READER_PHONE ?? process.env.QA_READER_PHONE;
    const readerPassword = process.env.QA_FINANCE_READER_PASSWORD ?? process.env.QA_READER_PASSWORD;
    if (readerPhone && readerPassword) {
        await run(8, async () => {
            step = 'read-only fixture identity and actual grants';
            reader = await newPage(base);
            const readIdentity = await login(reader, base, readerPhone, readerPassword);
            assert.notEqual(readIdentity.id, identity.id);
            const membership = readIdentity.organizations.find(item => item.id === organization);
            assert.ok(membership && !membership.is_owner);
            assert.ok(!['payments.verify', 'payments.refund', 'billing.configure', 'billing.issue'].some(permission => membership.permissions.includes(permission)));
            readerGrants = { billing_read: membership.permissions.includes('billing.read'), payments_read: membership.permissions.includes('payments.read') };
            const menu = reader.getByRole('navigation', { name: 'Menu administrasi organisasi' }).getByRole('button', { name: 'Keuangan', exact: true });
            assert.equal(await menu.count(), readerGrants.billing_read ? 1 : 0);
            if (readerGrants.billing_read) readerWorkspace = await openFinance(reader, organization);
        });
        for (const [index, kind, granted, query, expected, label] of [
            [9, 'invoices', readerGrants.billing_read, invoiceQuery, selectedInvoices, 'Ekspor invoice CSV'],
            [10, 'payments', readerGrants.payments_read, paymentQuery, selectedPayments, 'Ekspor penerimaan CSV'],
        ]) {
            await run(index, async () => {
                step = 'reader export visibility and server permission';
                const visible = !!readerWorkspace && granted;
                assert.equal(await reader.getByRole('button', { name: label, exact: true }).count(), visible ? 1 : 0);
                const response = await get(reader, path + '/' + kind + '/export?' + new URLSearchParams(query), true);
                assert.equal(response.status, granted ? 200 : 403);
                if (granted) {
                    assertCsvHeaders(response.headers, kind);
                    assertCsv(Buffer.from(response.body, 'utf8'), kind, expected);
                } else {
                    assert.match(response.headers['content-type'] ?? '', /application\/json/);
                    assert.ok(JSON.parse(response.body).error);
                }
                cases[index].server_status = response.status;
            });
        }
    } else {
        for (const index of [8, 9, 10]) cases[index] = { ...cases[index], status: 'skipped', reason: 'Read-only synthetic finance fixture credentials were not supplied.' };
    }
    await run(11, async () => {
        step = 'runtime, outbound scope and mutation guard counts';
        assert.equal(metrics.page_errors, 0);
        assert.equal(metrics.external_requests, 0);
        assert.equal(metrics.blocked_mutations, 0);
        assert.equal(metrics.downloads, 2);
    });
    result = { ok: cases.every(item => item.status === 'passed') };
} catch (error) {
    result = { ok: false, failed_stage: stage, failed_step: step, error_type: error?.name ?? 'Error' };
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
