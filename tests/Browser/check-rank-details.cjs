const assert = require('node:assert/strict');
const admin = require('./admin-page.cjs');
process.env.TRAFFIC_TIMEZONE = 'America/New_York';
const GiB = 1024 ** 3;
const nodeNames = ['Virginia · 443','Tokyo · 8443','Frankfurt · 443','Seoul · 443','Los Angeles · 443'];
const emails = ['alex','brook','cameron','devin','eden'].map(name=>name+'@example.test');
const requests = [];
const start = 1783828800;
const end = start + 86400;
admin((path,req,url)=>{
    const params = Object.fromEntries(url.searchParams);
    const node = params.type==='node';
    if (path.endsWith('/getTrafficRank')) return (node?nodeNames:emails).map((name,i)=>({
        name,id:String(i+1),value:[40,28,25,19,13][i]*GiB,change:12,previousValue:0,
        start_time:start,end_time:end,
    }));
    if (path.endsWith('/getTrafficRankDetails')) {
        requests.push(params);
        const rows = (node?emails:nodeNames).map((name,index)=>{
            const actual = [16,11,6,4,3][index]*GiB;
            return {id:index+1,name,upload:actual/4,download:actual*3/4,actual,billed:[8,22,4,3,3][index]*GiB};
        }).sort((a,b)=>b[params.sort]-a[params.sort]);
        return {from:'2026-07-12',through:'2026-07-12',timezone:'America/New_York',
            actual:40*GiB,billed:40*GiB,entries:rows.length,difference:0,rows};
    }
},async page=>{
    await page.getByRole('button',{name:nodeNames[0],exact:true}).click();
    const dialog = page.getByRole('dialog');
    const first = dialog.locator('tbody tr').first();
    await first.getByText(emails[0]).waitFor();
    assert.equal(requests[0].type,'node');
    assert.equal(requests[0].start_time,String(start));
    assert.equal(requests[0].end_time,String(end));
    assert.equal(requests[0].id,'1');
    assert.equal(requests[0].sort,'actual');
    assert.match(await dialog.innerText(),/2026-07-12/);
    if (process.env.RANK_PREVIEW) {
        await page.waitForTimeout(300);
        await page.screenshot({path:process.env.RANK_PREVIEW+'/node.png'});
    }
    await dialog.getByRole('button',{name:/扣费流量/}).click();
    await first.getByText(emails[1]).waitFor();
    assert.equal(requests.at(-1).sort,'billed');
    await page.keyboard.press('Escape');
    await dialog.waitFor({state:'hidden'});
    await page.getByRole('button',{name:emails[0],exact:true}).press('Enter');
    await first.getByText(nodeNames[1]).waitFor();
    assert.equal(requests.at(-1).type,'user');
    assert.equal(requests.at(-1).sort,'billed');
    if (process.env.RANK_PREVIEW) {
        await page.waitForTimeout(300);
        await page.screenshot({path:process.env.RANK_PREVIEW+'/user.png'});
    }
    await page.setViewportSize({width:390,height:812});
    const bounds = await dialog.boundingBox();
    assert.ok(bounds.x>=0 && bounds.x+bounds.width<=390);
    console.log('PASS node → user and user → node, sort switch, period, mobile width');
});
