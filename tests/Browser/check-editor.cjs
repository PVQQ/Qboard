const assert = require('node:assert/strict');
const admin = require('./admin-page.cjs');

const html = '<div style="background:#ffc"><h2>Windows</h2><p>Get <a href="https://example.com/app">the app</a> and <b>import</b>.</p><ul><li>One</li></ul>'
    + '<a href="clash://install-config?url={{urlEncodeSubscribeUrl}}&name={{siteName}}">Import</a></div>';
const button = `<button onclick="copy('{{subscribeUrl}}')">Copy link</button>`;
const hours = '<table><tbody><tr><td>Mon<br>Tue</td><td>9-17</td></tr></tbody></table>';
// Every kind of content that an existing article can hold, in the notation of its author.
const article = ['Title', '=====', '', '- a', '- b', '', '![Settings](https://example.com/a.png "Hint")', '', '|a|b|', '|-|-|', '|1|2|', '', '```yaml', 'url: {{subscribeUrl}}', '```', '',
    '[Import](clash://install-config?url={{urlEncodeSubscribeUrl}}&name={{siteName}})', '', '<!--access start-->', '', 'For members_only_text', '', '<!--access end-->', '', button, '', html, '', 'Last line'].join('\n');
const articles = [{id:1, title:'Old', body:article}, {id:2, title:'Html', body:[html, button, 'Red <span style="color:red">text</span>'].join('\n\n')},
    {id:3, title:'Table', body:'<table><tr><td>Port</td><td>1080</td></tr><tr><td>Mode</td><td>Rule</td></tr></table>\n<input value="x">\n<pre onclick="copy()">a\n&#10;b</pre>'},
    {id:4, title:'Tilde', body:'每天 5~10 GB，每月 100~200 GB'},
    {id:5, title:'More tables', body:`<table><tr><th>A</th><th align="right">B</th></tr><tr><td>1</td><td align="right">2</td></tr></table>\n${hours}\n<p><s>Windows</s> {{subscribeUrl}}</p>`}]
    .map(item => ({...item, category:'Start', language:'zh-CN', show:true, all_languages:false, updated_at:1766600000}));
const features = JSON.stringify([{feature:'Games', support:true}, {feature:'Router', support:false}]);
const plan = {id:1, name:'Starter', tags:['Popular'], show:true, sell:true, renew:true, transfer_enable:100, prices:{monthly:5}, content:features, group:{id:1, name:'Basic'}, group_id:1};
const saved = [], pictures = [];
// How long the server takes to save.
let delay = 0;

(async () => {
    await admin(async (path, request, url) => {
        if (path.endsWith('/knowledge/fetch')) return url.searchParams.get('id') ? articles.find(item => item.id === Number(url.searchParams.get('id'))) : articles;
        if (path.endsWith('/plan/fetch')) return [plan];
        if (path.endsWith('/group/fetch')) return [plan.group];
        if (path.endsWith('/media/upload')) { pictures.push(request.postDataBuffer().toString('latin1')); return '/media/fixture.webp'; }
        if (path.endsWith('/knowledge/save') || path.endsWith('/plan/save')) {
            const item = request.postDataJSON();
            saved.push(item);
            await new Promise(resolve => setTimeout(resolve, delay));
            if (item.id) return true;
            articles.push({...item, id:articles.length + 1, updated_at:1766600000});
            return articles.length;
        }
    }, async page => {
        const editor = page.locator('.ProseMirror');
        const bar = page.locator('.board-edit-bar'), back = () => bar.getByRole('button').first().click();
        const open = async index => {
            await page.locator('tbody tr').nth(index).getByRole('button', {name:'编辑'}).first().click();
            await page.waitForURL(/\/edit\/\d+$/);
            await editor.or(page.getByRole('switch', {name:'包含'}).first()).first().waitFor();
        };
        // No pause before it: a change must not get lost when the click on the button follows at once.
        const send = async () => {
            const before = saved.length;
            await bar.getByRole('button', {name:'保存'}).click();
            await bar.getByRole('status').getByText('已保存').waitFor();
            assert.equal(saved.length, before + 1);
            return saved.at(-1);
        };
        const save = async () => {
            const sent = await send();
            await back();
            await page.locator('tbody tr').first().waitFor();
            return sent;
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
        await open(2);
        await page.getByRole('button', {name:'全部转为文本'}).click();
        assert.equal((await save()).body.trimEnd(), ['| Port | 1080 |', '| :--- | :--- |', '| Mode | Rule |', '', '<input value="x">', '', '<pre onclick="copy()">a', '&#10;b</pre>'].join('\n'));
        console.log('PASS HTML turns into text');
        await open(4);
        await page.getByRole('button', {name:'全部转为文本'}).click();
        await editor.locator('.be-html table').first().waitFor();
        assert.equal((await save()).body.trimEnd(), ['| A  |  B |', '| :- | -: |', '| 1  |  2 |', '', hours, '', '~~Windows~~ {{subscribeUrl}}'].join('\n'));
        await open(3);
        await editor.getByText('每天').click();
        await page.keyboard.press('End');
        await page.keyboard.type('。');
        // Markdown shows "\\~" as "~".
        assert.equal((await save()).body.trimEnd(), '每天 5\\~10 GB，每月 100\\~200 GB。');
        console.log('PASS one tilde is only a tilde');

        await page.getByRole('button', {name:/新增|添加/}).first().click();
        await editor.waitFor();
        await page.getByRole('textbox', {name:'标题'}).fill('New');
        await page.getByRole('combobox', {name:'分类'}).fill('Start');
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

        await page.getByRole('button', {name:/新增|添加/}).first().click();
        await page.getByRole('textbox', {name:'标题'}).fill('Another');
        await page.getByRole('combobox', {name:'分类'}).fill('Start');
        await editor.click();
        await page.keyboard.type('One');
        for (let hasty = 0; hasty < 4; hasty++) await page.keyboard.press('Control+s');
        // The same page goes on with the new article.
        await page.waitForURL(/knowledge\/edit\/7$/);
        await page.waitForTimeout(300);
        assert.deepEqual(saved.filter(item => item.title === 'Another' && !item.id), [{id:null, title:'Another', category:'Start', body:'One\n', language:'zh-CN', all_languages:true, show:false}]);
        await page.keyboard.type(' two');
        await bar.getByText('未保存').waitFor();
        const questions = [];
        page.once('dialog', dialog => { questions.push(dialog.type()); dialog.dismiss(); });
        await back();
        await page.keyboard.press('Control+s');
        await bar.getByText('已保存').waitFor();
        assert.deepEqual([saved.at(-1).id, saved.at(-1).body.trim(), questions], ['7', 'One two', ['confirm']]);
        await page.goBack();
        await page.locator('tbody tr').filter({hasText:'Another'}).waitFor();
        console.log('PASS a page of its own, which asks before a change gets lost');

        // The code of a block counts as soon as it is typed.
        await open(1);
        await editor.getByRole('button', {name:'编辑代码'}).first().click();
        await editor.locator('textarea').fill('<p>New code</p>');
        await bar.getByText('未保存').waitFor();
        await editor.locator('textarea').press('End');
        await page.keyboard.type('!');
        assert.match((await save()).body, /^<p>New code<\/p>!/);
        await open(1);
        await editor.getByRole('button', {name:'编辑代码'}).first().click();
        await editor.locator('textarea').fill('Typed');
        await editor.locator('textarea').fill('');
        await editor.getByRole('button', {name:'取消'}).click();
        assert.equal((await save()).body.trimEnd(), articles[1].body);

        // The sign-in expires, or someone types another address.
        await open(0);
        await page.getByRole('textbox', {name:'标题'}).fill('Unsaved title');
        await page.evaluate(() => { location.hash = '#/config/notice'; });
        await page.getByRole('heading', {name:'公告管理'}).waitFor();
        articles[0].body = 'By a colleague';
        await page.evaluate(() => { location.hash = '#/config/knowledge/edit/1'; });
        await bar.getByText('未保存').waitFor();
        await editor.getByText('By a colleague').waitFor();
        assert.equal(await page.getByRole('textbox', {name:'标题'}).inputValue(), 'Unsaved title');
        page.once('dialog', dialog => dialog.accept());
        await back();
        await open(0);
        assert.equal(await page.getByRole('textbox', {name:'标题'}).inputValue(), 'Old');
        await back();

        // The answer to the first save comes after the page was left.
        delay = 700;
        await page.getByRole('button', {name:/新增|添加/}).first().click();
        await page.getByRole('textbox', {name:'标题'}).fill('Late');
        await page.getByRole('combobox', {name:'分类'}).fill('Start');
        await editor.click();
        await page.keyboard.type('Late');
        await bar.getByRole('button', {name:'保存'}).click();
        page.once('dialog', dialog => dialog.accept());
        await back();
        await page.getByRole('button', {name:/新增|添加/}).first().click();
        await page.getByRole('textbox', {name:'标题'}).fill('Next');
        await page.waitForTimeout(1000);
        assert.deepEqual([page.url().split('#')[1], await page.getByRole('textbox', {name:'标题'}).inputValue()], ['/config/knowledge/edit/new', 'Next']);
        // The sign-in expires right after another save. The article exists by then, so it does not come back as a new one.
        await page.getByRole('combobox', {name:'分类'}).fill('Start');
        await editor.click();
        await page.keyboard.type('Next');
        await page.keyboard.press('Control+s');
        await page.waitForTimeout(100);
        await page.evaluate(() => { location.hash = '#/config/knowledge'; });
        await page.waitForTimeout(1000);
        await page.getByRole('button', {name:/新增|添加/}).first().click();
        await editor.waitFor();
        assert.equal(await page.getByRole('textbox', {name:'标题'}).inputValue(), '');
        await back();
        await page.locator('tbody tr').filter({hasText:'Next'}).waitFor();
        delay = 0;

        // The list looks as before on the way back.
        for (let id = articles.length + 1; id < 26; id++) articles.push({...articles[3], id, title:'Copy ' + id});
        await page.reload();
        await page.getByPlaceholder('搜索知识').fill('Copy');
        await page.getByRole('button', {name:'下一页'}).click();
        const titles = () => page.locator('tbody tr').allInnerTexts();
        const before = await titles();
        assert.ok(before.length > 1 && before.length < 10);
        await open(1);
        await page.getByRole('textbox', {name:'标题'}).press('End');
        await page.keyboard.type(' ');
        await save();
        await page.locator('tbody tr').nth(before.length - 1).waitFor();
        await page.waitForTimeout(200);
        assert.deepEqual(await titles(), before);
        console.log('PASS open code, an expired sign-in, a late answer and the way back to the list');

        await page.getByRole('link', {name:'套餐管理', exact:true}).click();
        await open(0);
        // Enter in a field used to remove the first tag.
        await page.locator('input[name=name]').press('Enter');
        delay = 500;
        await page.locator('input[name=name]').fill('Starter 2');
        await page.keyboard.press('Control+s');
        await page.waitForTimeout(150);
        await page.keyboard.type(' plus');
        await page.waitForTimeout(700);
        delay = 0;
        // What was typed while the plan was being saved is still there, and not saved.
        assert.deepEqual([saved.at(-1).name, saved.at(-1).tags, await page.locator('input[name=name]').inputValue()], ['Starter 2', ['Popular'], 'Starter 2 plus']);
        await bar.getByText('未保存').waitFor();
        const monthly = page.locator('input[name="prices.monthly"]');
        await monthly.fill('7');
        await page.evaluate(() => { location.hash = '#/config/notice'; });
        await page.getByRole('heading', {name:'公告管理'}).waitFor();
        await page.evaluate(() => { location.hash = '#/finance/plan/edit/1'; });
        await bar.getByText('未保存').waitFor();
        assert.equal(await monthly.inputValue(), '7');
        const sent = await save();
        assert.deepEqual([sent.name, sent.prices], ['Starter 2 plus', {monthly:'7'}]);
        console.log('PASS a plan that is changed while it is saved');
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
        await open(0);
        for (const name of ['删除', '删除']) await page.getByRole('button', {name, exact:true}).first().click();
        assert.equal((await save()).content || '', '');
        await open(0);
        await mode('代码');
        await page.getByRole('textbox', {name:/套餐/}).last().fill('- **Fast** nodes');
        assert.equal(await page.getByRole('button', {name:'功能列表'}).isDisabled(), true);
        await page.getByRole('textbox', {name:/套餐/}).last().fill('- 5 \\* 3\n- {{reset_method}}, 5~10 GB');
        await mode('功能列表');
        await mode('可视化');
        await editor.getByText('5 * 3').click();
        await page.keyboard.press('End');
        await page.keyboard.type(' x {{reset_method}}');
        await mode('代码');
        assert.match(await page.getByRole('textbox', {name:/套餐/}).last().inputValue(), /5 \\\* 3 x \{\{reset_method\}\}\n/);
        await page.getByRole('textbox', {name:/套餐/}).last().fill('- 5 \\* 3\n- {{reset_method}}, 5~10 GB\n- ~~\\~100 Mbps~~');
        await mode('功能列表');
        await mode('可视化');
        await editor.getByText('~100 Mbps').waitFor();
        await mode('功能列表');
        assert.deepEqual(JSON.parse((await save()).content), [{feature:'5 * 3', support:true}, {feature:'{{reset_method}}, 5~10 GB', support:true}, {feature:'~100 Mbps', support:false}]);
        console.log('PASS a feature list');
    });
})().catch(error => { console.error(error); process.exitCode = 1; });
