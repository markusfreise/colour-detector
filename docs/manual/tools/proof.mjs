// The picture on the first screen of the app and the one that shared links show (Open Graph): the
// sample "Rooftops at dusk" as numbered areas and, over it, the recipe of one of them. Both parts
// come from the running app (npm run dev in the repository root), in English and German.
//
//   node tools/proof.mjs      # resources/howto/proof-<lang>.webp, public/og-<lang>.jpg

import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright'
import sharp from 'sharp'

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const APP = process.env.MANUAL_APP ?? 'http://127.0.0.1:5173/'
const SAMPLE = 'Rooftops at dusk'
// The area whose recipe is shown, as a place in the picture (0..1): a blue band of the sky.
const SPOT = { x: 0.44, y: 0.11 }

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM || undefined })
for (const lang of ['en', 'de']) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 3 })
  await context.addInitScript((lang) => {
    localStorage.setItem('colour-detector:preferences', JSON.stringify({ language: lang, theme: 'light' }))
    localStorage.setItem('colour-detector:layout', JSON.stringify({ collapsed: { controls: true, palette: true }, positions: {}, settingsShown: true }))
    localStorage.setItem('colour-detector:tour', 'seen')
  }, lang)
  const page = await context.newPage()
  await page.goto(APP, { waitUntil: 'networkidle' })
  await page.addStyleTag({
    content: '.inspector { box-shadow: none !important } .inspector__more, .inspector__close, .inspector .flyout__handle { display: none !important }',
  })
  const store = (fn, arg) =>
    page.evaluate(
      ([fn, arg]) => new Function('s', 'arg', `return (${fn})(s, arg)`)(document.querySelector('#app').__vue_app__.config.globalProperties.$pinia._s.get('analysis'), arg),
      [fn.toString(), arg],
    )
  await page.getByRole('button', { name: lang === 'de' ? 'Beispiele' : 'Samples' }).first().click()
  await store((s) => Object.assign(s.settings, { colours: 12, simplify: 2 }))
  await page.locator('.samples__open').nth(2).click()
  await page.waitForTimeout(1500)
  await page.waitForFunction(() => {
    const s = document.querySelector('#app').__vue_app__.config.globalProperties.$pinia._s.get('analysis')
    return !s.busy && s.entries.length
  }, null, { timeout: 90000 })
  await page.waitForTimeout(800)
  const canvas = page.locator('.painting__canvas')
  const picture = Buffer.from((await canvas.evaluate((c) => c.toDataURL('image/png'))).split(',')[1], 'base64')
  const { width, height } = await sharp(picture).metadata()
  const at = await canvas.boundingBox()
  await page.mouse.click(at.x + at.width * SPOT.x, at.y + at.height * SPOT.y)
  await page.locator('.inspector').waitFor()
  await page.waitForTimeout(600)
  console.log(lang, SAMPLE, (await page.locator('.inspector').innerText()).replace(/\s+/g, ' '))
  const card = await page.locator('.inspector').screenshot({ animations: 'disabled', omitBackground: true })

  // The spot as the app marks it, and the card over the dark lower part.
  const compose = async (file, size, crop, cardWidth, place) => {
    const scale = size.width / crop.width
    const { info } = await sharp(card).resize({ width: cardWidth }).toBuffer({ resolveWithObject: true })
    // The round corners of the card cut free of what lay behind it in the window.
    const round = Buffer.from(`<svg width="${info.width}" height="${info.height}" xmlns="http://www.w3.org/2000/svg"><rect x="1" y="1" width="${info.width - 2}" height="${info.height - 2}" rx="${Math.round(cardWidth * 0.028)}"/></svg>`)
    const over = await sharp(card).resize({ width: cardWidth }).ensureAlpha().composite([{ input: round, blend: 'dest-in' }]).png().toBuffer({ resolveWithObject: true })
    const r = 13
    const spot = Buffer.from(`<svg width="${4 * r}" height="${4 * r}" xmlns="http://www.w3.org/2000/svg"><circle cx="${2 * r}" cy="${2 * r}" r="${r}" fill="#242424" stroke="#fff" stroke-width="5"/></svg>`)
    const base = await sharp(picture).extract(crop).resize(size.width, size.height).toBuffer()
    const image = sharp(base).composite([
      { input: spot, left: Math.round((SPOT.x * width - crop.left) * scale - 2 * r), top: Math.round((SPOT.y * height - crop.top) * scale - 2 * r) },
      { input: over.data, ...place(over.info) },
    ])
    await (file.endsWith('.jpg') ? image.flatten({ background: '#fff' }).jpeg({ quality: 86 }) : image.webp({ quality: 86 })).toFile(path.join(ROOT, file))
  }
  await compose(`resources/howto/proof-${lang}.webp`, { width: 1040, height: 1040 }, { left: 0, top: 0, width, height: width }, 800, (c) => ({ left: 120, top: 1040 - c.height - 60 }))
  const ogHeight = Math.round((width * 630) / 1200)
  await compose(`public/og-${lang}.jpg`, { width: 1200, height: 630 }, { left: 0, top: Math.round(height * 0.03), width, height: ogHeight }, 560, (c) => ({ left: 1200 - 560 - 50, top: Math.round((630 - c.height) / 2) }))
  await context.close()
}
await browser.close()
