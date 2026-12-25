const assert = require('node:assert/strict');
const admin = require('./admin-page.cjs');

const html = '<div style="background:#ffc"><h2>Windows</h2><p>Get <a href="https://example.com/app">the app</a> and <b>import</b>.</p><ul><li>One</li></ul>'
    + '<a href="clash://install-config?url={{urlEncodeSubscribeUrl}}&name={{siteName}}">Import</a></div>';
const button = `<button onclick="copy('{{subscribeUrl}}')">Copy link</button>`;
// Every kind of content that an existing article can hold, in the notation of its author.
const article = ['Title', '=====', '', '- a', '- b', '', '![Settings](https://example.com/a.png "Hint")', '', '|a|b|', '|-|-|', '|1|2|', '', '```yaml', 'url: {{subscribeUrl}}', '```', '',
    '[Import](clash://install-config?url={{urlEncodeSubscribeUrl}}&name={{siteName}})', '', '<!--access start-->', '', 'For members_only_text', '', '<!--access end-->', '', button, '', html, '', 'Last line'].join('\n');
const articles = [{id:1, title:'Old', body:article}, {id:2, title:'Html', body:[html, button, 'Red <span style="color:red">text</span>'].join('\n\n')}]
    .map(item => ({...item, category:'Start', language:'zh-CN', show:true, translate:false, updated_at:1766600000}));
const features = JSON.stringify([{feature:'Games', support:true}, {feature:'Router', support:false}]);
const plan = {id:1, name:'Starter', tags:[], show:true, sell:true, renew:true, transfer_enable:100, prices:{monthly:5}, content:features, group:{id:1, name:'Basic'}, group_id:1};
const saved = [], pictures = [];

(async () => {
    await admin((path, request, url) => {
        if (path.endsWith('/knowledge/fetch')) return url.searchParams.get('id') ? articles.find(item => item.id === Number(url.searchParams.get('id'))) : articles;
        if (path.endsWith('/plan/fetch')) return [plan];
        if (path.endsWith('/group/fetch')) return [plan.group];
        if (path.endsWith('/media/upload')) { pictures.push(request.postDataBuffer().toString('latin1')); return '/media/fixture.webp'; }
        if (path.endsWith('/knowledge/save') || path.endsWith('/plan/save')) { saved.push(request.postDataJSON()); return true; }
    }, async page => {
        const editor = page.locator('.ProseMirror');
        const open = async index => {
            await page.locator('tbody tr').nth(index).getByRole('button', {name:'编辑'}).first().click();
            await editor.or(page.getByRole('switch', {name:'包含'}).first()).first().waitFor();
        };
        // No pause before it: a change must not get lost when the click on the button follows at once.
        const save = async () => {
            const before = saved.length;
            await page.getByRole('button', {name:'提交'}).click();
            await page.getByRole('dialog').waitFor({state:'detached'});
            assert.equal(saved.length, before + 1);
            return saved.at(-1);
        };
        const mode = name => page.getByRole('button', {name, exact:true}).click();

        await page.getByRole('link', {name:'知识库管理', exact:true}).click();
        await open(0);
        await page.waitForTimeout(400);
        assert.equal((await save()).body, article);
        await open(0);
        await editor.getByText('Last line').click();
        await page.keyboard.press('End');
        await page.keyboard.type(' and more');
        assert.equal((await save()).body.trimEnd(), article + ' and more');
        console.log('PASS an article keeps the notation of its author');

        await open(1);
        await page.getByRole('button', {name:'全部转为文本'}).click();
        assert.equal((await save()).body.trimEnd(), ['## Windows', 'Get [the app](https://example.com/app) and **import**.', '* One',
            '[Import](clash://install-config?url={{urlEncodeSubscribeUrl}}\\&name={{siteName}})', button, 'Red text'].join('\n\n'));
        console.log('PASS HTML turns into text');

        await page.getByRole('button', {name:/新增|添加/}).first().click();
        await editor.waitFor();
        await page.locator('input[name=title]').fill('New');
        await page.locator('input[name=category]').fill('Start');
        await editor.click();
        await page.keyboard.type('Use ');
        const insert = page.getByRole('combobox', {name:'插入'});
        await insert.selectOption('{{subscribeUrl}}');
        await page.keyboard.press('Enter');
        await page.keyboard.type('## Pictures');
        await page.keyboard.press('Enter');
        await editor.evaluate(async element => {
            const canvas = document.createElement('canvas');
            canvas.width = 3200;
            canvas.height = 1600;
            canvas.getContext('2d').fillRect(0, 0, 3200, 1600);
            const files = new DataTransfer();
            files.items.add(new File([await new Promise(resolve => canvas.toBlob(resolve))], 'secret name.png', {type:'image/png'}));
            element.dispatchEvent(new ClipboardEvent('paste', {clipboardData:files, bubbles:true, cancelable:true}));
        });
        await editor.locator('img[src="/media/fixture.webp"]').waitFor({state:'attached'});
        assert.match(pictures[0], /Content-Type: image\/webp/);
        assert.doesNotMatch(pictures[0], /secret name/);
        await editor.locator('p').last().click();
        await page.keyboard.type('Hidden');
        await insert.selectOption('members');
        assert.equal((await save()).body.trimEnd(), ['Use {{subscribeUrl}}', '## Pictures', '![](/media/fixture.webp)', '<!--access start-->', 'Hidden', '<!--access end-->'].join('\n\n'));
        console.log('PASS writing, variables, a pasted picture and a part for members');

        await page.getByRole('link', {name:'套餐管理', exact:true}).click();
        await open(0);
        await page.getByRole('textbox', {name:'套餐内容'}).nth(1).fill('Routers');
        await page.getByRole('button', {name:'添加一项'}).click();
        await page.getByRole('textbox', {name:'套餐内容'}).nth(2).fill('Streaming');
        assert.deepEqual(JSON.parse((await save()).content), [{feature:'Games', support:true}, {feature:'Routers', support:false}, {feature:'Streaming', support:true}]);
        await open(0);
        await mode('可视化');
        await editor.getByText('Games').waitFor();
        await mode('功能列表');
        assert.deepEqual(JSON.parse((await save()).content), JSON.parse(features));
        console.log('PASS a feature list');
    });
})().catch(error => { console.error(error); process.exitCode = 1; });
