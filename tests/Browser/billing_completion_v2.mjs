import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { writeFileSync } from 'node:fs';
import { isAbsolute, join } from 'node:path';
import { pathToFileURL } from 'node:url';

// Real forms and same-origin API readback only. The private guarded CT157
// supplement owns a separate synthetic organization, receipts and calendar.
// No API response is fulfilled or mocked, and no device job is executed.
const names = [
    'owner opens the separately seeded real billing fixture',
    'partial reversal UI preserves the original receipt and creates exact recovery debt',
    'plan-change UI quotes, saves pay-first, and cancels without changing the live mapping',
    'postpaid compensation UI targets an issued invoice and records an audited actual refund',
    'no browser errors, external requests, unexpected writes, or queued network work',
];
const cases = names.map(name => ({ name, status: 'not_run' }));
const metrics = { api_responses: 0, page_errors: 0, external_requests: 0, unexpected_writes: 0, server_errors: 0 };
const csrf = new WeakMap();
const allowedWrites = new Set(['/api/v1/auth/login']);
const runId = Date.now().toString();
let browser;
let artifactPath;
let stage = 'configuration';
let browserClosed = false;
let result;

function required(name) {
    const value = process.env[name];
    assert.ok(value, `Missing synthetic QA input: ${name}`);
    return value;
}

function uuid(value) {
    assert.match(value, /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i,
        'Expected a synthetic fixture UUID.');
    return value.toLowerCase();
}

function failure(error) {
    // Browser errors can include form values. Keep static diagnostics and source
    // frames only; never serialize credentials, page HTML, or response bodies.
    const item = { error_type: error?.name ?? 'Error' };
    if (error?.code === 'ERR_ASSERTION' && error.generatedMessage === false) {
        item.assertion_reason = String(error.message).split('\n')[0].slice(0, 200);
    }
    item.source_frames = [...String(error?.stack ?? '').matchAll(/billing_completion_v2\.mjs:\d+:\d+/g)]
        .slice(0, 5).map(match => match[0]);
    return item;
}

function report(ok, extra = {}) {
    return {
        ok, ...extra, cases, ...metrics, browser_closed: browserClosed,
        passed: cases.filter(item => item.status === 'passed').length,
        failed: cases.filter(item => item.status === 'failed').length,
        not_run: cases.filter(item => item.status === 'not_run').length,
        scope: 'separate_synthetic_billing_browser_fixture',
        evidence: 'real Chromium form submission and actual same-origin ledger readback; no mocked API responses',
        fixture_retention: 'Private QA launcher retains the separate organization and immutable financial evidence for review; this suite deletes no records.',
    };
}

const watchdog = setTimeout(() => {
    const timedOut = report(false, { failed_stage: stage, error_type: 'GlobalTimeout' });
    if (artifactPath) {
        try { writeFileSync(artifactPath, JSON.stringify(timedOut, null, 2) + '\n', { mode: 0o600 }); } catch { /* stdout remains available */ }
    }
    console.log(JSON.stringify(timedOut));
    process.exit(124);
}, 180000);

async function run(index, action) {
    stage = names[index];
    try {
        await action();
        cases[index].status = 'passed';
    } catch (error) {
        cases[index].status = 'failed';
        Object.assign(cases[index], failure(error));
        throw error;
    }
}

async function api(page, path) {
    assert.ok(path.startsWith('/') && !path.startsWith('//'), 'Readback must be an application API path.');
    const response = await page.evaluate(async ({ path, token }) => {
        const result = await fetch('/api/v1' + path, {
            method: 'GET', credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token },
            signal: AbortSignal.timeout(10000),
        });
        return { status: result.status, payload: await result.json() };
    }, { path, token: csrf.get(page) ?? '' });
    assert.equal(response.status, 200, 'Actual ledger readback must succeed.');
    if (response.payload.meta?.csrf_token) csrf.set(page, response.payload.meta.csrf_token);
    return response.payload.data;
}

async function records(page, path) {
    const first = await api(page, path);
    assert.ok(first.last_page <= 3 && Array.isArray(first.data), 'Synthetic fixture list must remain bounded.');
    const rows = [...first.data];
    for (let pageNumber = 2; pageNumber <= first.last_page; pageNumber++) {
        rows.push(...(await api(page, path + (path.includes('?') ? '&' : '?') + 'page=' + pageNumber)).data);
    }
    return rows;
}

async function submitted(page, path, action, method = 'POST') {
    const [response] = await Promise.all([
        page.waitForResponse(item => new URL(item.url()).pathname === '/api/v1' + path
            && item.request().method() === method, { timeout: 12000 }),
        action(),
    ]);
    return { status: response.status(), payload: await response.json() };
}

function section(page, heading) {
    return page.getByRole('heading', { name: heading, exact: true }).locator('xpath=ancestor::section[1]');
}

async function formSelect(panel, label) {
    // A wrapping label includes its option text in getByLabel's text matcher.
    // Keep the exact visible label assertion separate from native selection.
    const escaped = label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const select = panel.locator('label').filter({ hasText: new RegExp('^\\s*' + escaped) }).locator(':scope > select');
    await select.waitFor({ state: 'attached' });
    assert.equal(await select.count(), 1, 'The named field must identify exactly one native select.');
    const actualLabel = await select.locator('xpath=parent::label').evaluate(element =>
        [...element.childNodes].filter(node => node.nodeType === Node.TEXT_NODE)
            .map(node => node.textContent).join('').replace(/\s+/g, ' ').trim());
    assert.equal(actualLabel, label, 'The native select must retain its exact visible field label.');
    return select;
}

function invoiceSnapshot(row) {
    assert.ok(row, 'Expected synthetic invoice to exist.');
    return Object.fromEntries(['id', 'subscription_id', 'kind', 'amount_idr', 'net_idr', 'credited_idr', 'paid_at', 'waived_at']
        .map(key => [key, row[key]]));
}

function intentSnapshot(row) {
    assert.ok(row, 'Expected synthetic network intent to exist.');
    return Object.fromEntries(['id', 'subscription_id', 'mapping_id', 'version', 'desired_state', 'applied_version', 'applied_state']
        .map(key => [key, row[key]]));
}

try {
    assert.equal(required('QA_BILLING_FIXTURE_VERSION'), '1', 'Use the separate guarded billing fixture.');
    const base = new URL(required('QA_BASE_URL'));
    assert.ok(['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname) && base.pathname === '/',
        'Browser acceptance is restricted to the private loopback app.');
    assert.equal(base.username + base.password + base.search + base.hash, '');
    const organization = Number(required('QA_ORGANIZATION_ID'));
    assert.ok(Number.isSafeInteger(organization) && organization > 0);
    const prefix = '/organizations/' + organization;
    const customerId = uuid(required('QA_CUSTOMER_ID'));
    const locationId = uuid(required('QA_LOCATION_ID'));
    const planService = uuid(required('QA_PLAN_SERVICE_ID'));
    const sourceProduct = uuid(required('QA_PLAN_SOURCE_PRODUCT_ID'));
    const targetProduct = uuid(required('QA_PLAN_TARGET_PRODUCT_ID'));
    const targetMapping = uuid(required('QA_PLAN_TARGET_MAPPING_ID'));
    const correctionPayment = uuid(required('QA_CORRECTION_PAYMENT_ID'));
    const correctionInvoice = uuid(required('QA_CORRECTION_INVOICE_ID'));
    const postpaidService = uuid(required('QA_POSTPAID_SERVICE_ID'));
    const postpaidPayment = uuid(required('QA_POSTPAID_PAYMENT_ID'));
    const postpaidInvoice = uuid(required('QA_POSTPAID_INVOICE_ID'));
    const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Jakarta' }).format(new Date());
    assert.equal(required('QA_BILLING_DATE'), today, 'Prepare a fresh financial fixture on the same WIB date.');
    const subscriptionPath = prefix + '/customers/' + customerId + '/locations/' + locationId + '/subscriptions';
    const correctionPath = prefix + '/payments/' + correctionPayment + '/corrections';
    const planPath = prefix + '/subscriptions/' + planService + '/plan-changes';
    for (const path of [correctionPath, planPath, planPath + '/preview', prefix + '/billing/compensations', prefix + '/billing/compensations/preview']) {
        allowedWrites.add('/api/v1' + path);
    }
    const evidence = required('QA_ARTIFACT_DIR');
    assert.ok(isAbsolute(evidence), 'Private evidence directory must be absolute.');
    await mkdir(evidence, { recursive: true, mode: 0o700 });
    artifactPath = join(evidence, 'billing-completion-v2-results.json');
    const modulePath = required('QA_PLAYWRIGHT_MODULE');
    assert.ok(isAbsolute(modulePath), 'Use the installed isolated browser module.');
    const { chromium } = await import(pathToFileURL(modulePath).href);
    browser = await chromium.launch({ headless: true, executablePath: required('QA_CHROMIUM_EXECUTABLE'),
        args: process.env.QA_BROWSER_NO_SANDBOX === '1' ? ['--no-sandbox', '--disable-dev-shm-usage'] : ['--disable-dev-shm-usage'] });
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    await context.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== base.origin && !['data:', 'blob:'].includes(url.protocol)) {
            metrics.external_requests++;
            await route.abort();
        } else if (!['GET', 'HEAD'].includes(request.method())
            && (request.method() !== 'POST' || !allowedWrites.has(url.pathname))) {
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
    let originalCashInvoice;
    let originalPostpaidInvoice;
    let originalCash;
    let originalPostpaid;
    let originalIntents;
    const menu = page.getByRole('navigation', { name: 'Menu administrasi organisasi' });

    await run(0, async () => {
        await page.goto(base.href, { waitUntil: 'domcontentloaded' });
        await page.getByRole('heading', { name: 'Masuk', exact: true }).waitFor();
        await page.getByLabel('Nomor HP', { exact: true }).fill(required('QA_PHONE'));
        await page.getByLabel('Password', { exact: true }).fill(required('QA_PASSWORD'));
        const login = await submitted(page, '/auth/login', () => page.getByRole('button', { name: 'Masuk', exact: true }).click());
        assert.equal(login.status, 200, 'Owner login must succeed through the real form.');
        csrf.set(page, login.payload.meta.csrf_token);
        assert.deepEqual(login.payload.data.organizations.map(row => row.id), [organization], 'Fixture owner must only access the separate QA organization.');
        await page.locator('#identity-heading').filter({ hasText: /^Halo,/ }).waitFor();
        await menu.waitFor();
        const services = await records(page, subscriptionPath);
        assert.equal(services.length, 3, 'Expected three isolated synthetic services.');
        assert.ok(services.every(row => row.status === 'active'), 'Only seeded active services are used.');
        assert.equal(services.find(row => row.id === planService)?.product_id, sourceProduct);
        assert.equal(services.find(row => row.id === postpaidService)?.billing_mode, 'postpaid');
        const invoices = await records(page, prefix + '/invoices');
        assert.equal(invoices.length, 2, 'A fresh billing fixture has exactly two invoices.');
        originalCashInvoice = invoiceSnapshot(invoices.find(row => row.id === correctionInvoice));
        originalPostpaidInvoice = invoiceSnapshot(invoices.find(row => row.id === postpaidInvoice));
        assert.equal(originalCashInvoice.amount_idr, 100000);
        assert.equal(originalPostpaidInvoice.amount_idr, 200000);
        assert.ok(originalCashInvoice.paid_at && originalPostpaidInvoice.paid_at, 'Both fixture receipts must already be verified.');
        originalCash = await api(page, correctionPath);
        originalPostpaid = await api(page, prefix + '/payments/' + postpaidPayment + '/corrections');
        assert.equal(originalCash.records.total, 0, 'Never reuse a previously corrected fixture.');
        originalIntents = (await records(page, prefix + '/network/intents')).map(intentSnapshot).sort((a, b) => a.id.localeCompare(b.id));
        assert.equal((await records(page, prefix + '/network/outbox')).length, 0, 'Fixture must contain no queued device work.');
    });

    await run(1, async () => {
        await menu.getByRole('button', { name: 'Keuangan', exact: true }).click();
        const receipts = section(page, 'Penerimaan terbaru');
        await receipts.locator(':scope > ul.admin-records > li').filter({ hasText: 'synthetic-billing-browser-cash' })
            .getByRole('button', { name: 'Rekonsiliasi', exact: true }).click();
        const panel = section(page, 'Rekonsiliasi penerimaan');
        const amount = panel.getByLabel('Nominal koreksi alokasi dalam rupiah', { exact: true });
        await amount.waitFor();
        assert.equal(await amount.count(), 1, 'The selected receipt has exactly one real allocation.');
        assert.equal(await amount.getAttribute('max'), '100000');
        await (await formSelect(panel, 'Jenis koreksi')).selectOption('reversal');
        await amount.fill('40000');
        await panel.getByLabel('Jatuh tempo invoice pengganti', { exact: true }).fill(today);
        await panel.getByLabel(/^Referensi bukti eksternal/).fill('synthetic-browser-reversal-' + runId);
        await panel.getByLabel('Alasan dan dasar persetujuan', { exact: true }).fill('Synthetic browser reversal acceptance; no real funds.');
        const submit = panel.getByRole('button', { name: 'Catat koreksi penerimaan', exact: true });
        assert.equal(await submit.isDisabled(), true, 'Unconfirmed financial corrections must not be submittable.');
        await panel.getByRole('checkbox', { name: /Dana refund atau reversal sudah/ }).check();
        await panel.getByRole('checkbox', { name: /Koreksi dan nominal telah disetujui/ }).check();
        const saved = await submitted(page, correctionPath, () => submit.click());
        assert.equal(saved.status, 201, 'The actual correction endpoint must create the approved record.');
        assert.equal(saved.payload.data.principal_idr, 40000);
        const recoveryId = uuid(saved.payload.data.items[0].recovery_invoice_id);
        assert.equal(saved.payload.data.provider_transfer_performed, false);
        assert.equal(saved.payload.data.automatic_network_change, false);
        await panel.getByText('synthetic-browser-reversal-' + runId, { exact: false }).waitFor();
        const after = await api(page, correctionPath);
        assert.deepEqual(after.receipt, originalCash.receipt, 'Correction must preserve the original verified receipt.');
        assert.equal(after.records.total, 1);
        assert.equal(after.balance.principal_remaining_idr, 60000);
        assert.equal(after.allocations[0].allocated_idr, originalCash.allocations[0].allocated_idr);
        assert.equal(after.allocations[0].remaining_idr, 60000);
        const invoices = await records(page, prefix + '/invoices');
        assert.deepEqual(invoiceSnapshot(invoices.find(row => row.id === correctionInvoice)), originalCashInvoice,
            'Correction must preserve the original paid invoice.');
        const recovery = invoices.find(row => row.id === recoveryId);
        assert.equal(recovery?.kind, 'manual_recovery');
        assert.equal(recovery?.amount_idr, 40000);
        assert.equal(recovery?.paid_at, null);
        await page.getByText(recoveryId, { exact: true }).waitFor();
        await amount.fill('60001');
        await panel.getByRole('checkbox', { name: /Dana refund atau reversal sudah/ }).check();
        await panel.getByRole('checkbox', { name: /Koreksi dan nominal telah disetujui/ }).check();
        assert.equal(await submit.isDisabled(), true, 'UI must enforce the reduced remaining correction cap.');
        await amount.fill('0');
        await panel.screenshot({ path: join(evidence, 'billing-partial-reversal.png') });
    });

    await run(2, async () => {
        await menu.getByRole('button', { name: 'Pelanggan', exact: true }).click();
        await page.locator('.customer-workspace > ul.admin-records > li').filter({ hasText: 'Synthetic browser account' })
            .getByRole('button', { name: 'Lokasi', exact: true }).click();
        const locations = section(page, 'Lokasi pemasangan');
        await locations.locator(':scope > ul.admin-records > li').filter({ hasText: 'Synthetic browser site' })
            .getByRole('button', { name: 'Layanan', exact: true }).click();
        const services = section(page, 'Layanan lokasi');
        await services.locator(':scope > ul.admin-records > li').filter({ has: page.getByText(planService, { exact: true }) })
            .getByRole('button', { name: 'Ubah paket', exact: true }).click();
        const panel = section(page, 'Perubahan paket');
        await panel.getByText('Ajukan perubahan paket', { exact: true }).click();
        await panel.getByRole('button', { name: 'Muat pilihan paket', exact: true }).click();
        await panel.getByRole('option', { name: /Synthetic browser upgrade/ }).waitFor({ state: 'attached' });
        await (await formSelect(panel, 'Paket tujuan')).selectOption(targetMapping);
        await (await formSelect(panel, 'Waktu perubahan')).selectOption('pay_first');
        const preview = await submitted(page, planPath + '/preview', () => panel.getByRole('button', { name: 'Hitung penawaran', exact: true }).click());
        assert.equal(preview.status, 200);
        assert.equal(preview.payload.data.product_id, targetProduct);
        assert.equal(preview.payload.data.new_monthly_idr, 300000);
        assert.equal(preview.payload.data.old_monthly_idr, 150000);
        assert.equal(preview.payload.data.payment_required_before_network, true);
        assert.ok(preview.payload.data.quoted_charge_idr > 0, 'Real quote must contain a positive upgrade difference.');
        await panel.getByLabel('Alasan perubahan', { exact: true }).fill('Synthetic browser pay-first request; cancel before payment.');
        const created = await submitted(page, planPath, () => panel.getByRole('button', { name: 'Simpan perubahan paket', exact: true }).click());
        assert.equal(created.status, 201);
        assert.equal(created.payload.data.status, 'awaiting_payment');
        assert.equal(created.payload.data.network_verified, false);
        assert.equal(created.payload.data.quoted_charge_idr, preview.payload.data.quoted_charge_idr);
        const changeId = uuid(created.payload.data.id);
        const planInvoiceId = uuid(created.payload.data.invoice_id);
        const pending = (await records(page, prefix + '/invoices')).find(row => row.id === planInvoiceId);
        assert.equal(pending?.amount_idr, preview.payload.data.quoted_charge_idr);
        assert.equal(pending?.paid_at, null);
        assert.equal((await records(page, subscriptionPath)).find(row => row.id === planService)?.product_id, sourceProduct);
        await panel.getByText('Menunggu pembayaran', { exact: true }).waitFor();
        await panel.getByRole('button', { name: 'Batalkan', exact: true }).click();
        await panel.getByLabel('Alasan pembatalan', { exact: true }).fill('Synthetic browser cancellation before payment or network dispatch.');
        const cancelPath = planPath + '/' + changeId + '/cancel';
        allowedWrites.add('/api/v1' + cancelPath);
        const cancelled = await submitted(page, cancelPath, () => panel.getByRole('button', { name: 'Konfirmasi pembatalan', exact: true }).click());
        assert.equal(cancelled.status, 200);
        assert.equal(cancelled.payload.data.status, 'cancelled');
        await panel.getByText('Dibatalkan', { exact: true }).waitFor();
        const credited = (await records(page, prefix + '/invoices')).find(row => row.id === planInvoiceId);
        assert.equal(credited?.amount_idr, pending.amount_idr);
        assert.equal(credited?.credited_idr, pending.amount_idr);
        assert.equal(credited?.net_idr, 0);
        assert.ok(credited?.waived_at, 'Cancellation must credit the original unpaid plan invoice.');
        assert.equal((await records(page, subscriptionPath)).find(row => row.id === planService)?.product_id, sourceProduct);
        await panel.screenshot({ path: join(evidence, 'billing-plan-change-cancelled.png') });
    });

    await run(3, async () => {
        await page.locator('dialog.customer-drawer > section > .admin-heading').getByRole('button', { name: 'Tutup', exact: true }).click();
        await menu.getByRole('button', { name: 'Kompensasi', exact: true }).click();
        const content = page.locator('.workspace-content');
        await (await formSelect(content, 'Sasaran')).selectOption('subscriptions');
        await content.getByLabel('Cari pelanggan', { exact: true }).fill('Synthetic browser account');
        await content.getByRole('button', { name: 'Cari pelanggan', exact: true }).click();
        await content.getByRole('option', { name: 'Synthetic browser account', exact: true }).waitFor({ state: 'attached' });
        await (await formSelect(content, 'Pelanggan')).selectOption(customerId);
        await content.getByRole('checkbox', { name: /Synthetic browser postpaid/ }).check();
        await (await formSelect(content, 'Penerapan')).selectOption('postpaid_reconciliation');
        await content.getByLabel('Tanggal rekonsiliasi', { exact: true }).fill(today);
        const preview = await submitted(page, prefix + '/billing/compensations/preview',
            () => content.getByRole('button', { name: 'Pratinjau layanan terdampak', exact: true }).click());
        assert.equal(preview.status, 200);
        assert.equal(preview.payload.data.count, 1);
        assert.deepEqual(preview.payload.data.subscription_ids, [postpaidService]);
        assert.equal(preview.payload.data.invoice_targets[0].invoice_id, postpaidInvoice);
        assert.equal(preview.payload.data.invoice_targets[0].paid, true);
        await content.getByRole('cell', { name: 'Sudah dibayar', exact: true }).waitFor();
        assert.equal(await content.getByLabel('Berlaku mulai', { exact: true }).isDisabled(), true);
        const incident = 'synthetic-browser-postpaid-' + runId;
        await content.getByLabel('Referensi insiden', { exact: true }).fill(incident);
        await content.getByLabel('Referensi bukti gangguan', { exact: true }).fill('synthetic-browser-impact-' + runId);
        await content.getByLabel('Durasi gangguan (menit)', { exact: true }).fill('60');
        await content.getByLabel('Nominal rupiah', { exact: true }).fill('10000');
        await content.getByLabel('Alasan', { exact: true }).fill('Synthetic paid postpaid compensation; no real outage or transfer.');
        await content.getByRole('checkbox', { name: /Dampak gangguan dan/ }).check();
        const approved = await submitted(page, prefix + '/billing/compensations',
            () => content.getByRole('button', { name: 'Setujui kompensasi', exact: true }).click());
        assert.equal(approved.status, 201);
        assert.equal(approved.payload.data.grants[0].target_invoice_id, postpaidInvoice);
        assert.equal(approved.payload.data.grants[0].consumed_at, null);
        assert.deepEqual(invoiceSnapshot((await records(page, prefix + '/invoices')).find(row => row.id === postpaidInvoice)),
            originalPostpaidInvoice, 'Approval must queue review without changing a paid invoice.');
        const review = (await records(page, prefix + '/billing/reviews')).find(row => row.invoice_id === postpaidInvoice);
        assert.equal(review?.reason, 'postpaid_compensation');
        await menu.getByRole('button', { name: 'Keuangan', exact: true }).click();
        const panel = section(page, 'Koreksi periode tagihan');
        const inspected = await submitted(page, prefix + '/billing/reviews/' + review.id,
            () => panel.locator(':scope > ul.admin-records > li').filter({ hasText: postpaidInvoice })
                .getByRole('button', { name: 'Periksa', exact: true }).click(), 'GET');
        assert.equal(inspected.status, 200);
        assert.equal(inspected.payload.data.kind, 'refund');
        assert.equal(inspected.payload.data.delta_idr, 10000);
        await panel.getByRole('heading', { name: 'Refund koreksi', exact: true }).waitFor();
        await panel.getByLabel('Referensi pengembalian aktual', { exact: true }).fill('synthetic-postpaid-refund-' + runId);
        await panel.getByLabel('Tanggal uang dikembalikan', { exact: true }).fill(today);
        await panel.getByLabel('Catatan verifikasi', { exact: true }).fill('Synthetic receipt evidence verified in isolated browser acceptance.');
        await panel.getByRole('checkbox', { name: /Saya sudah mengembalikan uang sesuai selisih/ }).check();
        const resolvePath = prefix + '/billing/reviews/' + review.id + '/resolve';
        allowedWrites.add('/api/v1' + resolvePath);
        const resolved = await submitted(page, resolvePath, () => panel.getByRole('button', { name: 'Catat refund aktual', exact: true }).click());
        assert.equal(resolved.status, 201);
        assert.equal(resolved.payload.data.kind, 'refund');
        assert.equal(resolved.payload.data.amount_idr, 10000);
        await panel.getByText('Refund aktual tercatat. Pembayaran dan invoice awal tetap tersimpan.', { exact: true }).waitFor();
        const afterInvoice = (await records(page, prefix + '/invoices')).find(row => row.id === postpaidInvoice);
        assert.equal(afterInvoice?.amount_idr, 200000);
        assert.equal(afterInvoice?.net_idr, 190000);
        assert.equal(afterInvoice?.credited_idr, 10000);
        assert.equal(afterInvoice?.paid_at, originalPostpaidInvoice.paid_at);
        const afterReceipt = await api(page, prefix + '/payments/' + postpaidPayment + '/corrections');
        assert.deepEqual(afterReceipt.receipt, originalPostpaid.receipt, 'Postpaid refund preserves the original receipt.');
        assert.equal(afterReceipt.allocations[0].allocated_idr, 200000);
        assert.equal(afterReceipt.balance.principal_remaining_idr, 190000);
        const batch = (await records(page, prefix + '/billing/compensations')).find(row => row.id === approved.payload.data.id);
        assert.equal(batch?.grants[0].applied_idr, 10000);
        assert.ok(batch?.grants[0].consumed_at, 'Approved targeted compensation must be consumed exactly once by review.');
        assert.equal((await api(page, prefix + '/billing/reviews/' + review.id)).resolved, true);
        assert.equal((await records(page, prefix + '/billing/reviews')).length, 0);
        await panel.screenshot({ path: join(evidence, 'billing-postpaid-review-complete.png') });
    });

    await run(4, async () => {
        const current = (await records(page, prefix + '/network/intents')).map(intentSnapshot).sort((a, b) => a.id.localeCompare(b.id));
        assert.deepEqual(current, originalIntents, 'Financial UI actions must not alter the seeded network mapping or version.');
        assert.equal((await records(page, prefix + '/network/outbox')).length, 0);
        assert.equal((await records(page, prefix + '/payments')).length, 2, 'Corrections must not create replacement receipts.');
        assert.equal(metrics.page_errors, 0);
        assert.equal(metrics.external_requests, 0);
        assert.equal(metrics.unexpected_writes, 0);
        assert.equal(metrics.server_errors, 0);
        assert.ok(metrics.api_responses > 30, 'The suite must exercise actual application API readback.');
    });
    result = report(true);
} catch (error) {
    result = report(false, { failed_stage: stage, ...failure(error) });
    process.exitCode = 1;
} finally {
    if (browser) {
        try {
            await browser.close();
            browserClosed = true;
        } catch (error) {
            result = report(false, { failed_stage: 'browser cleanup', ...failure(error) });
            process.exitCode = 1;
        }
    }
    result ??= report(false, { failed_stage: stage });
    result.browser_closed = browserClosed;
    if (artifactPath) await writeFile(artifactPath, JSON.stringify(result, null, 2) + '\n', { mode: 0o600 });
    console.log(JSON.stringify(result));
    clearTimeout(watchdog);
}
