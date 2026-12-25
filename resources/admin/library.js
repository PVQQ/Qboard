function BoardKnowledgeColumns(t) {
    const el = H.createElement;
    const column = (key, title, cell, size) => ({
        accessorKey:key, size, enableSorting:true, cell:({row}) => cell(row.getValue(key), row.original),
        header:({column}) => el(eQt, {column, title}),
        filterFn:(row, id, chosen) => chosen.includes(row.getValue(id)),
    });
    return [
        column('language', t('form.language'), (value, {translate}) => el('span', {className:'whitespace-nowrap'},
            translate ? boardText('所有语言', 'Every language', 'Все языки') : boardLanguages[value] || value), 140),
        column('category', t('columns.category'), value => el(nKt, {variant:'secondary', className:'max-w-[180px] truncate'}, value), 200),
        column('updated_at', boardText('更新时间', 'Updated', 'Обновлено'), value => el('span', {className:'whitespace-nowrap text-muted-foreground'},
            new Intl.DateTimeFormat(Ry.language, {dateStyle:'medium'}).format(new Date(value * 1000))), 140),
    ];
}
