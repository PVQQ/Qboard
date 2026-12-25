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
    Start:[{id:1, category:'Start', language:'en-US', title:'First steps', updated_at:now, body:'# First steps\n\nHello <b>there</b>\n\n```\nsecret-link\n```'}],
    Windows:[{id:2, category:'Windows', language:'en-US', title:'Setup', updated_at:now, body:'<h1>Setup</h1>\n<p>Install the unicorn client.</p>'}],
};
const chineseGuides = {
    入门:[{id:3, category:'入门', language:'zh-CN', title:'快速开始', updated_at:now, body:'# 快速开始\n\n先安装客户端。\n\n地址：https://shop.example.test/s/token，请勿分享。\n\n<textarea>https://shop.example.test/s/token</textarea>\n\n## 导入\n\n```\nsecret-link\n```'},
        {id:4, category:'入门', language:'zh-CN', title:'续费', updated_at:now, body:'在订单页续费。'}],
    English:[{id:5, category:'English', language:'en-US', title:'Refunds', updated_at:now, body:'Within 7 days.'}],
};
/** Does to the page what the translation of Chrome does: every text goes into <font>, also a text that comes later. */
function translate(words) {
    const change = node => {
        const text = node.data.trim(), own = node.parentElement?.closest('[translate=no], font, script, style');
        if (own || !words[text]) return;
        const font = document.createElement('font'), inner = document.createElement('font');
        inner.textContent = words[text];
        font.append(inner);
        node.replaceWith(font);
    };
    const all = root => {
        const texts = document.createTreeWalker(root, NodeFilter.SHOW_TEXT), found = root.nodeType === 3 ? [root] : [];
        while (texts.nextNode()) found.push(texts.currentNode);
        found.forEach(change);
    };
    document.documentElement.classList.add('translated-ltr');
    all(document.body);
    new MutationObserver(changes => changes.forEach(({addedNodes}) => addedNodes.forEach(node => node.isConnected && all(node)))).observe(document.body, {childList:true, subtree:true});
}
const user = {id:2, uuid:'fixture', email:'buyer@example.test', plan_id:1, expired_at:now + 86400 * 40, balance:0};

let guideRequests = 0;

/** Ten percent off with the coupon, which is not for a reset, 1.00 for the member and 2.50 from the balance. */
function quote({plan_id, period, coupon_code}) {
    const price = plans.find(({id}) => id === Number(plan_id))?.[period];
    if (!price || plan_id === '3' || coupon_code && (coupon_code !== 'TEN' || period === 'reset_price')) return null;
    const coupon = coupon_code ? price / 10 : 0;
    return {price, coupon, coupon_name:coupon_code ? 'Ten off' : null, member:100, credit:0, balance:250, total:price - coupon - 350};
}
async function member(test, {info = user, orders = [], signedIn = true, articles = guides, locale = 'en-US'} = {}) {
    const html = execFileSync('php', ['tests/Browser/render-traffic.php'], {encoding:'utf8'});
    const browser = await chromium.launch({executablePath:process.env.CHROME_BIN, headless:true});
    const errors = [], outside = [], sent = [];
    let delay = 0;
    try {
        const page = await browser.newPage({locale, userAgent:'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0'});
        page.setDefaultTimeout(6000);
        page.on('pageerror', error => errors.push(error.message));
        await page.addInitScript(signedIn => {
            // Most browsers list more than the language they are set to.
            Object.defineProperty(navigator, 'languages', {get:() => [navigator.language, 'en-US', 'en', 'zh-CN']});
            const save = (key, value) => localStorage.setItem(key, JSON.stringify({value, time:Date.now(), expire:null}));
            if (signedIn) save('VUE_NAIVE_ACCESS_TOKEN', 'fixture');
            save('VUE_NAIVE_LOCALE', 'en-US');
        }, signedIn);
        await page.route('**/*', async route => {
            const url = new URL(route.request().url()), path = url.pathname;
            if (url.hostname !== 'shop.example.test') {
                outside.push(url.href);
                return route.abort();
            }
            if (path === '/') return route.fulfill({contentType:'text/html', body:html});
            if (path.endsWith('/umi-traffic.js')) return route.fulfill({path:'storage/framework/testing/traffic-theme/assets/umi-traffic.js'});
            if (route.request().method() === 'POST') sent.push([path.split('/user/')[1], Object.fromEntries(new URLSearchParams(route.request().postData()))]);
            if (path.endsWith('/knowledge/fetch')) {
                guideRequests++;
                await new Promise(resolve => setTimeout(resolve, delay));
            }
            if (path.endsWith('/order/quote')) {
                const own = delay;
                // Only this answer is late.
                delay = 0;
                await new Promise(resolve => setTimeout(resolve, own));
            }
            const id = Number(url.searchParams.get('id'));
            const answer = quote(Object.fromEntries(new URLSearchParams(route.request().postData() || '')));
            const data = path.endsWith('/plan/fetch') ? (id ? plans.find(item => item.id === id) : plans)
                : path.endsWith('/knowledge/fetch') ? articles : path.endsWith('/user/info') ? info
                : path.endsWith('/comm/config') ? {tos_url:'/terms', currency:'USD', currency_symbol:'$', policies:{terms:'/terms', refund:'https://example.com/refund'}} : path.endsWith('/order/fetch') ? orders
                : path.endsWith('/order/quote') ? answer
                : path.endsWith('/order/save') ? 'ORDER1' : path.endsWith('/order/cancel') ? true : {};
            // Laravel answers a refused coupon this way.
            return data === null ? route.fulfill({status:400, json:{status:'fail', message:'Invalid coupon', data}}) : route.fulfill({json:{data}});
        });
        const open = async path => {
            await page.goto('https://shop.example.test/#' + path);
            await page.locator('.qb h1, .qb h2').first().waitFor();
        };
        await test({page, open, sent, wait:time => { delay = time; }, text:() => page.locator('.qb').innerText()});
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
        // A dash instead of the check mark
        const mark = selector => row('Premium').locator(selector).evaluate(item => getComputedStyle(item, '::before').borderLeftWidth);
        assert.deepEqual([await mark('li:not(.is-missing)'), await mark('.is-missing')], ['2px', '0px']);
        await page.getByText('1 year').click();
        assert.match(await row('Starter').innerText(), /\$4\.17 a month\s+\$50\.00 for 1 year\s*Save 16%/);
        // Not sold for a year, so it keeps its own price.
        assert.match(await row('Premium').innerText(), /\$20\.00 a month\s+Only sold for 1 month\./);
        assert.deepEqual(await page.locator('.qb-policies a').evaluateAll(links => links.map(link => [link.textContent, link.getAttribute('href')])),
            [['Terms of service', '/terms'], ['Refund policy', 'https://example.com/refund']]);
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
        assert.match(await text(), /Ten off\s*Remove\s+−\$2\.00\s+Member discount\s+−\$1\.00\s+From your balance\s+−\$2\.50\s+Total\s+\$14\.50\s+USD[\s\S]*By placing this order you accept:\s+Terms of service\s+Refund policy/);
        await page.getByRole('button', {name:'Place order'}).click();
        await page.getByRole('button', {name:'Confirm Cancel'}).waitFor();
        // While the questions are open, the order stays as the buyer has seen it.
        assert.equal(await page.locator('.qb-option input:not(:disabled), .qb-order button:not(:disabled)').count(), 0);
        await page.getByRole('button', {name:'Confirm Cancel'}).click();
        await page.locator('.n-dialog').filter({hasText:'overwrite'}).getByRole('button', {name:'Confirm'}).click();
        await page.waitForURL(/order\/ORDER1/);
        assert.deepEqual(sent, [
            ['order/quote', {plan_id:'2', period:'month_price'}],
            ['order/quote', {plan_id:'2', period:'month_price', coupon_code:'TEN'}],
            ['order/cancel', {trade_no:'OLD'}],
            ['order/save', {plan_id:'2', period:'month_price', coupon_code:'TEN'}],
        ]);
        console.log('PASS checkout with an unpaid order and another plan');
    }, {orders:[{status:0, trade_no:'OLD'}]});

    await member(async ({page, open, sent, text}) => {
        await open('/plan/2');
        await page.getByPlaceholder('Coupon code').fill('TEN');
        await page.getByRole('button', {name:'Apply'}).click();
        await page.getByText('−$2.00').waitFor();
        // The coupon is not for a reset, so it goes away and the rest stays right.
        await page.getByText('Reset used data').click();
        await page.getByText('Invalid coupon').first().waitFor();
        await page.getByPlaceholder('Coupon code').waitFor();
        await page.getByText('$5.50').waitFor();
        assert.doesNotMatch(await text(), /Ten off/);
        sent.length = 0;
        await page.getByRole('button', {name:'Place order'}).click();
        await page.waitForURL(/order\/ORDER1/);
        assert.deepEqual(sent, [['order/save', {plan_id:'2', period:'reset_price'}]]);
        console.log('PASS checkout of a reset');
    }, {info:{...user, plan_id:2}});

    await member(async ({page, open, sent, text, wait}) => {
        await open('/plan/1');
        await page.getByText('$1.50').waitFor();
        // The answer for the year comes after the one for the month.
        wait(400);
        await page.getByText('1 year').click();
        await page.locator('.qb-option').getByText('1 month', {exact:true}).click();
        await page.waitForTimeout(700);
        assert.match(await text(), /Total\s+\$1\.50/);
        // The coupon counts, although another period is chosen before its answer comes.
        await page.getByPlaceholder('Coupon code').fill('TEN');
        wait(400);
        await page.getByRole('button', {name:'Apply'}).click();
        await page.getByText('1 year').click();
        await page.locator('.qb-total strong').getByText('$41.50').waitFor();
        assert.match(await text(), /Ten off\s*Remove\s+−\$5\.00/);
        // A removed coupon does not come back that way.
        wait(400);
        await page.getByRole('button', {name:'Remove'}).click();
        await page.locator('.qb-option').getByText('1 month', {exact:true}).click();
        await page.locator('.qb-total strong').getByText('$1.50').waitFor();
        await page.waitForTimeout(500);
        assert.doesNotMatch(await text(), /Ten off/);
        // The plan is sold out, so the unpaid order stays.
        await open('/plan/3');
        await page.getByText('Your balance, member discount').waitFor();
        sent.length = 0;
        await page.getByRole('button', {name:'Place order'}).click();
        await page.waitForTimeout(300);
        assert.deepEqual(sent.map(([path]) => path), ['order/quote']);
        console.log('PASS checkout with late and refused answers');
    }, {orders:[{status:0, trade_no:'OLD'}]});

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
        await page.getByText('Setup').first().click();
        // The title comes once.
        assert.match(await page.locator('.qb article').innerText(), /^Setup\s+Updated .*\s+Install the unicorn client\.$/);
        assert.equal(guideRequests, 1);
        await open('/plan');
        await open('/knowledge');
        // After the visit to another page, the member may have a plan.
        assert.equal(guideRequests, 2);
        console.log('PASS guides');
    });

    await member(async ({page, open, text, wait}) => {
        const state = async () => [new URL(page.url()).search + new URL(page.url()).hash, await page.evaluate(() => document.documentElement.lang)];
        await open('/plan');
        await page.evaluate(() => { location.hash = '#/knowledge'; });
        // Most guides are in Chinese, so the page loads as a Chinese page. Browsers go by that when they offer to translate.
        await page.waitForURL(/\?guides=zh-CN#\/knowledge$/);
        await page.locator('.qb-foreign').waitFor();
        assert.deepEqual(await state(), ['?guides=zh-CN#/knowledge', 'zh-CN']);
        assert.match(await text(), /^Guides\s+Written in Simplified Chinese\. Use the translate button/);
        for (const part of ['.qb-head', 'aside', 'header:not(.qb-head)']) assert.equal(await page.locator(part).first().getAttribute('translate'), 'no', part);
        await page.evaluate(translate, {入门:'Getting started', 快速开始:'Quick start', 续费:'Renewal', '先安装客户端。':'Install the client first.', 导入:'Import', 'secret-link':'WRONG', Guides:'WRONG', 'All guides':'WRONG'});
        assert.match(await text(), /^Guides\s+Getting started\s+English\s+Getting started\s+Quick start\s+Renewal/);
        // The search finds the words of the translation and those of the original.
        const search = page.getByPlaceholder('Search guides'), titles = () => page.locator('.qb-list strong').allInnerTexts();
        await search.pressSequentially('quick');
        assert.deepEqual(await titles(), ['Quick start']);
        await search.fill('续费');
        assert.deepEqual(await titles(), ['Renewal']);
        await search.fill('');
        await page.getByText('Quick start').click();
        await page.getByText('Install the client first.').waitFor();
        assert.match(await text(), /^All guides\s+Quick start\s+Updated [\s\S]*Install the client first\.\s+地址：https:\/\/shop\.example\.test\/s\/token，请勿分享。[\s\S]*Import\s+secret-link\s+Copy/);
        // The address of the subscription does not go to the service that translates.
        assert.equal(await page.locator('article span[translate=no]').innerText(), 'https://shop.example.test/s/token');
        assert.equal(await page.locator('article textarea').inputValue(), 'https://shop.example.test/s/token');
        await page.goBack();
        await page.getByText('Renewal').first().waitFor();
        // A guide in the language of the member opens as a page in that language, and the other pages do too.
        await page.getByText('Refunds').click();
        await page.waitForURL('https://shop.example.test/#/knowledge?id=5');
        await page.getByText('Within 7 days.').waitFor();
        assert.deepEqual([(await state())[1], await page.locator('.qb-foreign').count()], ['en-US', 0]);
        await page.getByRole('button', {name:'All guides'}).click();
        await page.waitForURL(/\?guides=zh-CN#\/knowledge$/);
        await page.locator('.qb-foreign').waitFor();
        await page.evaluate(() => { location.hash = '#/plan'; });
        await page.waitForURL('https://shop.example.test/#/plan');
        await page.locator('.qb-sheet').first().waitFor();
        assert.equal((await state())[1], 'en-US');
        await page.goBack();
        await page.locator('.qb-guides').waitFor();
        assert.deepEqual(await state(), ['?guides=zh-CN#/knowledge', 'zh-CN']);
        // The member leaves before the guides are there. The next page must not load again.
        await open('/plan');
        wait(500);
        await page.evaluate(() => { window.mark = true; location.hash = '#/knowledge'; });
        await page.locator('.qb-guides, .qb [aria-busy]').first().waitFor({timeout:300}).catch(() => {});
        await page.evaluate(() => { location.hash = '#/plan'; });
        await page.waitForTimeout(900);
        assert.deepEqual([page.url(), await page.evaluate(() => window.mark)], ['https://shop.example.test/#/plan', true]);
        console.log('PASS guides in another language, with a browser that translates');
    }, {articles:chineseGuides});

    await member(async ({page, open, text}) => {
        // This browser offers no translation from Chinese, but it can translate the menu.
        await open('/knowledge');
        assert.match(await text(), /^Guides\s+入门/);
        assert.deepEqual([page.url(), await page.evaluate(() => document.documentElement.lang)], ['https://shop.example.test/#/knowledge', 'en-US']);
        console.log('PASS guides in the language of the browser');
    }, {articles:chineseGuides, locale:'zh-CN'});

    await member(async ({page}) => {
        await page.goto('https://shop.example.test/#/register');
        const consent = page.getByRole('checkbox');
        await consent.waitFor();
        assert.match(await consent.innerText(), /I have read and accept: Terms of service Refund policy/);
        assert.equal(await consent.getByText('Terms of service').getAttribute('href'), '/terms');
        assert.equal(await page.getByRole('button', {name:'Register'}).isDisabled(), true);
        await consent.click({position:{x:8, y:8}});
        assert.equal(await page.getByRole('button', {name:'Register'}).isDisabled(), false);
        console.log('PASS sign-up with the terms');
    }, {signedIn:false});

    const article = {id:7, title:'Quick start', category:'Start', language:'en-US', all_languages:true, show:1, updated_at:now};
    let merged = [article, {...article, id:8, language:'zh-CN', all_languages:false}];
    const sent = [];
    await admin((path, request, url) => {
        if (path.endsWith('/knowledge/fetch')) return merged;
        if (path.endsWith('/knowledge/merge')) { sent.push(request.postDataJSON()); merged = [article]; return true; }
        if (path.endsWith('/plan/fetch')) return [{id:1, name:'Starter', tags:['Popular'], show:1, sell:1, renew:1, transfer_enable:100, speed_limit:null,
            device_limit:3, capacity_limit:20, users_count:9, active_users_count:7, prices:{monthly:5, yearly:50}, group:{name:'Basic'}}];
    }, async page => {
        await page.getByRole('link', {name:'知识库管理', exact:true}).click();
        const rows = page.locator('tbody tr');
        await rows.first().waitFor();
        assert.match(await rows.nth(0).innerText(), /English/);
        assert.match(await rows.nth(1).innerText(), /简体中文/);
        // One article is still separate for its language.
        assert.equal(await page.getByRole('button', {name:'合并多语言文章'}).count(), 0);
        merged = [{...article, all_languages:false}, {...article, id:8, language:'zh-CN', all_languages:false}];
        await page.reload();
        await page.getByRole('button', {name:'合并多语言文章'}).click();
        await page.getByRole('dialog').getByRole('combobox').selectOption('en-US');
        await page.getByRole('button', {name:'保留该语言'}).click();
        await page.getByRole('dialog').waitFor({state:'detached'});
        assert.deepEqual(sent, [{language:'en-US'}]);

        await page.getByRole('link', {name:'套餐管理', exact:true}).click();
        const starter = page.locator('tbody tr').filter({hasText:'Starter'});
        await starter.waitFor();
        const text = await starter.innerText();
        for (const part of ['Popular', '100 GB', '不限速, 3 台设备', '权限组 Basic', '名额 7 / 20', '$5.00', '$50.00']) assert.ok(text.includes(part), part + ' in ' + text);
        console.log('PASS admin articles and plans');
    });
})().catch(error => { console.error(error); process.exitCode = 1; });
