// Run only in the isolated browser QA environment with a synthetic full-access
// operator and a mapped ODP -> customer. Do not edit the saved topology here.
import assert from 'node:assert/strict';
import { pathToFileURL } from 'node:url';
const env = process.env;
const origin = new URL(env.QA_BASE_URL);
assert.ok(['localhost','127.0.0.1','[::1]'].includes(origin.hostname));
const { chromium } = await import(pathToFileURL(env.QA_PLAYWRIGHT_MODULE).href);
const browser = await chromium.launch({
    executablePath: env.QA_CHROMIUM_EXECUTABLE,
    args: env.QA_BROWSER_NO_SANDBOX === '1' ? ['--no-sandbox','--disable-dev-shm-usage'] : ['--disable-dev-shm-usage'],
});
try {
    const page = await browser.newPage({viewport:{width:1440,height:950}});
    const errors = [];
    page.setDefaultTimeout(10000);
    page.on('pageerror', e => errors.push(e.message));
    page.on('response', response => {
        if (response.status() >= 500) errors.push(String(response.status()));
    });
    // Keep tests independent of external providers. The app must remain usable
    // when map tiles are unavailable, including the logical diagram.
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        return url.origin === origin.origin ? route.continue() : route.abort();
    });
    await page.goto(origin.href);
    const button = (name, scope=page) => scope.getByRole('button',{name,exact:true});
    await page.getByLabel('Nomor HP',{exact:true}).fill(env.QA_PHONE);
    await page.getByLabel('Password',{exact:true}).fill(env.QA_PASSWORD);
    await button('Masuk').click();
    const nav = page.getByRole('navigation',{name:'Menu administrasi organisasi'});
    await page.locator('.overview-kpis').waitFor();
    await button('Pelanggan',nav).click();
    await page.locator('.customer-name').first().click();
    await page.locator('dialog[open]').waitFor();
    await button('Tutup',page.locator('dialog > section > .admin-heading')).click();
    await button('GIS & Topologi',nav).click();
    await page.getByLabel('Topologi tersimpan',{exact:true}).selectOption({index:1});
    await page.locator('.pin-odp').first().click();
    await page.locator('.ports button:enabled').first().click();
    await page.locator('.inspector .place').getByText('Lokasi pelanggan').waitFor();
    await button('Diagram').click();
    await page.locator('.connection-node').first().waitFor();
    await button('Peta').click();
    await button('Gambar jalur').click();
    const canvas = page.locator('.fiber-canvas');
    const count = await canvas.locator('.fiber-bend').count();
    await canvas.click({position:{x:85,y:137}});
    await page.getByText('Perubahan belum disimpan',{exact:true}).waitFor();
    assert.equal(await canvas.locator('.fiber-bend').count(),count+1);
    await button('Selesai').click();
    assert.ok(await canvas.evaluate(el => el.classList.contains('leaflet-container')));
    page.once('dialog', d => d.dismiss());
    await button('Ringkasan',nav).click();
    await canvas.waitFor();
    page.once('dialog', d => d.accept());
    await button('Ringkasan',nav).click();
    await page.locator('.overview-kpis').waitFor();
    for (const width of [1024,390]) {
        await page.setViewportSize({width,height:844});
        if (width === 390) {
            await button('Semua menu').click();
            await button('Tutup menu').click();
        }
        const labels = await nav.locator('button').allTextContents();
        assert.equal(labels.length,21);
        for (const label of labels) {
            const tab = button(label.trim(),nav);
            await tab.click();
            await page.waitForLoadState('networkidle');
            assert.equal(await tab.getAttribute('aria-pressed'),'true');
            if (label.trim()==='Jaringan') {
                const network = page.locator('.network-page');
                await network.getByRole('button',{name:/^NAS/,pressed:true}).waitFor();
                assert.equal(await network.locator('form:visible').count(),0);
                assert.equal(await button('Muat ulang',network).count(),1);
                await button('Tambah NAS',network).click();
                await network.getByRole('dialog',{name:'Tambah NAS'}).waitFor();
                await page.keyboard.press('Escape');
                await network.getByRole('dialog').waitFor({state:'hidden'});
            }
            assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),label);
        }
    }
    assert.deepEqual(errors,[]);
    console.log('PASS: customer drawer, offline GIS, draft guard and 21 modules at both widths');
} finally {
    await browser.close();
}
