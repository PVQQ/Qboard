function boardText(zh, en) {
    return Ry.language?.startsWith('zh') ? zh : en;
}
function BoardKnowledgeColumns(t) {
    const el = H.createElement;
    const column = (key, title, cell, size) => ({
        accessorKey:key, size, enableSorting:true, cell:({row}) => cell(row.getValue(key)),
        header:({column}) => el(eQt, {column, title}),
        filterFn:(row, id, chosen) => chosen.includes(row.getValue(id)),
    });
    return [
        column('language', t('form.language'), value => el('span', {className:'whitespace-nowrap'}, t('languages.' + value, value)), 140),
        column('category', t('columns.category'), value => el(nKt, {variant:'secondary', className:'max-w-[180px] truncate'}, value), 200),
        column('updated_at', boardText('更新时间', 'Updated'), value => el('span', {className:'whitespace-nowrap text-muted-foreground'},
            new Intl.DateTimeFormat(Ry.language, {dateStyle:'medium'}).format(new Date(value * 1000))), 140),
    ];
}
function BoardLanguages(table, t) {
    return [...new Set(table.getCoreRowModel().rows.map(row => row.getValue('language')))]
        .map(value => ({value, label:t('languages.' + value, value)}));
}
function BoardCopyArticle({article, refreshData}) {
    const el = H.createElement, title = boardText('复制为新文章或译文', 'Copy as a new article or translation');
    const icon = el('svg', {viewBox:'0 0 24 24', fill:'none', stroke:'currentColor', strokeWidth:2, strokeLinecap:'round', strokeLinejoin:'round',
        className:'h-4 w-4 text-muted-foreground', 'aria-hidden':true},
        el('rect', {x:9, y:9, width:12, height:12, rx:2}), el('path', {d:'M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1'}));
    return el(X2t, {refreshData, type:'add', defaultFormValues:{...Y2t, copyOf:article.id},
        dialogTrigger:el(Lf, {variant:'ghost', size:'icon', className:'h-8 w-8 hover:bg-muted', title, 'aria-label':title}, icon)});
}
