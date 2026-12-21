const assert = require('node:assert/strict');
const admin = require('./admin-page.cjs');
const queries = [];
process.env.TRAFFIC_TIMEZONE = 'America/New_York';
admin((path,req,url) => {
    if(path.endsWith('/stat/getTrafficRank')) queries.push(Object.fromEntries(url.searchParams));
}, async page => {
    await page.getByText('America/New_York',{exact:true}).first().waitFor();
    await page.waitForLoadState('networkidle');
    for (const type of ['node','user']) {
        assert.deepEqual(queries.find(q=>q.type===type),{type,period:'today'});
    }
    await page.getByText('今天',{exact:true}).first().click();
    const next = page.waitForRequest(r=>r.url().includes('period=last7days'));
    await page.getByRole('option',{name:/7/}).first().click();
    assert.equal(new URL((await next).url()).searchParams.get('type'),'node');
    console.log('PASS traffic calendar across time zones');
}, {timezoneId:'Asia/Tokyo'});
