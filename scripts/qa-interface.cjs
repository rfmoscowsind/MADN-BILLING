// Run against an already authenticated Playwright Page in the isolated UI lab.
// Provide a customer with small, nonzero daily usage and optical ACS data,
// and a distribution point with at least one customer outlet.
const assert = require('node:assert/strict')

module.exports = async function checkInterface(page, { customer, point }) {
  await page.locator('small.qa').waitFor()
  assert.equal((await page.locator('small.qa').innerText()).trim(), 'QA · Lokal')
  const button = name => page.getByRole('button', {name, exact:true})
  const dialog = page.locator('dialog[open]')
  const goto = async name => {
    await page.setViewportSize({width:1440, height:900})
    await page.locator('nav').getByRole('button', {name, exact:true}).click()
  }
  const close = async () => {
    await page.keyboard.press('Escape')
    await dialog.waitFor({state:'hidden'})
  }
  async function layout() {
    for (const width of [1440, 820, 360]) {
      await page.setViewportSize({width, height:800})
      const fits = await dialog.evaluate(d => {
        const x = d.querySelector('[aria-label=Tutup]').getBoundingClientRect()
        const box = d.getBoundingClientRect()
        return d.scrollWidth <= d.clientWidth + 1 && x.width < 55 &&
          box.right - x.right < 36 && x.left > box.left + box.width / 2 &&
          document.documentElement.scrollWidth <= innerWidth
      })
      assert(fits, 'Check dialog sizing at width ' + width)
    }
  }
  await goto('Pelanggan')
  const target = page.locator('tbody .inspect').filter({hasText:customer})
  await target.first().waitFor()
  assert.equal(await target.first().innerText(), customer)
  await target.first().click()
  await dialog.locator('.powers').waitFor({timeout:15000})
  assert.equal(await dialog.locator('.powers b').count(), 2)
  const technical = dialog.locator('.acs-reading details')
  assert.equal(await technical.evaluate(el => el.open), false)
  const bars = dialog.locator('.bars [role=listitem]')
  assert([28,29,30,31].includes(await bars.count()))
  assert.match(await dialog.locator('.legend').innerText(), /[1-9].* (?:K?B)\b/)
  assert(await dialog.locator('.bars i').evaluateAll(els => els.some(el => el.clientHeight > 0)))
  await layout()
  await technical.locator('summary').click()
  assert(await technical.locator('.param').count() > 0)
  assert(await technical.locator('.params').evaluate(el => el.clientHeight <= 240 && el.scrollWidth <= el.clientWidth + 1))
  await technical.locator('summary').click()
  const month = dialog.getByLabel('Bulan pemakaian')
  await month.selectOption({index:1})
  await month.selectOption({index:0})
  await dialog.locator('.bars').waitFor()
  await close()

  await goto('GIS')
  await page.locator('.nodes button').filter({hasText:point}).first().click()
  await dialog.locator('button.outlet').first().waitFor()
  assert.equal(await dialog.locator('.setup').isVisible(), false)
  await layout()
  await button('Atur optik').click()
  await button('+ Output kustom').click()
  await dialog.locator('.setup .out').first().waitFor()
  await layout()
  await dialog.locator('.ports .switcher button').first().click()
  await dialog.locator('button.outlet').filter({hasText:'Pelanggan'}).first().click()
  await dialog.locator('.point-path summary').click()
  await dialog.locator('.point-path .facts').waitFor()
  await button('Kembali ke induk').click()
  assert((await dialog.locator('h2').first().innerText()).includes(point))
  await close()

  await goto('Add-on')
  await page.locator('.service-line button').first().click()
  await button('+ Tambah baris').click()
  const row = dialog.locator('.extra-line').last()
  await row.getByLabel('Nama add-on').fill('Contoh')
  await row.getByLabel('Harga (Rp)').fill('12500')
  await layout()
  await close()
  assert.equal(await page.locator('.extra-line').count(), 0)
}
