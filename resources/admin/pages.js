const boardPages = {
    terms: () => boardText('服务条款', 'Terms of service', 'Условия использования'),
    privacy: () => boardText('隐私政策', 'Privacy policy', 'Политика конфиденциальности'),
    refund: () => boardText('退款政策', 'Refund policy', 'Условия возврата'),
};
const BoardPagesEntry = {
    id:'pages', label:'', href:'/config/pages',
    get title() { return boardText('条款与政策', 'Terms and policies', 'Условия и политика'); },
    get icon() {
        return H.createElement('svg', {viewBox:'0 0 24 24', width:18, height:18, fill:'none', stroke:'currentColor', strokeWidth:2, strokeLinecap:'round', strokeLinejoin:'round', 'aria-hidden':true},
            H.createElement('path', {d:'M12 3v18M7 21h10M5 7h14M5 7l-3 7a3 3 0 0 0 6 0L5 7Zm14 0-3 7a3 3 0 0 0 6 0l-3-7Z'}));
    },
};
function BoardPages() {
    const el = H.createElement;
    const [data, setData] = H.useState(null), [slug, setSlug] = H.useState(null);
    // Also the texts of other components change with the language.
    jy('knowledge');
    const load = () => IL(OL() + '/page/fetch').then(({data}) => setData(data)).catch(() => {});
    H.useEffect(() => { load(); }, []);
    return el(eot, null,
        el(tot, null, el(Eut), el('div', {className:'ml-auto flex items-center space-x-4'}, el(Lut), el(sht))),
        el(not, null,
            el('div', {className:'mb-4 flex flex-wrap items-start justify-between gap-4'},
                el('div', null, el('h2', {className:'mb-2 text-2xl font-bold tracking-tight'}, BoardPagesEntry.title),
                    el('p', {className:'text-muted-foreground'}, boardText('发布后，注册页、套餐页和下单页会自动显示链接。', 'Once published, they are linked on the sign-up, plan and checkout pages.', 'После публикации ссылки появятся при регистрации, на странице тарифов и при заказе.'))),
                el(BoardTranslationSettings)),
            data && el('ul', {className:'divide-y rounded-md border', style:{maxWidth:'52rem'}}, Object.keys(boardPages).map(key => {
                const page = data.pages[key], address = window.location.origin + '/' + key;
                return el('li', {key, className:'flex flex-wrap items-center gap-4 p-4'},
                    el('div', {className:'flex-1'},
                        el('p', {className:'font-medium'}, page?.title || boardPages[key]()),
                        page?.show ? el('a', {href:address, target:'_blank', rel:'noopener', className:'text-sm text-muted-foreground underline'}, address)
                            : el('p', {className:'text-sm text-muted-foreground'}, page ? boardText('草稿，用户看不到', 'Draft. Members do not see it', 'Черновик, пользователи его не видят')
                                : boardText('尚未编写', 'Not written yet', 'Ещё не написано')),
                        key === 'terms' && data.terms_address && el('p', {className:'text-xs text-muted-foreground'},
                            page?.show ? boardText('已替代系统设置中的条款地址：', 'Used instead of the address in the system settings: ', 'Используется вместо адреса из настроек: ')
                                : boardText('目前使用系统设置中的条款地址：', 'Members now get the address in the system settings: ', 'Сейчас используется адрес из настроек: '), data.terms_address)),
                    page && el(nKt, {variant:page.show ? 'default' : 'outline'}, page.show ? boardText('已发布', 'Published', 'Опубликовано') : boardText('草稿', 'Draft', 'Черновик')),
                    el(Lf, {variant:'outline', size:'sm', className:'h-8', onClick:() => setSlug(key)}, page ? boardText('编辑', 'Edit', 'Изменить') : boardText('编写', 'Write', 'Написать')));
            })),
            slug && el(BoardPageForm, {key:slug, slug, page:data.pages[slug], onClose:saved => { setSlug(null); if (saved) load(); }})));
}
function BoardPageForm({slug, page, onClose}) {
    const el = H.createElement, render = H.useMemo(() => new d1t({html:true}), []);
    const [form, setForm] = H.useState(() => page || {title:boardPages[slug](), body:'', language:boardOwnLanguage(), translate:true, show:false});
    const set = part => setForm(last => ({...last, ...part}));
    const variables = [['{{siteName}}', boardText('站点名称', 'Site name', 'Название сайта')]];
    const [busy, save] = useBoardAction(async () => {
        const {title, body, language, translate, show} = form;
        await RL(OL() + '/page/save', {slug, title, body, language, translate, show});
        gE.success(show ? boardText('已发布。', 'Published.', 'Опубликовано.') : boardText('草稿已保存。', 'The draft is saved.', 'Черновик сохранён.'));
        onClose(true);
    });
    return el(BoardDialog, {open:true, wide:true, onOpenChange:open => { if (!open) onClose(false); }, title:boardPages[slug](), text:window.location.origin + '/' + slug,
        footer:el('div', {className:'flex w-full justify-end gap-3'},
            el(Lf, {type:'button', variant:'ghost', className:'h-8', onClick:() => onClose(false)}, boardText('取消', 'Cancel', 'Отмена')),
            el(Lf, {type:'button', className:'h-8', disabled:busy || !form.title.trim() || !form.body.trim(), onClick:save}, form.show ? boardText('发布', 'Publish', 'Опубликовать') : boardText('保存草稿', 'Save draft', 'Сохранить черновик'))),
    },
        el('div', {className:'grid gap-4 md:grid-cols-2'},
            el(BoardField, {label:boardText('标题', 'Title', 'Заголовок')}, el(u8e, {value:form.title, onChange:event => set({title:event.target.value})})),
            el(BoardField, {label:boardText('原文语言', 'Written in', 'Язык текста')}, el(BoardSelect, {value:form.language, onChange:language => set({language}), options:Object.entries(boardLanguages)}))),
        el(BoardField, {row:true, label:boardText('公开发布', 'Published', 'Опубликовано'), hint:boardText('所有人都能打开此页面。', 'Anyone can open the page.', 'Страницу может открыть любой.')}, el(oZt, {checked:form.show, onCheckedChange:show => set({show})})),
        el(BoardField, {row:true, label:boardText('自动翻译', 'Translate', 'Переводить'), hint:boardText('访客可随时查看原文。请核对译文，条款具有法律效力。', 'Visitors can always open the original. Check the translations, since terms are binding.', 'Оригинал всегда доступен. Проверьте переводы: условия имеют юридическую силу.')}, el(oZt, {checked:form.translate, onCheckedChange:translate => set({translate})})),
        el(BoardEditor, {value:form.body, onChange:body => set({body}), render:text => render.render(text), label:boardText('内容', 'Text', 'Текст'), variables}),
        page && page.show && page.translate && el(BoardTranslations, {type:'page', item:slug, variables}));
}
