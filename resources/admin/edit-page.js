const boardLanguages = {'zh-CN':'简体中文', 'zh-TW':'繁體中文', 'en-US':'English', 'ja-JP':'日本語', 'ko-KR':'한국어', 'vi-VN':'Tiếng Việt', 'fa-IR':'فارسی', 'ru-RU':'Русский'};
function boardOwnLanguage() {
    return boardLanguages[Ry.language] ? Ry.language : 'zh-CN';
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

/** The button that opens the page for a new item, or for an item of the list. */
function BoardOpen({path, id = 'new', trigger, label}) {
    const el = H.createElement, onClick = () => HQe.navigate(path + '/edit/' + id);
    return trigger ? H.cloneElement(trigger, {onClick})
        : el(Lf, {variant:'outline', size:'sm', className:'h-8 space-x-2', onClick}, el(YXt, {icon:'ion:add'}), el('div', null, label));
}
/** The id in the address of an edit page, or null for a new item. */
function useBoardId() {
    const id = ig().pathname.split('/').pop();
    return id === 'new' ? null : id;
}
/** Goes to the address of an item that was just saved for the first time. The page stays as it is, so nothing gets lost. */
let boardMoving = false;
function boardMove(path) {
    boardMoving = true;
    HQe.navigate(path, {replace:true});
    boardMoving = false;
}
/** Asks before the page is left while unsaved() is true. */
function useBoardGuard(unsaved) {
    const check = H.useRef(null);
    check.current = unsaved;
    H.useEffect(() => {
        const key = 'board-edit';
        HQe.getBlocker(key, ({currentLocation, nextLocation}) => currentLocation.pathname !== nextLocation.pathname && !boardMoving && check.current());
        const stop = HQe.subscribe(({blockers}) => {
            const blocker = blockers.get(key);
            if (blocker?.state !== 'blocked') return;
            window.confirm(boardText('有未保存的更改，确定离开吗？', 'Your changes are not saved. Leave this page?', 'Изменения не сохранены. Уйти со страницы?')) ? blocker.proceed() : blocker.reset();
        });
        const close = event => { if (check.current()) event.preventDefault(); };
        window.addEventListener('beforeunload', close);
        return () => { stop(); HQe.deleteBlocker(key); window.removeEventListener('beforeunload', close); };
    }, []);
}

const boardEditStyle = `
.board-edit { display:flex; flex-direction:column; height:100svh; }
.board-edit-bar { display:flex; flex:none; align-items:center; gap:.75rem; min-height:var(--header-height); padding:.5rem 1.5rem; border-bottom:1px solid hsl(var(--border)); }
.board-edit-tools { display:flex; flex:1; justify-content:center; gap:.5rem; }
.board-edit-save { display:flex; align-items:center; gap:1rem; margin-inline-start:auto; }
.board-edit-body { display:grid; flex:1; min-height:0; grid-template-columns:minmax(0, 1fr); }
.board-edit-body.has-settings { grid-template-columns:minmax(0, 1fr) 20rem; }
.board-edit-body > * { overflow-y:auto; }
.board-edit-body > main > div { max-width:56rem; margin:0 auto; padding:2rem 1.5rem 4rem; }
.board-edit-body > aside { padding:2rem 1.5rem; border-inline-start:1px solid hsl(var(--border)); }
.board-edit-title { display:block; width:100%; padding:0 24px 1rem 72px; border:0; outline:0; background:transparent; font-size:1.875rem; font-weight:650; line-height:1.25; resize:none; field-sizing:content; overflow-wrap:anywhere; }
.board-edit-title::placeholder { color:hsl(var(--muted-foreground)); opacity:.6; }
.board-edit-code { display:block; width:100%; height:calc(100svh - 14rem); min-height:20rem; padding:1rem 24px 1rem 72px; outline:0; resize:none; background:transparent; font:12px/1.7 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
@media (max-width:1023px) {
    .board-edit-body.has-settings { display:block; overflow-y:auto; }
    .board-edit-body.has-settings > * { overflow:visible; }
    .board-edit-body > main > div { padding-bottom:2rem; }
    .board-edit-body > aside { border-inline-start:0; border-top:1px solid hsl(var(--border)); }
}
@media (max-width:767px) {
    .board-edit { height:calc(100svh - 4rem); }
    .board-edit-bar { flex-wrap:wrap; justify-content:space-between; padding:.5rem 1rem; }
    .board-edit-tools { order:1; flex:1 0 100%; justify-content:space-between; }
    .board-edit-tools:empty { display:none; }
    .board-edit-body > main > div { padding:1.25rem 0 2rem; }
    .board-edit-title, .board-edit-code { padding-inline:14px; }
    .board-edit-title { font-size:1.5rem; }
}`;
/**
 * A page for editing one thing. The bar with the way back and the save button stays in view.
 * tools: controls for the text. extra: what goes next to the save button. settings: fields beside the text, or below it on a small screen.
 */
function BoardEditPage({back, backLabel, unsaved, saved, busy, onSave, tools, extra, settings, children}) {
    const el = H.createElement, save = H.useRef(null);
    save.current = () => busy || onSave();
    H.useEffect(() => {
        const press = event => {
            if (!(event.ctrlKey || event.metaKey) || event.altKey || event.key.toLowerCase() !== 's') return;
            event.preventDefault();
            if (event.repeat) return;
            boardEditors.forEach(flush => flush());
            setTimeout(() => save.current());
        };
        window.addEventListener('keydown', press);
        return () => window.removeEventListener('keydown', press);
    }, []);
    return el('div', {className:'board-edit'}, el('style', null, boardEditStyle),
        el('div', {className:'board-edit-bar bg-background'},
            el(Lf, {type:'button', variant:'ghost', size:'sm', className:'h-8 px-2', onClick:() => HQe.navigate(back)}, el('svg', {viewBox:'0 0 24 24', width:16, height:16, fill:'none', stroke:'currentColor', strokeWidth:2, strokeLinecap:'round', strokeLinejoin:'round', 'aria-hidden':true}, el('path', {d:'m15 18-6-6 6-6'})), el('span', {className:'ml-1'}, backLabel)),
            el('div', {className:'board-edit-tools'}, tools),
            el('div', {className:'board-edit-save'}, extra,
                el('span', {className:'text-xs text-muted-foreground', role:'status'}, unsaved ? boardText('未保存', 'Not saved', 'Не сохранено') : saved ? boardText('已保存', 'Saved', 'Сохранено') : ''),
                el(Lf, {type:'button', size:'sm', className:'h-8 px-6', disabled:busy, onClick:() => save.current(), title:'Ctrl+S'}, boardText('保存', 'Save', 'Сохранить')))),
        el('div', {className:'board-edit-body' + (settings ? ' has-settings' : '')},
            el('main', null, el('div', null, children)),
            settings && el('aside', {className:'space-y-6'}, settings)));
}
/** The title above the text. A long one wraps, but it stays one line of text. */
function BoardTitle({value, onChange, label}) {
    return H.createElement('textarea', {className:'board-edit-title', rows:1, value, onChange:event => onChange(event.target.value.replace(/\s*\n\s*/g, ' ')),
        onKeyDown:event => { if (event.key === 'Enter' && !event.nativeEvent.isComposing) event.preventDefault(); }, placeholder:label, 'aria-label':label, maxLength:250});
}

/**
 * Loads, changes and saves the item of an edit page.
 * load(id) resolves to the item. save(item, id) resolves to the id of a new item. check(item) names what is missing.
 */
function useBoardItem({path, empty, load, save, check}) {
    const id = useBoardId(), shown = H.useRef(null), saved = H.useRef(empty);
    const [item, setItem] = H.useState(id ? null : empty), [done, setDone] = H.useState(false);
    const unsaved = () => item !== null && JSON.stringify(item) !== JSON.stringify(saved.current);
    useBoardGuard(unsaved);
    H.useEffect(() => {
        if (shown.current === id) return;
        shown.current = id;
        setDone(false);
        const open = found => {
            if (shown.current !== id) return;
            if (!found) return boardMove(path);
            saved.current = found;
            setItem(found);
        };
        if (!id) return open(empty);
        setItem(null);
        load(id).then(open, () => open(null));
    }, [id]);
    const [busy, onSave] = useBoardAction(async () => {
        const missing = check(item);
        if (missing) return gE.error(missing);
        const {data} = await save(item, id);
        // What was typed in the meantime is not saved yet.
        saved.current = item;
        setDone(true);
        // The lists keep what they have loaded for a while.
        Z0e.invalidateQueries();
        if (id) return;
        // The page has the new item already.
        shown.current = String(data);
        boardMove(path + '/edit/' + data);
    });
    return {item, set:part => setItem(last => ({...last, ...part})), page:{back:path, unsaved:unsaved(), saved:done, busy, onSave}};
}
