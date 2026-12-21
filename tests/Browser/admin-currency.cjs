const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const traffic = { upload: 1024 ** 3, download: 2 * 1024 ** 3, total: 3 * 1024 ** 3 };
const stats = {
    todayIncome: 12345, currentMonthIncome: 120000, dayIncomeGrowth: 5, monthIncomeGrowth: 8,
    currentMonthNewUsers: 2, userGrowth: 12, totalUsers: 4, activeUsers: 2,
    ticketPendingTotal: 0, commissionPendingTotal: 0,
    todayTraffic: traffic, monthTraffic: traffic, totalTraffic: traffic,
};
const totals = [10950, 11600, 18300, 17450, 22950, 26405, 12345];
const overview = {
    list: totals.map((paid_total, i) => ({
        date: '2026-11-0' + (i + 1), paid_total, commission_total: (i + 1) * 100,
        paid_count: 2, commission_count: 1,
    })),
    summary: {
        start_date: '2026-11-01', end_date: '2026-11-07', paid_total: 120000,
        avg_paid_amount: 8571, paid_count: 14, commission_total: 2800,
        commission_count: 7, commission_rate: 2.33,
    },
};

async function dashboard(browser, code, symbol, locale, zero = false) {
    const html = execFileSync('php', ['tests/Browser/render-admin.php', code, symbol], { encoding: 'utf8' });
    assert.match(html, /src="\/assets\/admin-display\//);
    const page = await browser.newPage({ viewport: { width: 1440, height: 1040 }, locale });
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.addInitScript(() => {
        localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({ value: 'fixture', time: Date.now(), expire: null }));
    });
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        const path = url.pathname;
        if (url.hostname !== 'panel.example.test') return route.abort();
        if (path === '/demo') return route.fulfill({ contentType: 'text/html', body: html });
        if (path.startsWith('/assets/')) return route.fulfill({ path: 'public' + path });
        let data = [];
        if (path.endsWith('/config/fetch')) data = { site: { app_name: 'Xboard', currency: code, currency_symbol: symbol } };
        if (path.endsWith('/config/save')) data = true;
        if (path.endsWith('/user/info')) data = { id: 1, is_admin: true, email: 'demo@example.test' };
        if (path.endsWith('/stat/getStats')) data = zero ? { ...stats, todayIncome: null, currentMonthIncome: 0 } : stats;
        if (path.endsWith('/stat/getOrder')) data = overview;
        return route.fulfill({ json: { status: 'success', data } });
    });
    await page.goto('https://panel.example.test/demo?lang=' + locale);
    const prefix = symbol || code + ' ';
    await page.getByText(prefix + '28.00', { exact: true }).first().waitFor({ timeout: 8000 });
    const text = await page.locator('body').innerText();
    if (zero) {
        assert.ok(text.split(prefix + '0.00').length >= 3);
    } else {
        for (const amount of ['123.45', '1200.00', '85.71']) assert.ok(text.includes(prefix + amount), amount);
    }
    if (symbol !== '¥') assert.ok(!text.includes('¥'));
    const ticks = page.locator('.recharts-yAxis .recharts-cartesian-axis-tick-value');
    await ticks.first().waitFor({ timeout: 4000 });
    assert.ok((await ticks.allTextContents()).every(value => value.startsWith(prefix.trimEnd())));
    if (code === 'USD') {
        await page.getByText('System Configuration', { exact: true }).first().click();
        const saved = page.waitForResponse(r => r.url().endsWith('/config/save')
            && r.request().postDataJSON().currency_symbol === '€', { timeout: 8000 });
        await page.getByPlaceholder('CNY', { exact: true }).fill('EUR');
        await page.getByPlaceholder('¥', { exact: true }).fill('€');
        await saved;
        await page.getByText('Dashboard', { exact: true }).first().click();
        await page.getByText('€123.45', { exact: true }).first().waitFor({ timeout: 6000 });
        assert.ok((await page.locator('body').innerText()).includes('€1200.00'));
    }
    assert.deepEqual(errors, []);
    console.log('PASS', code, locale, zero ? 'zero balances' : 'income, commission, chart');
    await page.close();
}

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROME_BIN, headless: true });
    try {
        await dashboard(browser, 'USD', '$', 'en-US');
        await dashboard(browser, 'EUR', '€', 'zh-CN');
        await dashboard(browser, 'CAD', 'CA$', 'en-US');
        await dashboard(browser, 'GBP', '', 'en-US');
        await dashboard(browser, 'CNY', '¥', 'zh-CN', true);
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
