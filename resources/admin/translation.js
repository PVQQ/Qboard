const boardLanguages = {'zh-CN':'简体中文', 'zh-TW':'繁體中文', 'en-US':'English', 'ja-JP':'日本語', 'ko-KR':'한국어', 'vi-VN':'Tiếng Việt', 'fa-IR':'فارسی', 'ru-RU':'Русский'};
function boardOwnLanguage() {
    return boardLanguages[Ry.language] ? Ry.language : 'zh-CN';
}
const boardTranslation = {
    settings: () => IL(OL() + '/translation/settings').then(({data}) => data),
    saveSettings: values => RL(OL() + '/translation/settings', values),
    fetch: (type, item) => IL(OL() + '/translation/fetch', {params:{type, item}}).then(({data}) => data),
    save: values => RL(OL() + '/translation/save', values),
    renew: values => RL(OL() + '/translation/renew', values),
    merge: language => RL(OL() + '/translation/merge', {language}),
};
function BoardDialog({open, onOpenChange, trigger, title, text, children, footer, wide = false}) {
    const el = H.createElement;
    return el(htt, {open, onOpenChange}, trigger && el(gtt, {asChild:true}, trigger),
        el(ptt, {className:(wide ? 'max-w-4xl' : 'max-w-lg') + ' gap-0 overflow-hidden p-0 sm:rounded-2xl'},
            el(mtt, {className:'border-b bg-muted/20 px-6 pb-4 pt-6'}, el(_tt, {className:'text-lg'}, title), el(vtt, {className:'text-xs'}, text)),
            el('div', {className:'max-h-[70vh] space-y-4 overflow-y-auto px-6 py-4 text-sm'}, children),
            el(ftt, {className:'border-t bg-muted/20 px-6 py-4'}, footer)));
}
function BoardField({label, hint, children, row = false}) {
    const el = H.createElement, id = H.useId();
    return el('div', {className:row ? 'flex items-center justify-between gap-4' : 'space-y-2'},
        el('div', null, el('label', {htmlFor:id, className:'text-sm font-medium'}, label), row && hint && el('p', {className:'text-xs text-muted-foreground'}, hint)),
        H.cloneElement(children, {id}), !row && hint && el('p', {className:'text-xs text-muted-foreground'}, hint));
}
function BoardSelect({id, value, onChange, options}) {
    const el = H.createElement;
    return el('select', {id, value, onChange:event => onChange(event.target.value), className:'h-9 w-full rounded-md border border-input bg-background px-3 text-sm'},
        options.map(([key, name]) => el('option', {key, value:key}, name)));
}
/** Runs an action once at a time. The API client shows errors itself. */
function useBoardAction(action) {
    const [busy, setBusy] = H.useState(false);
    return [busy, (...values) => {
        if (busy) return;
        setBusy(true);
        return Promise.resolve(action(...values)).catch(() => null).finally(() => setBusy(false));
    }];
}

function BoardTranslationSettings({onSaved = () => {}, label}) {
    const el = H.createElement;
    const [open, setOpen] = H.useState(false), [form, setForm] = H.useState(null);
    const set = part => setForm(last => ({...last, ...part}));
    H.useEffect(() => {
        if (!open) return setForm(null);
        boardTranslation.settings().then(data => setForm({...data, saved:data.provider, address:data.endpoint || '', provider:data.provider || '', endpoint:data.endpoint || '', model:data.model || '', key:''}), () => setOpen(false));
    }, [open]);
    const [busy, save] = useBoardAction(async () => {
        const {provider, key, endpoint, model, languages} = form, own = provider === 'openai';
        await boardTranslation.saveSettings({provider:provider || null, key:key.trim() || null, endpoint:own && endpoint.trim() || null, model:own ? model.trim() : null, languages});
        gE.success(provider ? boardText('翻译服务可用，已开始翻译。', 'The service works. Translation has started.', 'Сервис работает. Перевод начался.') : boardText('自动翻译已关闭。', 'Automatic translation is off.', 'Автоперевод выключен.'));
        setOpen(false);
        onSaved();
    });
    const title = boardText('自动翻译', 'Automatic translation', 'Автоперевод');
    return el(BoardDialog, {open, onOpenChange:setOpen, title,
        text:boardText('文章和条款只需写一次，保存时自动翻译成其他语言。', 'Write articles and terms once. They are translated when you save them.', 'Пишите статьи и условия один раз. Перевод делается при сохранении.'),
        trigger:el(Lf, {type:'button', variant:'outline', size:'sm', className:label ? 'h-7 text-xs' : 'h-8'}, label || title),
        footer:el('div', {className:'flex w-full justify-end gap-3'},
            el(Lf, {type:'button', variant:'ghost', className:'h-8', onClick:() => setOpen(false)}, boardText('取消', 'Cancel', 'Отмена')),
            el(Lf, {type:'button', className:'h-8', disabled:busy || !form, onClick:save},
                busy ? boardText('正在测试…', 'Testing…', 'Проверка…') : form?.provider ? boardText('测试并保存', 'Test and save', 'Проверить и сохранить') : boardText('保存', 'Save', 'Сохранить'))),
    }, !form ? el('p', {className:'text-muted-foreground'}, boardText('加载中…', 'Loading…', 'Загрузка…')) : [
        form.problem && el('p', {key:'problem', className:'rounded-md border border-destructive p-3'}, form.problem),
        form.waiting > 0 && !form.problem && el('p', {key:'waiting', className:'text-muted-foreground'}, boardText(`还有 ${form.waiting} 项译文等待处理。`, `${form.waiting} translations are waiting.`, `Переводов в очереди: ${form.waiting}.`)),
        el(BoardField, {key:'provider', label:boardText('翻译服务', 'Service', 'Сервис'), hint:form.provider && boardText('文章内容会发送给该服务，费用由服务商向你收取。', 'It receives your articles, and bills you for the translated text.', 'Он получает тексты статей и выставляет вам счёт за перевод.')},
            el(BoardSelect, {value:form.provider, onChange:provider => set({provider, key:''}), options:[
                ['', boardText('不使用自动翻译', 'No automatic translation', 'Без автоперевода')], ['deepl', 'DeepL'], ['google', 'Google Cloud Translation'],
                ['openai', boardText('兼容 OpenAI 接口的 AI 模型', 'AI model with an OpenAI-compatible API', 'ИИ-модель с API, совместимым с OpenAI')]]})),
        form.provider === 'openai' && el(BoardField, {key:'endpoint', label:boardText('接口地址', 'API address', 'Адрес API'), hint:boardText('留空则使用 https://api.openai.com/v1', 'Empty means https://api.openai.com/v1', 'Пусто — https://api.openai.com/v1')},
            el(u8e, {value:form.endpoint, placeholder:'https://api.openai.com/v1', onChange:event => set({endpoint:event.target.value})})),
        form.provider === 'openai' && el(BoardField, {key:'model', label:boardText('模型名称', 'Model', 'Модель')},
            el(u8e, {value:form.model, onChange:event => set({model:event.target.value})})),
        form.provider && el(BoardField, {key:'key', label:boardText('API 密钥', 'API key', 'Ключ API'), hint:form.has_key && form.provider === form.saved && form.endpoint.trim().replace(/\/+$/, '') === form.address && boardText('已保存。留空则继续使用原密钥。', 'A key is saved. Leave this empty to keep it.', 'Ключ сохранён. Оставьте поле пустым, чтобы не менять его.')},
            el(u8e, {type:'password', autoComplete:'new-password', value:form.key, onChange:event => set({key:event.target.value})})),
        form.provider && el('fieldset', {key:'languages', className:'space-y-2'},
            el('legend', {className:'text-sm font-medium'}, boardText('翻译为', 'Translate into', 'Переводить на')),
            el('div', {className:'grid grid-cols-2 gap-2'}, form.every_language.map(code => el('label', {key:code, className:'flex items-center gap-2'},
                el('input', {type:'checkbox', checked:form.languages.includes(code),
                    onChange:event => set({languages:form.every_language.filter(item => item === code ? event.target.checked : form.languages.includes(item))})}), boardLanguages[code])))),
        Object.keys(form.separate).length > 1 && el(BoardMerge, {key:'merge', separate:form.separate, onMerged:() => { setOpen(false); onSaved(); }}),
    ]);
}
/** For a site that has written each article once for each language. */
function BoardMerge({separate, onMerged}) {
    const el = H.createElement, most = Object.keys(separate).sort((a, b) => separate[b] - separate[a]);
    const [language, setLanguage] = H.useState(separate[boardOwnLanguage()] ? boardOwnLanguage() : most[0]);
    const [busy, merge] = useBoardAction(async () => {
        await boardTranslation.merge(language);
        gE.success(boardText('已改为每篇文章只保留一份。', 'There is now one article for all languages.', 'Теперь одна статья для всех языков.'));
        onMerged();
    });
    return el('fieldset', {className:'space-y-2 rounded-md border p-3'},
        el('legend', {className:'px-1 text-sm font-medium'}, boardText('每种语言各有一篇文章', 'You have separate articles for each language', 'Статьи написаны отдельно для каждого языка')),
        el('p', {className:'text-xs text-muted-foreground'}, boardText('选择要保留的语言。该语言的文章将向所有人显示并自动翻译，其他语言的文章会被隐藏，但不会删除。',
            'Choose the language to keep. Its articles are then shown to everyone and translated. The others are hidden, not deleted.',
            'Выберите основной язык. Его статьи увидят все, с переводом. Остальные будут скрыты, но не удалены.')),
        el('div', {className:'flex gap-2'},
            el(BoardSelect, {value:language, onChange:setLanguage, options:most.map(code => [code, `${boardLanguages[code] || code} (${separate[code]})`])}),
            el(Lf, {type:'button', variant:'outline', className:'h-9', disabled:busy, onClick:merge}, boardText('改为一篇', 'Keep one article', 'Оставить одну'))));
}

/** Lists the translations of a saved article or page. */
function BoardTranslations({type, item, variables, membersOnly}) {
    const el = H.createElement;
    const [rows, setRows] = H.useState(null), [settings, setSettings] = H.useState(null), [editing, setEditing] = H.useState(null);
    const load = () => Promise.all([boardTranslation.fetch(type, item), boardTranslation.settings()])
        .then(([found, state]) => { setRows(found); setSettings(state); }).catch(() => {});
    H.useEffect(() => { load(); }, [type, item]);
    const waiting = settings?.provider && !settings.problem && rows?.some(row => !row.edited && !row.current);
    H.useEffect(() => {
        if (!waiting) return;
        const timer = setInterval(load, 5000);
        return () => clearInterval(timer);
    }, [waiting]);
    const [busy, renew] = useBoardAction(language => boardTranslation.renew({type, item, language}).then(load));
    if (!rows || !settings) return null;
    const state = row => row.edited ? (row.current ? boardText('已人工修改', 'Edited by you', 'Исправлен вами')
            : boardText('已人工修改，之后原文有变动', 'Edited by you. The original has changed since', 'Исправлен вами. Оригинал с тех пор изменился'))
        : !row.current ? (waiting ? boardText('正在翻译…', 'Being translated…', 'Переводится…') : boardText('等待翻译', 'Waiting', 'Ожидает'))
        : row.failed ? boardText(`自动翻译，有 ${row.failed} 段保留原文`, `Automatic. Parts left in the original: ${row.failed}`, `Автоматический. Частей без перевода: ${row.failed}`)
        : boardText('自动翻译', 'Automatic', 'Автоматический');
    return el('section', {className:'space-y-2'},
        el('div', {className:'flex flex-wrap items-center justify-between gap-2'}, el('h3', {className:'text-sm font-medium'}, boardText('译文', 'Translations', 'Переводы')), el(BoardTranslationSettings, {onSaved:load, label:settings.provider ? boardText('翻译设置', 'Translation settings', 'Настройки перевода') : boardText('设置翻译服务', 'Set up translation', 'Настроить перевод')})),
        settings.problem && el('p', {className:'text-xs text-destructive'}, settings.problem),
        rows.length ? el('ul', {className:'divide-y rounded-md border'}, rows.map(row => el('li', {key:row.language, className:'flex flex-wrap items-center gap-2 px-3 py-2'},
            el('span', {style:{minWidth:'5.5rem'}}, boardLanguages[row.language] || row.language),
            el('span', {className:'flex-1 text-xs text-muted-foreground'}, state(row),
                row.title != null && !row.shown && boardText('。用户目前看到的是原文。', '. Members see the original for now.', '. Пока пользователи видят оригинал.')),
            row.title != null && el(Lf, {type:'button', variant:'ghost', size:'sm', className:'h-7 text-xs', onClick:() => setEditing(row)}, boardText('查看并修改', 'View and edit', 'Открыть')),
            settings.provider && (row.edited || row.failed > 0 || (settings.problem && !row.current)) && el(Lf, {type:'button', variant:'ghost', size:'sm', className:'h-7 text-xs', disabled:busy,
                onClick:() => (!row.edited || window.confirm(boardText('重新翻译会覆盖你的修改，确定吗？', 'A new translation replaces your changes. Go on?', 'Новый перевод заменит ваши правки. Продолжить?'))) && renew(row.language)},
                boardText('重新翻译', 'Translate again', 'Перевести заново')))))
            : el('p', {className:'text-xs text-muted-foreground'}, boardText('尚未设置翻译服务，其他语言的用户会看到原文。', 'Translation is not set up. Members with other languages see the original.', 'Перевод не настроен. Пользователи с другим языком видят оригинал.')),
        editing && el(BoardTranslationForm, {type, item, variables, membersOnly, row:editing, onClose:saved => { setEditing(null); if (saved) load(); }}));
}
function BoardTranslationForm({type, item, row, variables, membersOnly, onClose}) {
    const el = H.createElement, render = H.useMemo(() => new d1t({html:true}), []);
    const [title, setTitle] = H.useState(row.title), [body, setBody] = H.useState(row.body), [group, setGroup] = H.useState(null);
    // The editor shows the HTML of the service as text. That alone is no change.
    const shown = H.useRef(null);
    H.useEffect(() => {
        if (type === 'article') boardTranslation.fetch('category', item).then(rows => {
            const name = rows.find(({language}) => language === row.language)?.title;
            if (name != null) setGroup({name, saved:name});
        }, () => {});
    }, []);
    const [busy, save] = useBoardAction(async () => {
        if (group && group.name !== group.saved) await boardTranslation.save({type:'category', item, language:row.language, title:group.name});
        const changed = body !== row.body && body !== shown.current;
        // Saving an edited translation again says that it still fits.
        if (title !== row.title || changed || (row.edited && !row.current)) {
            await boardTranslation.save({type, item, language:row.language, title, body:changed ? body : row.body});
        }
        gE.success(boardText('译文已保存。', 'The translation is saved.', 'Перевод сохранён.'));
        onClose(true);
    });
    return el(BoardDialog, {open:true, wide:true, onOpenChange:open => { if (!open) onClose(false); }, title:boardLanguages[row.language] || row.language,
        text:row.edited && !row.current ? boardText('原文已有变动。请核对译文后保存。', 'The original has changed. Check this translation and save it.', 'Оригинал изменился. Проверьте перевод и сохраните его.')
            : boardText('保存修改后，该译文不再自动更新，直到你选择重新翻译。', 'After a change, this translation stays as you saved it until you have it translated again.', 'После правки перевод не обновляется сам, пока вы не запустите его заново.'),
        footer:el('div', {className:'flex w-full justify-end gap-3'},
            el(Lf, {type:'button', variant:'ghost', className:'h-8', onClick:() => onClose(false)}, boardText('取消', 'Cancel', 'Отмена')),
            el(Lf, {type:'button', className:'h-8', disabled:busy, onClick:save}, boardText('保存译文', 'Save translation', 'Сохранить перевод'))),
    },
        el('div', {className:'grid gap-4 md:grid-cols-2'},
            el(BoardField, {label:boardText('标题', 'Title', 'Заголовок')}, el(u8e, {value:title, onChange:event => setTitle(event.target.value)})),
            group && el(BoardField, {label:boardText('分类（对该分类的所有文章生效）', 'Category, for all of its articles', 'Категория, для всех её статей')},
                el(u8e, {value:group.name, onChange:event => setGroup({...group, name:event.target.value})}))),
        el(BoardEditor, {value:body, onChange:setBody, render:text => render.render(text), label:boardText('内容', 'Text', 'Текст'), onText:row.edited ? null : text => { shown.current = text; }, variables, membersOnly}));
}

/** The article form. */
function BoardTranslateSwitch({value, onChange}) {
    const el = H.createElement;
    return el('div', {className:'space-y-2'},
        el('label', {className:'flex items-center gap-2 text-sm', style:{minHeight:'2.25rem'}}, el(oZt, {checked:value, onCheckedChange:onChange}), boardText('在所有语言中显示', 'Show in every language', 'Показывать на всех языках')),
        el('p', {className:'text-xs text-muted-foreground'}, value ? boardText('只需写这一篇，保存后自动翻译。', 'You write one article. It is translated when you save it.', 'Одна статья для всех. Перевод делается при сохранении.')
            : boardText('仅使用该语言的用户会看到。', 'Only members who use its language see it.', 'Её видят только пользователи с этим языком.')));
}
function BoardArticleTranslations({form}) {
    const [id, translate] = form.watch(['id', 'translate']);
    return id && translate ? H.createElement(BoardTranslations, {type:'article', item:String(id), variables:BoardArticleVariables(), membersOnly:true}) : null;
}
