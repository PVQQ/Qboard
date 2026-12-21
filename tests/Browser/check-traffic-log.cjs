const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const admin = require('./admin-page.cjs');
const rows = [{server_name:'Virginia 443',server_rate:0,raw_u:1048576,raw_d:2097152,u:0,d:0,
    record_at:1783828800,record_date:'2026-07-12'}];
const user = {id:2,uuid:'fixture',email:'buyer@example.test',u:0,d:0,transfer_enable:1073741824,expired_at:null};
async function traffic() {
    const html = execFileSync('php',['tests/Browser/render-traffic.php'],{encoding:'utf8'});
    const browser = await chromium.launch({executablePath:process.env.CHROME_BIN,headless:true});
    try {
        const page = await browser.newPage({locale:'zh-CN'});
        const errors = [];
        page.on('pageerror',e=>errors.push(e.message));
        await page.addInitScript(()=>localStorage.setItem('VUE_NAIVE_ACCESS_TOKEN',
            JSON.stringify({value:'fixture',time:Date.now(),expire:null})));
        await page.route('**/*',route=>{
            const url = new URL(route.request().url()), path = url.pathname;
            if(url.hostname!=='shop.example.test') return route.abort();
            if(path==='/') return route.fulfill({contentType:'text/html',body:html});
            if(path.endsWith('/umi-traffic.js')) return route.fulfill({path:'storage/framework/testing/traffic-theme/assets/umi-traffic.js'});
            const data = path.endsWith('/getTrafficLog') ? rows : path.endsWith('/user/info') ? user : {};
            return route.fulfill({json:{data}});
        });
        await page.goto('https://shop.example.test/#/traffic');
        await page.waitForLoadState('networkidle');
        const body = await page.locator('body').innerText();
        assert.deepEqual(errors,[]);
        assert.match(body,/Virginia 443/);
        assert.match(body,/2026-07-12/);
        assert.doesNotMatch(body,/NaN|Infinity/);
        console.log('PASS user theme traffic log');
    } finally { await browser.close(); }
}
traffic().then(()=>admin(path=>{
    if(path.endsWith('/user/fetch')) return [user];
    if(path.endsWith('/getStatUser')) return rows;
},async page=>{
    await page.getByRole('link',{name:'用户管理',exact:true}).click();
    const row = page.getByRole('row').filter({hasText:user.email});
    await row.locator('[aria-haspopup="menu"]').last().click();
    await page.getByText(/TA的流量记录/).first().click();
    await page.getByText('Virginia 443',{exact:true}).first().waitFor();
    assert.doesNotMatch(await page.locator('body').innerText(),/NaN|Infinity/);
    console.log('PASS admin traffic log');
}));
