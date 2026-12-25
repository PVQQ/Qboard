function boardText(zh, en, ru = en) {
    const language = Ry.language || '';
    return language.startsWith('zh') ? zh : language.startsWith('ru') ? ru : en;
}
/** Resolves to the visual editor of resources/editor. It is large, so only the forms that use it load it. */
let boardEditorModule;
function boardLoadEditor() {
    const {base, version} = window.settings.editor;
    if (!document.getElementById('board-editor-style')) {
        const style = document.createElement('link');
        Object.assign(style, {id:'board-editor-style', rel:'stylesheet', href:base + '.css?v=' + version});
        document.head.append(style);
    }
    boardEditorModule ||= import(base + '.js?v=' + version).catch(error => { boardEditorModule = null; throw error; });
    return boardEditorModule;
}
function boardUpload(file) {
    const form = new FormData();
    form.append('file', file);
    return RL(OL() + '/media/upload', form, {headers:{'Content-Type':'multipart/form-data'}}).then(({data}) => data);
}

/** A plan can list its features as [{feature, support}]. The plan page shows them with check marks. */
function boardFeatures(text) {
    try {
        const list = JSON.parse(text);
        return Array.isArray(list) ? list.map(item => ({feature:String(item?.feature ?? ''), support:!!item?.support})) : null;
    } catch {
        return null;
    }
}
/** The same list from "- Fast" and "- ~~Slow~~", or null when there is anything else in the text. The list has no bold text or links. */
function boardListFeatures(text) {
    const lines = text.split('\n').filter(line => line.trim()), items = lines.map(line => line.match(/^[-*+] +(~~)?(.*?)\1?\s*$/));
    const plain = feature => !/[\\`*_[\]<>&]|~~|https?:/.test(feature.replace(/\\[!-/:-@[-`{-~]|\{\{\w+\}\}/g, ''));
    return items.every(item => item && plain(item[2])) ? items.map(([, missing, feature]) => ({feature:feature.replace(/\\([!-/:-@[-`{-~])/g, '$1'), support:!missing})) : null;
}
function boardFeatureLine({feature, support}) {
    const text = feature.replace(/\{\{\w+\}\}|[\\`*_[\]<>~&]/g, part => part.startsWith('{{') ? part : '\\' + part);
    return support ? '- ' + text : '- ~~' + text + '~~';
}
function BoardFeatureList({text, onChange}) {
    const el = H.createElement, box = H.useRef(null);
    const items = boardFeatures(text) || [], set = next => onChange(next.length ? JSON.stringify(next) : '');
    const change = (index, part) => set(items.map((item, at) => at === index ? {...item, ...part} : item));
    const add = () => { set([...items, {feature:'', support:true}]); setTimeout(() => [...box.current.querySelectorAll('input[type=text]')].pop()?.focus()); };
    const move = (index, by) => { const next = [...items]; next.splice(index + by, 0, ...next.splice(index, 1)); set(next); };
    const action = (label, sign, onClick, disabled) => el(Lf, {type:'button', variant:'ghost', size:'icon', className:'h-8 w-8', title:label, 'aria-label':label, onClick, disabled}, sign);
    return el('div', {ref:box, className:'space-y-2 p-4'},
        items.map((item, index) => el('div', {key:index, className:'flex items-center gap-2'},
            el('label', {className:'flex items-center gap-2 whitespace-nowrap text-xs text-muted-foreground'},
                el(oZt, {checked:item.support, onCheckedChange:support => change(index, {support})}), boardText('包含', 'Included', 'Входит')),
            el(u8e, {type:'text', className:'h-8', value:item.feature, 'aria-label':boardText('套餐内容', 'Feature', 'Возможность'),
                onChange:event => change(index, {feature:event.target.value}),
                onKeyDown:event => { if (event.key === 'Enter' && !event.nativeEvent.isComposing) { event.preventDefault(); add(); } }}),
            action(boardText('上移', 'Move up', 'Выше'), '↑', () => move(index, -1), !index),
            action(boardText('下移', 'Move down', 'Ниже'), '↓', () => move(index, 1), index === items.length - 1),
            action(boardText('删除', 'Delete', 'Удалить'), '✕', () => set(items.filter((_, at) => at !== index))))),
        el(Lf, {type:'button', variant:'outline', size:'sm', className:'h-8', onClick:add}, boardText('添加一项', 'Add a feature', 'Добавить')));
}

/** Each open editor adds a function here that hands over the last keystrokes at once. */
const boardEditors = new Set();
/**
 * Edits Markdown the way it will look, or as code.
 * variables: [[text, label]] that can be put into the text. membersOnly: offers a part for members with a subscription.
 * layout(tools, text) places the controls and the text on a page. Without it, they form a box.
 */
function BoardEditor({value, onChange, render, label, plan = false, variables = [], membersOnly = false, layout = null}) {
    const el = H.createElement, text = value || '';
    const root = H.useRef(null), code = H.useRef(null), editor = H.useRef(null), own = H.useRef(text), change = H.useRef(null);
    const usual = content => plan && boardFeatures(content) ? 'list' : 'visual';
    // A new object loads the text again.
    const [view, setView] = H.useState(() => ({mode:usual(text)}));
    const [state, setState] = H.useState({});
    change.current = next => { own.current = next; onChange(next); };
    H.useEffect(() => {
        // The form was filled or cleared. Changes made here are already in the editor.
        if (text === own.current) return;
        own.current = text;
        setView({mode:usual(text)});
    }, [text]);
    H.useEffect(() => {
        if (view.mode !== 'visual') return;
        let closed = false, made = null;
        const report = () => { if (!closed && made) setState({ready:true, html:made.hasHtml()}); };
        setState({});
        boardLoadEditor().then(({createEditor}) => !closed && createEditor(root.current, {
            value:own.current, language:Ry.language, label, render, upload:boardUpload, fail:message => gE.error(message),
            onChange:next => { if (!closed) { change.current(next); report(); } },
        })).then(result => {
            if (closed) return result && result.destroy();
            editor.current = made = result;
            boardEditors.add(made.flush);
            report();
        }).catch(error => {
            console.error(error);
            if (!closed) setView({mode:'code', failed:true});
        });
        return () => {
            closed = true;
            editor.current = null;
            if (!made) return;
            boardEditors.delete(made.flush);
            made.destroy();
        };
    }, [view]);

    function show(mode) {
        if (mode === view.mode) return;
        if (editor.current) editor.current.flush();
        const features = plan && boardFeatures(own.current);
        if (mode === 'list' && !features && own.current) change.current(JSON.stringify(boardListFeatures(own.current)));
        if (mode === 'visual' && features) change.current(features.filter(item => item.feature.trim()).map(boardFeatureLine).join('\n'));
        setView({mode});
    }
    function insert(name) {
        if (editor.current) return name === 'members' ? editor.current.insertMembersOnly() : editor.current.insertText(name);
        const {selectionStart:from, selectionEnd:to} = code.current, chosen = own.current.slice(from, to);
        const piece = name === 'members' ? '\n<!--access start-->\n\n' + chosen + '\n\n<!--access end-->\n' : name;
        change.current(own.current.slice(0, from) + piece + own.current.slice(to));
        setTimeout(() => { code.current.focus(); code.current.setSelectionRange(from + piece.length, from + piece.length); });
    }

    const modes = [['visual', boardText('可视化', 'Visual', 'Визуально')],
        plan && ['list', boardText('功能列表', 'Feature list', 'Список'), !boardFeatures(text) && !boardListFeatures(text)],
        ['code', boardText('代码', 'Code', 'Код')]].filter(Boolean);
    const tools = el(H.Fragment, null,
        el('div', {className:'flex gap-1', role:'group', 'aria-label':label}, modes.map(([mode, name, disabled]) =>
            el(Lf, {key:mode, type:'button', size:'sm', className:'h-8 px-3 text-xs', variant:mode === view.mode ? 'secondary' : 'ghost', 'aria-pressed':mode === view.mode, disabled:!!disabled,
                title:disabled ? boardText('仅适用于纯列表内容', 'Only for a text that is a plain list', 'Только для простого списка') : undefined, onClick:() => show(mode)}, name))),
        view.mode !== 'list' && (membersOnly || variables.length > 0) && el('select', {
            className:'h-8 rounded-md border border-input bg-background px-2 text-xs', style:{width:'9rem'}, value:'', disabled:view.mode === 'visual' && !state.ready,
            'aria-label':boardText('插入', 'Insert', 'Вставить'), onChange:event => insert(event.target.value)},
            el('option', {value:'', disabled:true}, boardText('插入…', 'Insert…', 'Вставить…')),
            membersOnly && el('option', {value:'members'}, boardText('仅有效订阅用户可见的内容', 'Part for members with a subscription', 'Часть для пользователей с подпиской')),
            variables.map(([name, title]) => el('option', {key:name, value:name}, title))));
    const content = el(H.Fragment, null,
        state.html && view.mode === 'visual' && el('div', {className:'flex flex-wrap items-center justify-between gap-2 border-b bg-muted/20 px-3 py-1.5 text-xs text-muted-foreground'},
            boardText('部分内容是 HTML。转为文本后即可直接编辑，文字、链接、图片和表格会保留，颜色和布局会丢失。',
                'Some of this is HTML. As text it is easier to edit. Text, links, pictures and tables stay. Colors and layout are lost.',
                'Часть статьи — HTML. Текст править проще: ссылки, картинки и таблицы останутся, цвета и вёрстка пропадут.'),
            el(Lf, {type:'button', variant:'outline', size:'sm', className:'h-7 text-xs', onClick:() => editor.current.makeEditable()}, boardText('全部转为文本', 'Turn all of it into text', 'Превратить всё в текст'))),
        view.failed && el('p', {className:'border-b px-3 py-1.5 text-xs text-muted-foreground'},
            boardText('可视化编辑器未能加载，请刷新页面后重试。', 'The visual editor did not load. Reload the page to try again.', 'Визуальный редактор не загрузился. Обновите страницу.')),
        view.mode === 'visual' ? el('div', {key:'visual', style:layout ? undefined : {minHeight:'20rem'}},
            !state.ready && el('p', {className:'p-4 text-muted-foreground'}, boardText('正在加载编辑器…', 'Loading the editor…', 'Редактор загружается…')), el('div', {ref:root}))
            : view.mode === 'list' ? el(BoardFeatureList, {key:'list', text, onChange:next => change.current(next)})
            : el('textarea', {key:'code', ref:code, value:text, spellCheck:false, 'aria-label':label, onChange:event => change.current(event.target.value),
                className:layout ? 'board-edit-code' : 'w-full bg-transparent p-4 font-mono text-xs outline-none', style:layout ? undefined : {display:'block', height:'20rem', resize:'vertical'}}));
    const font = {fontFamily:'ui-sans-serif, system-ui, sans-serif'};
    if (layout) return layout(tools, el('div', {className:'text-sm', style:font}, content));
    // "clip" keeps the round corners, and the buttons still stay in view on a long text.
    return el('div', {className:'rounded-md border border-input text-sm focus-within:ring-1 focus-within:ring-ring', style:{...font, overflow:'clip'}},
        el('div', {className:'flex flex-wrap items-center justify-between gap-2 border-b bg-muted/20 p-2'}, tools), content);
}

/** What App\Http\Controllers\V1\User\KnowledgeController fills in for each member. */
function BoardArticleVariables() {
    return [
        ['{{siteName}}', boardText('站点名称', 'Site name', 'Название сайта')],
        ['{{subscribeUrl}}', boardText('订阅链接', 'Subscription link', 'Ссылка подписки')],
        ['{{urlEncodeSubscribeUrl}}', boardText('订阅链接（URL 编码，用于一键导入）', 'Subscription link, URL encoded for import links', 'Ссылка подписки, URL-кодирование для импорта')],
        ['{{safeBase64SubscribeUrl}}', boardText('订阅链接（Base64 编码）', 'Subscription link in Base64', 'Ссылка подписки в Base64')],
    ];
}
/** What App\Http\Resources\PlanResource fills in. */
function BoardPlanVariables() {
    return [
        ['{{transfer}}', boardText('流量（GB）', 'Data in GB', 'Трафик в ГБ')],
        ['{{speed}}', boardText('限速', 'Speed limit', 'Скорость')],
        ['{{devices}}', boardText('设备数', 'Devices', 'Устройства')],
        ['{{reset_method}}', boardText('流量重置方式', 'How often data resets', 'Как часто обнуляется трафик')],
    ];
}
