import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { isAbsolute, join } from 'node:path';
import { pathToFileURL } from 'node:url';

// All identities and ledger records are synthetic, provisioned in the dedicated
// loopback PostgreSQL browser environment. No intercepted API response fixtures.
const runId = String(Date.now());
const popName = 'Synthetic V2 browser POP ' + runId;
const roleName = 'Synthetic V2 scoped technician ' + runId;
const incident = 'synthetic-browser-v2-' + runId;
const names = [
    'owner dashboard displays the real scoped report and cohort drilldown',
    'theme preference persists through reload',
    'area creation persists through the actual scoped API',
    'custom role saves through the actual API while parent navigation remains blocked',
    'compensation preview pins actual services and saves reviewed compensation',
    'customer signs into a self-scoped portal without staff navigation',
    'customer invoice and payment history match actual ledger records',
    'missing telemetry is shown as unavailable rather than live or zero',
    'mobile portal retains navigation and stays inside the viewport',
    'mobile administration retains access to operational navigation',
    'no browser runtime errors or requests outside the isolated app',
];
const cases = names.map(name => ({name,status:'not_run'}));
const errors=[];let externalRequests=0;let apiResponses=0;let browser;let stage='configuration';
const required=name=>{const value=process.env[name];assert.ok(value,`Missing synthetic QA input ${name}`);return value;};
const csrf=new WeakMap();
async function run(index,fn){stage=names[index];try{await fn();cases[index].status='passed';}catch(e){cases[index].status='failed';cases[index].error_type=e?.name??'Error';throw e;}}
async function api(page,path,method='GET',body){const result=await page.evaluate(async({path,method,body,token})=>{const response=await fetch('/api/v1'+path,{method,credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':token},body:body===undefined?undefined:JSON.stringify(body),signal:AbortSignal.timeout(10000)});return{status:response.status,payload:await response.json()};},{path,method,body,token:csrf.get(page)??''});if(result.payload.meta?.csrf_token)csrf.set(page,result.payload.meta.csrf_token);return result;}
async function pageFor(base,viewport){const context=await browser.newContext({viewport});await context.route('**/*',async route=>{const url=new URL(route.request().url());if(url.origin!==base.origin&&!['data:','blob:'].includes(url.protocol)){externalRequests++;await route.abort();}else await route.continue();});const page=await context.newPage();page.setDefaultTimeout(12000);page.on('pageerror',e=>errors.push(e.name));page.on('response',r=>{if(new URL(r.url()).pathname.startsWith('/api/v1/'))apiResponses++;});return{context,page};}
async function login(page,base,phone,password){await page.goto(base.href,{waitUntil:'domcontentloaded'});await page.getByRole('heading',{name:'Masuk',exact:true}).waitFor();await page.getByLabel('Nomor HP',{exact:true}).fill(phone);await page.getByLabel('Password',{exact:true}).fill(password);const [response]=await Promise.all([page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1/auth/login'&&r.request().method()==='POST'),page.getByRole('button',{name:'Masuk',exact:true}).click()]);assert.equal(response.status(),200);const payload=await response.json();csrf.set(page,payload.meta.csrf_token);await page.locator('#identity-heading').filter({hasText:/^Halo,/}).waitFor();return payload.data;}
async function submitted(page,path,method,fn){const [response]=await Promise.all([page.waitForResponse(r=>new URL(r.url()).pathname==='/api/v1'+path&&r.request().method()===method),fn()]);return{status:response.status(),payload:await response.json()};}
let result;
try{
    const base=new URL(required('QA_BASE_URL'));
    assert.ok(['127.0.0.1','localhost','[::1]'].includes(base.hostname)&&base.pathname==='/');
    assert.equal(base.username+base.password+base.search+base.hash,'');
    const modulePath=required('QA_PLAYWRIGHT_MODULE');assert.ok(isAbsolute(modulePath));
    const {chromium}=await import(pathToFileURL(modulePath).href);
    browser=await chromium.launch({headless:true,executablePath:required('QA_CHROMIUM_EXECUTABLE'),args:process.env.QA_BROWSER_NO_SANDBOX==='1'?['--no-sandbox','--disable-dev-shm-usage']:['--disable-dev-shm-usage']});
    const organization=Number(required('QA_ORGANIZATION_ID'));assert.ok(Number.isSafeInteger(organization)&&organization>0);
    const binding=required('QA_PORTAL_BINDING');assert.match(binding,/^[a-f0-9-]{36}$/);
    const prefix='/organizations/'+organization;
    const owner=await pageFor(base,{width:1440,height:1000});
    const customer=await pageFor(base,{width:1280,height:900});
    const evidence=required('QA_ARTIFACT_DIR');assert.ok(isAbsolute(evidence));await mkdir(evidence,{recursive:true,mode:0o700});
    await run(0,async()=>{
        await login(owner.page,base,required('QA_PHONE'),required('QA_PASSWORD'));
        await owner.page.getByRole('heading',{name:'Ringkasan',exact:true}).waitFor();
        await owner.page.locator('.overview-kpis').waitFor();
        const report=await api(owner.page,prefix+'/finance/report');assert.equal(report.status,200);assert.equal(report.payload.data.collection.invoiced_idr,250000);assert.equal(report.payload.data.receipts.principal_idr,175000);
        await owner.page.locator('.cohort-card').filter({hasText:'Segera jatuh tempo'}).click();
        const cohort=owner.page.locator('.overview-workspace .admin-editor');await cohort.getByText('Synthetic browser account',{exact:true}).waitFor();
        assert.equal(await cohort.locator('tbody tr').count(),1);
        await cohort.getByRole('button',{name:'Tutup',exact:true}).click();
        await owner.page.screenshot({path:join(evidence,'admin-overview-desktop.png'),fullPage:true});
    });
    await run(1,async()=>{
        await owner.page.getByRole('button',{name:'Gunakan mode gelap',exact:true}).click();
        assert.equal(await owner.page.locator('html').getAttribute('data-theme'),'dark');
        await owner.page.reload({waitUntil:'domcontentloaded'});await owner.page.locator('.overview-kpis').waitFor();
        assert.equal(await owner.page.locator('html').getAttribute('data-theme'),'dark');
        await owner.page.screenshot({path:join(evidence,'admin-overview-dark.png'),fullPage:true});
        await owner.page.getByRole('button',{name:'Gunakan mode terang',exact:true}).click();
        const me=await api(owner.page,'/me');assert.equal(me.status,200);
    });
    const menu=owner.page.getByRole('navigation',{name:'Menu administrasi organisasi'});
    await run(2,async()=>{
        await menu.getByRole('button',{name:'Area & POP',exact:true}).click();
        const content=owner.page.locator('.workspace-content');await content.getByRole('heading',{name:'Area & POP',exact:true}).waitFor();
        await content.getByRole('combobox',{name:/^Jenis/}).selectOption('pop');await content.getByLabel('Nama',{exact:true}).fill(popName);
        const created=await submitted(owner.page,prefix+'/access-scopes','POST',()=>content.getByRole('button',{name:'Tambah cakupan',exact:true}).click());assert.equal(created.status,201);
        await content.getByRole('cell',{name:popName,exact:true}).waitFor();
        const rows=await api(owner.page,prefix+'/access-scopes');assert.equal(rows.status,200);assert.ok(rows.payload.data.data.some(row=>row.name===popName&&row.kind==='pop'));
    });
    await run(3,async()=>{
        await menu.getByRole('button',{name:'Role',exact:true}).click();await owner.page.getByRole('button',{name:'Tambah role',exact:true}).click();
        await owner.page.getByLabel('Nama role',{exact:true}).fill(roleName);
        await owner.page.getByLabel('customers.read',{exact:true}).check();await owner.page.getByLabel('customers.edit',{exact:true}).check();
        // Delay forwarding the real request only; never replace its response.
        // This exercises a slow save without allowing the parent workspace to
        // unmount the active editor or log out before its outcome is known.
        let release;
        const held=new Promise(resolve=>{release=resolve;});
        const roleUrl=base.origin+'/api/v1'+prefix+'/roles';
        const holdWrite=async route=>{if(route.request().method()==='POST')await held;await route.continue();};
        await owner.page.route(roleUrl,holdWrite);
        let created;
        try{
            const saving=submitted(owner.page,prefix+'/roles','POST',()=>owner.page.getByRole('button',{name:'Simpan role',exact:true}).click());
            await menu.locator('button:disabled').first().waitFor();
            assert.equal(await menu.locator('button:not(:disabled)').count(),0);
            assert.equal(await owner.page.getByRole('button',{name:'Keluar',exact:true}).isDisabled(),true);
            release();
            created=await saving;
        }finally{release();await owner.page.unroute(roleUrl,holdWrite);}
        assert.equal(created.status,201);assert.deepEqual([...created.payload.data.permissions].sort(),['customers.edit','customers.read']);
        await owner.page.getByText(roleName,{exact:true}).waitFor();
    });
    await run(4,async()=>{
        const before = await api(owner.page,prefix+'/billing/compensations');assert.equal(before.status,200);
        await menu.getByRole('button',{name:'Kompensasi',exact:true}).click();const content=owner.page.locator('.workspace-content');
        await content.getByLabel('Cari pelanggan',{exact:true}).fill('Synthetic browser account');await content.getByRole('button',{name:'Cari pelanggan',exact:true}).click();
        await content.getByRole('option',{name:'Synthetic browser account',exact:true}).waitFor({state:'attached'});
        await content.getByRole('combobox',{name:/^Pelanggan/}).selectOption(required('QA_CUSTOMER_ID'));
        const preview=await submitted(owner.page,prefix+'/billing/compensations/preview','POST',()=>content.getByRole('button',{name:'Pratinjau layanan terdampak',exact:true}).click());assert.equal(preview.status,200);assert.equal(preview.payload.data.count,3);assert.match(preview.payload.data.target_hash,/^[a-f0-9]{64}$/);
        await content.getByLabel('Referensi insiden',{exact:true}).fill(incident);await content.getByLabel('Referensi bukti gangguan',{exact:true}).fill('synthetic-browser-v2-evidence');await content.getByLabel('Durasi gangguan (menit)',{exact:true}).fill('60');await content.getByLabel('Nominal rupiah',{exact:true}).fill('1000');await content.getByLabel('Alasan',{exact:true}).fill('Synthetic isolated browser acceptance; no production outage.');
        await content.getByRole('checkbox',{name:/Dampak gangguan/}).check();
        const created=await submitted(owner.page,prefix+'/billing/compensations','POST',()=>content.getByRole('button',{name:'Setujui kompensasi',exact:true}).click());assert.equal(created.status,201);assert.equal(created.payload.data.grants.length,3);
        await content.getByText(incident,{exact:false}).first().waitFor();
        const batches=await api(owner.page,prefix+'/billing/compensations');assert.equal(batches.status,200);assert.equal(batches.payload.data.total,before.payload.data.total+1);
    });
    await run(5,async()=>{
        const identity=await login(customer.page,base,required('QA_PORTAL_PHONE'),required('QA_PORTAL_PASSWORD'));assert.deepEqual(identity.organizations,[]);
        const portal=customer.page.getByRole('region',{name:'Portal pelanggan',exact:true});await portal.locator('.connection-card').first().waitFor();assert.equal(await portal.locator('.connection-card').count(),3);assert.equal(await customer.page.getByRole('navigation',{name:'Menu administrasi organisasi'}).count(),0);
        assert.equal((await api(customer.page,prefix+'/customers')).status,404);
        const services=await api(customer.page,'/me/portal/'+binding+'/services');assert.equal(services.status,200);assert.equal(services.payload.data.total,3);assert.ok(services.payload.data.data.every(row=>row.monthly_price_idr===150000));
        await customer.page.screenshot({path:join(evidence,'customer-services-desktop.png'),fullPage:true});
    });
    await run(6,async()=>{
        const navigation=customer.page.getByRole('navigation',{name:'Navigasi pelanggan'});await navigation.getByRole('button',{name:'Tagihan',exact:true}).click();
        await customer.page.getByText('Pembayaran online belum tersedia.',{exact:false}).waitFor();assert.equal(await customer.page.locator('.portal-invoice').count(),2);assert.equal(await customer.page.getByRole('button',{name:'Buat pembayaran',exact:true}).count(),0);
        await navigation.getByRole('button',{name:'Riwayat pembayaran',exact:true}).click();await customer.page.locator('.portal-workspace .compact-table tbody tr').first().waitFor();
        assert.equal(await customer.page.locator('.portal-workspace .compact-table tbody tr').count(),2);
        const payments=await api(customer.page,'/me/portal/'+binding+'/payments');assert.equal(payments.status,200);assert.equal(payments.payload.data.total,2);assert.equal(payments.payload.data.data.reduce((sum,row)=>sum+row.amount_idr,0),175000);
    });
    await run(7,async()=>{
        await customer.page.getByRole('navigation',{name:'Navigasi pelanggan'}).getByRole('button',{name:'Layanan',exact:true}).click();
        // These verified synthetic services deliberately have no collector rows.
        // The actual Go/PostgreSQL bridge returns an empty sample set; an empty
        // measurement must remain unknown, including both displayed totals.
        const [response]=await Promise.all([
            customer.page.waitForResponse(r=>new URL(r.url()).pathname.startsWith('/api/v1/me/portal/'+binding+'/services/')&&new URL(r.url()).pathname.endsWith('/usage')),
            customer.page.getByRole('button',{name:'Lihat pemakaian',exact:true}).first().click(),
        ]);
        assert.equal(response.status(),200);const payload=await response.json();assert.deepEqual(payload.data.buckets,[]);assert.equal(payload.data.interval_seconds,300);
        await customer.page.getByText('Belum ada interval yang dapat ditampilkan.',{exact:true}).waitFor();assert.equal(await customer.page.locator('.actual-chart').count(),0);
        assert.deepEqual(await customer.page.getByRole('region',{name:'Grafik pemakaian terukur',exact:true}).locator('.finance-totals dd').allTextContents(),['—','—']);
    });
    await run(8,async()=>{
        await customer.page.setViewportSize({width:390,height:844});await customer.page.getByRole('navigation',{name:'Navigasi pelanggan'}).getByRole('button',{name:'Tagihan',exact:true}).click();await customer.page.locator('.portal-invoice').first().waitFor();
        assert.ok(await customer.page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'Mobile portal must not overflow horizontally');
        await customer.page.screenshot({path:join(evidence,'customer-invoices-mobile.png'),fullPage:true});
    });
    await run(9,async()=>{
        await owner.page.setViewportSize({width:390,height:844});await menu.getByRole('button',{name:'Ringkasan',exact:true}).click();await owner.page.locator('.overview-kpis').waitFor();
        assert.ok(await owner.page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'Mobile administration must not overflow horizontally');await owner.page.screenshot({path:join(evidence,'admin-overview-mobile.png'),fullPage:true});
    });
    await run(10,async()=>{assert.deepEqual(errors,[]);assert.equal(externalRequests,0);assert.ok(apiResponses>20);});
    result={status:'passed',cases,api_responses:apiResponses,external_requests:externalRequests,page_errors:errors.length};
}catch(error){result={status:'failed',stage,error_type:error?.name??'Error',message:error?.message??'Browser acceptance failed',cases,api_responses:apiResponses,external_requests:externalRequests,page_errors:errors.length};process.exitCode=1;}
finally{if(browser)await browser.close();const dir=process.env.QA_ARTIFACT_DIR;if(dir&&isAbsolute(dir)){await mkdir(dir,{recursive:true,mode:0o700});await writeFile(join(dir,'completion-v2-results.json'),JSON.stringify(result,null,2)+'\n',{mode:0o600});}console.log(JSON.stringify(result));}
