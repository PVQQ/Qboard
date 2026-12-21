// The group list stays inside the scrollable form, including on touch screens.
function BoardGroups({options, field, empty}) {
    const el = H.createElement;
    const [search, setSearch] = H.useState('');
    const selected = new Set((field.value ?? []).map(String));
    const query = search.trim().toLocaleLowerCase();
    const matches = options.filter(({label, value}) =>
        !query || label.toLocaleLowerCase().includes(query) || value.includes(query));
    const zh = Ry.language?.startsWith('zh');
    const placeholder = zh ? '按名称或 ID 搜索权限组' : 'Search groups by name or ID';
    return el('div', {className:'rounded-md border', 'data-board-groups':''},
        el('div', {className:'flex items-center gap-2 border-b px-3'},
            el('input', {
                type:'search', value:search, placeholder, 'aria-label':placeholder,
                className:'min-w-0 flex-1 bg-transparent py-2 text-xs',
                onChange:event => setSearch(event.target.value),
                onKeyDown:event => { if (event.key === 'Enter') event.preventDefault(); },
            }),
            el('span', {className:'text-xs text-muted-foreground', 'aria-live':'polite'},
                (zh ? '已选 ' : 'Selected ') + selected.size + ' / ' + options.length)),
        el('div', {style:{maxHeight:'11rem', overflowY:'auto', overscrollBehavior:'contain'}, key:query},
            matches.length ? matches.map(({value, label}) =>
                el('label', {key:value, className:'flex cursor-pointer items-center gap-2 px-3 py-2 text-xs hover:bg-muted'},
                    el('input', {type:'checkbox', checked:selected.has(value), onChange:event => {
                        const next = new Set(selected);
                        if (event.target.checked) next.add(value);
                        else next.delete(value);
                        field.onChange([...next]);
                    }}),
                    el('span', {className:'flex-1', style:{overflowWrap:'anywhere'}}, label),
                    el('span', {className:'font-mono text-muted-foreground'}, '#' + value)))
                : el('div', {className:'p-2 text-center text-xs text-muted-foreground'}, empty)));
}
