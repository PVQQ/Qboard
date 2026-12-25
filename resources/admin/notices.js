function BoardNoticePage() {
    const el = H.createElement, {t} = jy('notice'), render = H.useMemo(() => new d1t({html:true}), []);
    const {item, set, page} = useBoardItem({
        path:'/config/notice',
        empty:{title:'', content:'', img_url:'', tags:[], show:false},
        load:id => IL(OL() + '/notice/fetch').then(({data}) => data.find(notice => String(notice.id) === id))
            .then(found => found && {title:found.title, content:found.content, img_url:found.img_url || '', tags:found.tags || [], show:!!found.show}),
        save:(item, id) => RL(OL() + '/notice/save', {id, ...item}),
        check:({title, content}) => !title.trim() ? boardText('请填写标题。', 'Add a title.', 'Добавьте заголовок.') : !content.trim() && boardText('请填写内容。', 'Write some text first.', 'Сначала напишите текст.'),
    });
    return item && el(BoardEditor, {
        value:item.content, onChange:content => set({content}), render:text => render.render(text), label:t('form.fields.content.label'),
        layout:(tools, text) => el(BoardEditPage, {...page, backLabel:t('title'), tools, settings:el(H.Fragment, null,
            el(BoardField, {row:true, label:boardText('发布', 'Published', 'Опубликовано'), hint:boardText('显示在用户的仪表盘上', 'Shown on the dashboard of members', 'Видно на главной странице пользователей')}, el(oZt, {checked:item.show, onCheckedChange:show => set({show})})),
            el(BoardField, {label:t('form.fields.tags.label')}, el(W2t, {value:item.tags, onChange:tags => set({tags}), placeholder:t('form.fields.tags.placeholder'), className:'w-full'})),
            el(BoardField, {label:t('form.fields.img_url.label')}, el(u8e, {type:'url', value:item.img_url, onChange:event => set({img_url:event.target.value}), placeholder:'https://'}))),
        }, el(BoardTitle, {value:item.title, onChange:title => set({title}), label:t('form.fields.title.label')}), text),
    });
}
