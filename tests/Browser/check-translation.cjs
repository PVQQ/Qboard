const assert = require('node:assert/strict');
const admin = require('./admin-page.cjs');

const article = {id:5, title:'First steps', category:'Start', language:'en-US', body:'Hello', show:true, translate:true, updated_at:1766600000};
const languages = ['zh-CN', 'zh-TW', 'en-US', 'ja-JP', 'ko-KR', 'vi-VN', 'fa-IR', 'ru-RU'];
const settings = {provider:null, has_key:false, endpoint:null, model:null, languages, every_language:languages, problem:null, waiting:0, separate:{'en-US':3, 'zh-CN':2}};
const styled = '<div>\n<p>글</p>\n<p style="color:red">색 <input value="{{subscribeUrl}}"></p>\n<p align="center">가운데</p>\n</div>';
const pages = {};
const sent = [];

(async () => {
    await admin((path, request, url) => {
        const type = url.searchParams.get('type');
        if (request.method() === 'POST' && /\/(translation|page|knowledge)\//.test(path)) {
            const data = request.postDataJSON();
            sent.push([path.split('/admin/').pop().replace(/^.*?(translation|page|knowledge)/, '$1'), data]);
            if (path.endsWith('/translation/settings')) Object.assign(settings, {provider:data.provider, languages:data.languages, has_key:true});
            if (path.endsWith('/page/save')) pages[data.slug] = data;
            return true;
        }
        if (path.endsWith('/knowledge/fetch')) return url.searchParams.get('id') ? article : [article];
        if (path.endsWith('/translation/settings')) return settings;
        if (path.endsWith('/page/fetch')) return {pages, terms_address:null};
        if (path.endsWith('/translation/fetch')) return !settings.provider ? [] : type === 'category'
            ? [{language:'zh-CN', title:'开始', body:null, edited:false, current:true, failed:0}]
            : [{language:'zh-CN', title:'第一步', body:'<div>\n<p>你好 <a href="/a">链接</a></p>\n<pre><code>x\n</code></pre>\n</div>', edited:false, current:true, failed:2, shown:true},
                {language:'ko-KR', title:'제목', body:styled, edited:false, current:true, failed:0, shown:true},
                {language:'ja-JP', title:'最初', body:'こんにちは', edited:true, current:false, failed:0, shown:false}];
    }, async page => {
        const dialog = page.getByRole('dialog').last();
        const button = name => dialog.getByRole('button', {name, exact:true});
        const last = async name => {
            await button(name).click();
            await page.waitForTimeout(300);
            return sent.at(-1);
        };
        await page.getByRole('link', {name:'知识库管理', exact:true}).click();

        await page.getByRole('button', {name:'自动翻译'}).click();
        await button('改为一篇').waitFor();
        assert.deepEqual(await last('改为一篇'), ['translation/merge', {language:'zh-CN'}]);
        await page.getByRole('button', {name:'自动翻译'}).click();
        await dialog.getByLabel('翻译服务').selectOption('deepl');
        await dialog.getByLabel('API 密钥').fill('secret');
        await dialog.getByLabel('Русский').uncheck();
        assert.deepEqual(await last('测试并保存'), ['translation/settings', {provider:'deepl', key:'secret', endpoint:null, model:null, languages:languages.slice(0, -1)}]);
        console.log('PASS translation settings');

        await page.locator('tbody tr').first().getByRole('button', {name:'编辑'}).first().click();
        const row = name => dialog.locator('li').filter({hasText:name});
        await row('简体中文').getByText('自动翻译，有 2 段保留原文').waitFor();
        await row('日本語').getByText('已人工修改，之后原文有变动').waitFor();
        await row('简体中文').getByRole('button', {name:'查看并修改'}).click();
        await dialog.getByLabel('分类（对该分类的所有文章生效）').fill('入门');
        await dialog.locator('.ProseMirror').getByText('你好').click();
        await page.keyboard.press('End');
        await page.keyboard.type('。');
        await last('保存译文');
        assert.deepEqual(sent.slice(-2), [
            ['translation/save', {type:'category', item:'5', language:'zh-CN', title:'入门'}],
            // The HTML of the service became Markdown.
            ['translation/save', {type:'article', item:'5', language:'zh-CN', title:'第一步', body:'你好 [链接](/a)。\n\n```\nx\n```\n'}],
        ]);
        // A new title alone leaves the text as the service gave it, and what has a look of its own is still HTML.
        await row('한국어').getByRole('button', {name:'查看并修改'}).click();
        await dialog.locator('.be-html').getByText('색').waitFor();
        await dialog.locator('.ProseMirror > p').getByText('글').waitFor();
        await dialog.getByLabel('标题').fill('새 제목');
        await last('保存译文');
        assert.deepEqual(sent.at(-1), ['translation/save', {type:'article', item:'5', language:'ko-KR', title:'새 제목', body:styled}]);
        // A correction must not count as unchanged after a look at the code.
        await row('한국어').getByRole('button', {name:'查看并修改'}).click();
        await dialog.locator('.ProseMirror > p').getByText('글').click();
        await page.keyboard.type('X');
        await button('代码').click();
        await button('可视化').click();
        await dialog.locator('.be-html').getByText('색').waitFor();
        await last('保存译文');
        assert.match(sent.at(-1)[1].body, /^(X글|글X)\n\n<p style="color:red">색 <input value="\{\{subscribeUrl\}\}"><\/p>\n\n<p align="center">가운데<\/p>$/m);
        // Saving an outdated edit again without a change confirms it.
        await row('日本語').getByText('用户目前看到的是原文').waitFor();
        await row('日本語').getByRole('button', {name:'查看并修改'}).click();
        await last('保存译文');
        assert.equal(sent.at(-1)[1].language, 'ja-JP');
        await button('提交').click();
        await page.waitForTimeout(300);
        assert.equal(sent.at(-1)[1].translate, true);
        console.log('PASS translations of an article');

        await page.getByRole('link', {name:'条款与政策', exact:true}).click();
        await page.getByRole('button', {name:'编写'}).first().click();
        await dialog.locator('.ProseMirror').click();
        await page.keyboard.type('# Rules');
        await dialog.getByLabel('公开发布').click();
        assert.deepEqual(await last('发布'), ['page/save', {slug:'terms', title:'服务条款', body:'# Rules\n', language:'zh-CN', translate:true, show:true}]);
        await page.getByRole('link', {name:'https://panel.example.test/terms'}).waitFor();
        console.log('PASS terms');
    });
})().catch(error => { console.error(error); process.exitCode = 1; });
