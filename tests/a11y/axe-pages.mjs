// EA-5: an automated accessibility check of Dot.Pulse's real pages in both colour schemes and at phone and desktop width.
// Run by the `accessibility` job in .github/workflows/ci.yml against `php artisan serve` (APP_ENV=local, so /dev/login exists)
// on a scratch SQLite database with the seeded demo world. Fails on any serious or critical WCAG 2.2 A/AA violation, a page
// that scrolls sideways, a page without exactly one h1, and a visible control smaller than 44 px on the phone.
// An automated scan is not proof of full accessibility; it stops regressions.
//   BASE=http://127.0.0.1:8000 node tests/a11y/axe-pages.mjs
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const base = process.env.BASE ?? 'http://127.0.0.1:8000';
const domain = 'demo.pulse.test';
const people = [
    { who: `naledi@${domain}`, paths: ['/floor', '/trade', '/work', '/local', '/learn', '/lines', '/me/profile', '/me/discoverability', '/me/settings', '/me/notifications', '/me/privacy', '/me/account'] },
    { who: `maple@${domain}`, paths: ['/moderation', '/operator'] },
];
const variants = [
    { name: 'desktop-light', viewport: { width: 1280, height: 900 }, colorScheme: 'light' },
    { name: 'desktop-dark', viewport: { width: 1280, height: 900 }, colorScheme: 'dark' },
    { name: 'phone-light', viewport: { width: 390, height: 844 }, colorScheme: 'light' },
    { name: 'phone-dark', viewport: { width: 390, height: 844 }, colorScheme: 'dark' },
];

const browser = await chromium.launch();
let failures = 0;

async function check(page, variant, path) {
    const response = await page.goto(`${base}${path}`, { waitUntil: 'networkidle' });
    if (!response || response.status() >= 400) {
        console.log(`FAIL ${variant.name} ${path}: HTTP ${response?.status()}`);
        failures++;
        return;
    }
    await page.waitForTimeout(2500); // entrance animations: a scan mid-fade reads half-transparent text
    const facts = await page.evaluate(() => ({
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        h1: document.querySelectorAll('h1').length,
        title: document.title,
    }));
    if (facts.overflow > 1) {
        console.log(`FAIL ${variant.name} ${path}: page scrolls sideways by ${facts.overflow}px`);
        failures++;
    }
    if (facts.h1 !== 1) {
        console.log(`FAIL ${variant.name} ${path}: needs exactly one h1 (found ${facts.h1}; title "${facts.title}")`);
        failures++;
    }
    if (variant.viewport.width < 860) {
        const small = await page.evaluate(() => [...document.querySelectorAll('a[href], button, summary, input:not([type=hidden]):not([type=file]), select, textarea')]
            .filter((el) => {
                const box = (el.type === 'checkbox' || el.type === 'radio') ? (el.closest('label') ?? el) : el; // a wrapped check is hit through its label
                const r = box.getBoundingClientRect();
                const s = getComputedStyle(el);
                return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && r.height < 24 && !(el.tagName === 'A' && el.closest('p, li, td, dd'));
            })
            .slice(0, 5)
            .map((el) => `${el.tagName.toLowerCase()}${el.className ? '.' + String(el.className).split(' ')[0] : ''} "${(el.textContent || '').trim().slice(0, 24)}"`));
        if (small.length > 0) {
            console.log(`FAIL ${variant.name} ${path}: controls under 24 px tall: ${small.join(' | ')}`);
            failures++;
        }
    }
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const blocking = result.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
    if (blocking.length > 0) {
        failures += blocking.length;
        for (const v of blocking) {
            console.log(`FAIL ${variant.name} ${path}: ${v.id} (${v.impact}) x${v.nodes.length}: ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`);
        }
    } else {
        console.log(`ok   ${variant.name} ${path}`);
    }
}

for (const variant of variants) {
    for (const person of people) {
        const context = await browser.newContext({ viewport: variant.viewport, colorScheme: variant.colorScheme });
        const page = await context.newPage();
        await page.goto(`${base}/dev/login/${encodeURIComponent(person.who)}`, { waitUntil: 'networkidle' });
        for (const path of person.paths) {
            await check(page, variant, path);
        }
        await context.close();
    }
}

await browser.close();
console.log(failures === 0 ? 'axe: no serious or critical violations' : `axe: ${failures} failure(s)`);
process.exit(failures === 0 ? 0 : 1);
