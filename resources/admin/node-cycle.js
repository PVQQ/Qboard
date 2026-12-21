function BoardCycle({form}) {
    const el = H.createElement;
    const zh = Ry.language?.startsWith('zh');
    const day = form.watch('traffic_reset_day') ?? 0;
    const label = zh ? '流量自动重置' : 'Traffic reset';
    return el('label', {className:'flex-1 space-y-1 text-xs',style:{minWidth:0}},
        el('span', {className:'text-muted-foreground'}, label),
        el('select', {className:'h-8 w-full rounded-md border bg-background px-2 text-xs', value:day,
            'aria-label':label, title:window.settings.traffic_timezone,
            onChange:event=>form.setValue('traffic_reset_day',Number(event.target.value),{shouldDirty:true})},
            el('option',{value:0},zh?'仅手动':'Manual'),
            el('option',{value:-1},zh?'每天':'Daily'),
            Array.from({length:31}, (_,i) => el('option',{key:i,value:i+1},
                zh?'每月 '+(i+1)+' 日':'Monthly · '+(i+1)))),
        day !== 0 && el('small',{className:'block text-muted-foreground',style:{overflowWrap:'anywhere'}},
            '00:00 '+window.settings.traffic_timezone+(day>28 ? (zh?' · 短月取月末':' · Last day in shorter months') : '')));
}
