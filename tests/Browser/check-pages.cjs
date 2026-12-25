const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const admin = require('./admin-page.cjs');

const now = Math.floor(Date.now() / 1000);
const plan = (id, name, extra) => ({id, name, tags:[], content:'- Fast', transfer_enable:100, speed_limit:null, device_limit:null, reset_method:1, renew:1,
    month_price:null, quarter_price:null, half_year_price:null, year_price:null, two_year_price:null, three_year_price:null, onetime_price:null, reset_price:null, ...extra});
const plans = [
    plan(1, 'Starter', {month_price:500, year_price:5000, tags:['Popular'], speed_limit:100, device_limit:1}),
    plan(2, 'Premium', {month_price:2000, reset_price:900, content:JSON.stringify([{feature:'Games', support:true}, {feature:'Router', support:false}])}),
    plan(3, 'Pack', {onetime_price:3000, reset_method:2}),
];
const guides = {
    Start:[{id:1, category:'Start', title:'First steps', updated_at:now, body:'# First steps\n\nHello <b>there</b>\n\n```\nsecret-link\n```'}],
    Windows:[{id:2, category:'Windows', title:'Setup', updated_at:now, body:'Install the unicorn client.'}],
};
const user = {id:2, uuid:'fixture', email:'buyer@example.test', plan_id:1, expired_at:now + 86400 * 40, balance:0};

async function member(test, {info = user, orders = []} = {}) {
    const html = execFileSync('php', ['tests/Browser/render-traffic.php'], {encoding:'utf8'});
    const browser = await chromium.launch({executablePath:process.env.CHROME_BIN, headless:true});
    const errors = [], outside = [], sent = [];
    try {
        const page = await browser.newPage({locale:'en-US', userAgent:'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0'});
        page.setDefaultTimeout(6000);
        page.on('pageerror', error => errors.push(error.message));
        await page.addInitScript(() => {
            const save = (key, value) => localStorage.setItem(key, JSON.stringify({value, time:Date.now(), expire:null}));
            save('VUE_NAIVE_ACCESS_TOKEN', 'fixture');
            save('VUE_NAIVE_LOCALE', 'en-US');
        });
        await page.route('**/*', route => {
            const url = new URL(route.request().url()), path = url.pathname;
            if (url.hostname !== 'shop.example.test') {
                outside.push(url.href);
                return route.abort();
            }
            if (path === '/') return route.fulfill({contentType:'text/html', body:html});
            if (path.endsWith('/umi-traffic.js')) return route.fulfill({path:'storage/framework/testing/traffic-theme/assets/umi-traffic.js'});
            if (route.request().method() === 'POST') sent.push([path.split('/user/')[1], Object.fromEntries(new URLSearchParams(route.request().postData()))]);
            const id = Number(url.searchParams.get('id'));
            const data = path.endsWith('/plan/fetch') ? (id ? plans.find(item => item.id === id) : plans)
                : path.endsWith('/knowledge/fetch') ? guides : path.endsWith('/user/info') ? info
                : path.endsWith('/comm/config') ? {currency:'USD', currency_symbol:'$'} : path.endsWith('/order/fetch') ? orders
                : path.endsWith('/coupon/check') ? {name:'Ten off', type:2, value:10, code:'TEN'}
                : path.endsWith('/order/save') ? 'ORDER1' : path.endsWith('/order/cancel') ? true : {};
            return route.fulfill({json:{data}});
        });
        const open = async path => {
            await page.goto('https://shop.example.test/#' + path);
            await page.locator('.qb h1, .qb h2').first().waitFor();
        };
        await test({page, open, sent, text:() => page.locator('.qb').innerText()});
        assert.deepEqual(errors, []);
        assert.deepEqual(outside.filter(url => /iconify|simplesvg|unisvg/.test(url)), []);
    } catch (error) {
        console.error(errors, (await browser.contexts()[0].pages()[0].locator('body').innerText()).slice(0, 900));
        throw error;
    } finally {
        await browser.close();
    }
}

(async () => {
    await member(async ({page, open, text}) => {
        await open('/plan');
        const row = name => page.locator('.qb-sheet > li').filter({hasText:name});
        assert.match(await row('Starter').innerText(), /Popular[\s\S]*Your plan until[\s\S]*100 GB a month[\s\S]*Up to 100 Mbps\s+1 device[\s\S]*\$5\.00 a month[\s\S]*Renew/);
        assert.match(await row('Pack').innerText(), /100 GB in total[\s\S]*\$30\.00/);
        assert.equal(await row('Premium').locator('.is-missing').innerText(), 'Router');
        await page.getByText('1 year').click();
        assert.match(await row('Starter').innerText(), /\$4\.17 a month\s+\$50\.00 for 1 year\s*Save 16%/);
        // Not sold for a year, so it keeps its own price.
        assert.match(await row('Premium').innerText(), /\$20\.00 a month\s+Only sold for 1 month\./);
        await row('Starter').getByRole('button').click();
        await page.waitForURL(/plan\/1\?period=year_price/);
        await page.getByText('Your order').waitFor();
        assert.match(await text(), /Starter, 1 year\s+\$50\.00/);
        console.log('PASS plans');
    });

    await member(async ({page, open, sent, text}) => {
        await open('/plan/2');
        // Only a member of this plan can buy a reset.
        assert.doesNotMatch(await text(), /Reset used data/);
        await page.getByPlaceholder('Coupon code').fill('TEN');
        await page.getByRole('button', {name:'Apply'}).click();
        await page.getByText('−$2.00').waitFor();
        assert.match(await text(), /Total\s+\$18\.00\s+USD/);
        await page.getByRole('button', {name:'Place order'}).click();
        await page.getByRole('button', {name:'Confirm Cancel'}).click();
        await page.locator('.n-dialog').filter({hasText:'overwrite'}).getByRole('button', {name:'Confirm'}).click();
        await page.waitForURL(/order\/ORDER1/);
        assert.deepEqual(sent, [
            ['coupon/check', {code:'TEN', plan_id:'2', period:'month_price'}],
            ['order/cancel', {trade_no:'OLD'}],
            ['order/save', {plan_id:'2', period:'month_price', coupon_code:'TEN'}],
        ]);
        console.log('PASS checkout with an unpaid order and another plan');
    }, {orders:[{status:0, trade_no:'OLD'}]});

    await member(async ({page, open, sent}) => {
        await open('/plan/2');
        await page.getByText('Reset used data').click();
        await page.getByRole('button', {name:'Place order'}).click();
        await page.waitForURL(/order\/ORDER1/);
        assert.deepEqual(sent, [['order/save', {plan_id:'2', period:'reset_price'}]]);
        console.log('PASS checkout of a reset');
    }, {info:{...user, plan_id:2}});

    await member(async ({page, open, text}) => {
        await open('/knowledge');
        assert.match(await text(), /For this device\s+Setup\s+Install the unicorn client/);
        await page.getByPlaceholder('Search guides').fill('unicorn');
        assert.deepEqual(await page.locator('.qb-list strong').allInnerTexts(), ['Setup']);
        await page.getByPlaceholder('Search guides').fill('nothing here');
        await page.getByText('No guide matches “nothing here”').waitFor();
        await page.getByPlaceholder('Search guides').fill('');
        await page.getByText('First steps').click();
        await page.waitForURL(/knowledge\?id=1/);
        await page.locator('.qb article').waitFor();
        assert.equal(await page.locator('.qb article h1').count(), 1);
        assert.equal(await page.locator('.qb-code button').innerText(), 'Copy');
        assert.match(await page.locator('.qb article').innerHTML(), /<b>there<\/b>/);
        await page.goBack();
        await page.getByPlaceholder('Search guides').waitFor();
        console.log('PASS guides');
    });

    const article = {id:7, title:'Quick start', category:'Start', language:'en-US', show:1, updated_at:now};
    const saved = [];
    await admin((path, request, url) => {
        if (path.endsWith('/knowledge/fetch')) return url.searchParams.get('id') ? {...article, body:'Hello'} : [article, {...article, id:8, language:'zh-CN'}];
        if (path.endsWith('/knowledge/save')) return saved.push(request.postDataJSON()) > 0;
        if (path.endsWith('/plan/fetch')) return [{id:1, name:'Starter', tags:['Popular'], show:1, sell:1, renew:1, transfer_enable:100, speed_limit:null,
            device_limit:3, capacity_limit:20, users_count:9, active_users_count:7, prices:{monthly:5, yearly:50}, group:{name:'Basic'}}];
    }, async page => {
        await page.getByRole('link', {name:'知识库管理', exact:true}).click();
        const rows = page.locator('tbody tr');
        await rows.first().waitFor();
        assert.match(await rows.nth(0).innerText(), /English/);
        assert.match(await rows.nth(1).innerText(), /简体中文/);
        await rows.nth(0).getByRole('button', {name:/复制为新文章/}).click();
        await page.locator('input[name=title]').and(page.locator('[value="Quick start"]')).waitFor();
        await page.getByRole('button', {name:'提交'}).click();
        await page.waitForTimeout(500);
        assert.deepEqual(saved.map(({id, title, body, show}) => ({id, title, body, show})), [{id:null, title:'Quick start', body:'Hello', show:false}]);

        await page.getByRole('link', {name:'套餐管理', exact:true}).click();
        const starter = page.locator('tbody tr').filter({hasText:'Starter'});
        await starter.waitFor();
        const text = await starter.innerText();
        for (const part of ['Popular', '100 GB', '不限速, 3 台设备', '权限组 Basic', '名额 7 / 20', '$5.00', '$50.00']) assert.ok(text.includes(part), part + ' in ' + text);
        console.log('PASS admin articles and plans');
    });
})().catch(error => { console.error(error); process.exitCode = 1; });
