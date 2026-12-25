function BoardKnowledgeColumns(t) {
    const el = H.createElement;
    const column = (key, title, cell, size) => ({
        accessorKey:key, size, enableSorting:true, cell:({row}) => cell(row.getValue(key), row.original),
        header:({column}) => el(eQt, {column, title}),
        filterFn:(row, id, chosen) => chosen.includes(row.getValue(id)),
    });
    return [
        column('language', boardText('原文语言', 'Written in', 'Язык статьи'), value => el('span', {className:'whitespace-nowrap'}, boardLanguages[value] || value), 140),
        column('category', t('columns.category'), value => el(nKt, {variant:'secondary', className:'max-w-[180px] truncate'}, value), 200),
        column('updated_at', boardText('更新时间', 'Updated', 'Обновлено'), value => el('span', {className:'whitespace-nowrap text-muted-foreground'},
            new Intl.DateTimeFormat(Ry.language, {dateStyle:'medium'}).format(new Date(value * 1000))), 140),
    ];
}

/** For a site that has written each article once for each language. */
function BoardMerge({articles, onMerged}) {
    const el = H.createElement, separate = {};
    articles.forEach(({language, all_languages, show}) => { if (show && !all_languages) separate[language] = (separate[language] || 0) + 1; });
    const most = Object.keys(separate).sort((a, b) => separate[b] - separate[a]);
    const [open, setOpen] = H.useState(false), [chosen, setLanguage] = H.useState(null);
    const language = chosen || (separate[boardOwnLanguage()] ? boardOwnLanguage() : most[0]);
    const [busy, merge] = useBoardAction(async () => {
        await RL(OL() + '/knowledge/merge', {language});
        gE.success(boardText('已改为每篇文章只保留一份。', 'There is now one article for all languages.', 'Теперь одна статья для всех языков.'));
        setOpen(false);
        onMerged();
    });
    const label = boardText('合并多语言文章', 'One article for all languages', 'Одна статья для всех языков');
    return most.length < 2 ? null : el(htt, {open, onOpenChange:setOpen},
        el(gtt, {asChild:true}, el(Lf, {variant:'outline', size:'sm', className:'h-8'}, label)),
        el(ptt, {className:'max-w-lg'},
            el(mtt, null, el(_tt, null, label), el(vtt, null, boardText('选择要保留的语言。该语言的文章将向所有人显示，用户可以用浏览器翻译。其他语言的文章会被隐藏，但不会删除。',
                'Choose the language to keep. Its articles are then shown to everyone, and browsers can translate them. The others are hidden, not deleted.',
                'Выберите основной язык. Его статьи увидят все, а перевести их может браузер. Остальные будут скрыты, но не удалены.'))),
            el(BoardSelect, {value:language, onChange:setLanguage, options:most.map(code => [code, `${boardLanguages[code] || code} (${separate[code]})`])}),
            el(ftt, null, el(Lf, {disabled:busy, onClick:merge}, boardText('保留该语言', 'Keep this language', 'Оставить этот язык')))));
}

function BoardArticlePage() {
    const el = H.createElement, {t} = jy('knowledge'), render = H.useMemo(() => new d1t({html:true}), []);
    const [categories, setCategories] = H.useState([]);
    const {item, set, page} = useBoardItem({
        path:'/config/knowledge',
        empty:{title:'', category:'', body:'', language:boardOwnLanguage(), all_languages:true, show:false},
        load:id => IL(OL() + '/knowledge/fetch', {params:{id}}).then(({data}) => data && {title:data.title, category:data.category, body:data.body, language:data.language, all_languages:!!data.all_languages, show:!!data.show}),
        save:(item, id) => RL(OL() + '/knowledge/save', {id, ...item}),
        check:({title, category, body}) => !title.trim() ? boardText('请填写标题。', 'Add a title.', 'Добавьте заголовок.')
            : !category.trim() ? boardText('请填写分类。', 'Add a category.', 'Укажите категорию.') : !body.trim() && boardText('请填写内容。', 'Write some text first.', 'Сначала напишите текст.'),
    });
    H.useEffect(() => { IL(OL() + '/knowledge/getCategory').then(({data}) => setCategories(data), () => {}); }, []);
    return item && el(BoardEditor, {
        value:item.body, onChange:body => set({body}), render:text => render.render(text), label:t('form.content'), variables:BoardArticleVariables(), membersOnly:true,
        layout:(tools, text) => el(BoardEditPage, {...page, backLabel:t('title'), tools, settings:el(H.Fragment, null,
            el(BoardField, {row:true, label:boardText('发布', 'Published', 'Опубликовано'), hint:boardText('用户可以阅读', 'Members can read it', 'Пользователи могут читать')}, el(oZt, {checked:item.show, onCheckedChange:show => set({show})})),
            el(BoardField, {label:t('form.category')}, el(u8e, {value:item.category, onChange:event => set({category:event.target.value}), list:'board-categories', autoComplete:'off', maxLength:255})),
            el('datalist', {id:'board-categories'}, categories.map(value => el('option', {key:value, value}))),
            el(BoardField, {label:boardText('原文语言', 'Written in', 'Язык статьи'), hint:boardText('浏览器会据此为使用其他语言的用户提供翻译。', 'Browsers go by this when they offer a translation.', 'По нему браузеры предлагают перевод.')},
                el(BoardSelect, {value:item.language, onChange:language => set({language}), options:boardLanguageOptions(item.language)})),
            el(BoardField, {label:boardText('显示给', 'Shown to', 'Кому показывать')}, el(BoardSelect, {value:item.all_languages ? 'all' : 'language', onChange:value => set({all_languages:value === 'all'}),
                options:[['all', boardText('所有用户', 'All members', 'Всем пользователям')], ['language', boardText('仅使用该语言的用户', 'Only members who use this language', 'Только тем, кто использует этот язык')]]}))),
        }, el(BoardTitle, {value:item.title, onChange:title => set({title}), label:t('form.title')}), text),
    });
}
