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
    const [data, setData] = H.useState(null);
    // Also the texts of other components change with the language.
    jy('knowledge');
    H.useEffect(() => { IL(OL() + '/page/fetch').then(({data}) => setData(data), () => {}); }, []);
    return el(eot, null,
        el(tot, null, el(Eut), el('div', {className:'ml-auto flex items-center space-x-4'}, el(Lut), el(sht))),
        el(not, null,
            el('div', {className:'mb-4'}, el('h2', {className:'mb-2 text-2xl font-bold tracking-tight'}, BoardPagesEntry.title),
                el('p', {className:'text-muted-foreground'}, boardText('发布后，注册页、套餐页和下单页会自动显示链接。', 'Once published, they are linked on the sign-up, plan and checkout pages.', 'После публикации ссылки появятся при регистрации, на странице тарифов и при заказе.'))),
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
                    el(BoardOpen, {path:'/config/pages', id:key, trigger:el(Lf, {variant:'outline', size:'sm', className:'h-8'}, page ? boardText('编辑', 'Edit', 'Изменить') : boardText('编写', 'Write', 'Написать'))}));
            }))));
}
function BoardTermsPage() {
    const el = H.createElement, slug = useBoardId(), address = window.location.origin + '/' + slug, render = H.useMemo(() => new d1t({html:true}), []);
    jy('knowledge');
    const {item, set, page} = useBoardItem({
        path:'/config/pages',
        load:slug => IL(OL() + '/page/fetch').then(({data:{pages}}) => {
            if (!Object.hasOwn(boardPages, slug)) return null;
            const {title, body, language, show} = pages[slug] || {title:boardPages[slug](), body:'', language:boardOwnLanguage(), show:false};
            return {title, body, language, show:!!show};
        }),
        save:(item, slug) => RL(OL() + '/page/save', {slug, ...item}),
        check:({title, body}) => !title.trim() ? boardText('请填写标题。', 'Add a title.', 'Добавьте заголовок.') : !body.trim() && boardText('请填写内容。', 'Write some text first.', 'Сначала напишите текст.'),
    });
    return item && el(BoardEditor, {
        value:item.body, onChange:body => set({body}), render:text => render.render(text), label:boardText('内容', 'Text', 'Текст'), variables:[['{{siteName}}', boardText('站点名称', 'Site name', 'Название сайта')]],
        layout:(tools, text) => el(BoardEditPage, {...page, backLabel:BoardPagesEntry.title, tools, settings:el(H.Fragment, null,
            el(BoardField, {row:true, label:boardText('发布', 'Published', 'Опубликовано'), hint:boardText('所有人都能打开此页面', 'Anyone can open the page', 'Страницу может открыть любой')}, el(oZt, {checked:item.show, onCheckedChange:show => set({show})})),
            el('div', {className:'space-y-2'}, el('p', {className:'text-sm font-medium'}, boardText('页面地址', 'Address of the page', 'Адрес страницы')),
                el('a', {href:address, target:'_blank', rel:'noopener', className:'text-sm text-muted-foreground underline', style:{overflowWrap:'anywhere'}}, address)),
            el(BoardField, {label:boardText('原文语言', 'Written in', 'Язык текста'), hint:boardText('浏览器会据此提供翻译。', 'Browsers go by this when they offer a translation.', 'По нему браузеры предлагают перевод.')},
                el(BoardSelect, {value:item.language, onChange:language => set({language}), options:boardLanguageOptions(item.language)}))),
        }, el(BoardTitle, {value:item.title, onChange:title => set({title}), label:boardText('标题', 'Title', 'Заголовок')}), text),
    });
}
