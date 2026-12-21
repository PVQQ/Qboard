const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');
const assert = require('node:assert/strict');

module.exports = async function admin(dataFor, test, options = {}) {
    const html = execFileSync('php', ['tests/Browser/render-admin.php', 'USD', '$'], { encoding: 'utf8' });
    assert.match(html, /src="\/assets\/admin-display\//);
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN, headless: true});
    try {
        const page = await browser.newPage({locale:'zh-CN', viewport:{width:1420,height:930}, ...options});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.setDefaultTimeout(6000);
        await page.addInitScript(() => {
            localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({value:'fixture', time:Date.now(), expire:null}));
        });
        const traffic = {upload:0,download:0,total:0};
        await page.route('**/*', async route => {
            const req = route.request(), url = new URL(req.url()), path = url.pathname;
            if (url.hostname !== 'panel.example.test') return route.abort();
            if (path === '/demo') return route.fulfill({contentType:'text/html',body:html});
            if (path.startsWith('/assets/')) return route.fulfill({path:'public'+path});
            let data = await dataFor(path, req, url);
            if (path.endsWith('/user/info')) data = {id:1,is_admin:true,email:'demo@example.test'};
            if (path.endsWith('/stat/getStats')) data = {todayIncome:0,currentMonthIncome:0,dayIncomeGrowth:0,
                monthIncomeGrowth:0,userGrowth:0,todayNewUsers:0,currentMonthNewUsers:0,totalUsers:0,activeUsers:0,ticketPendingTotal:0,commissionPendingTotal:0,todayTraffic:traffic,monthTraffic:traffic,totalTraffic:traffic};
            if (path.endsWith('/stat/getOrder')) data = {list:[],summary:{paid_total:0,paid_count:0,commission_total:0,commission_rate:0,commission_count:0,avg_paid_amount:0}};
            return route.fulfill({json:{status:'success',data:data ?? []}});
        });
        await page.goto('https://panel.example.test/demo?lang=zh-CN');
        try {
            await test(page);
            assert.deepEqual(errors, []);
        } catch (error) {
            console.error(errors, (await page.locator('body').innerText()).slice(-650));
            throw error;
        }
    } finally {
        await browser.close();
    }
};
