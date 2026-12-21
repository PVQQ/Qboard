function boardRankButton(row, type, setFocus) {
    const open = () => setFocus({type, row});
    return {
        role:'button', tabIndex:0, 'aria-haspopup':'dialog',
        'aria-label':row.name, onClick:open,
        onKeyDown:event => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                open();
            }
        },
    };
}

function boardRankEmpty(query, t) {
    const zh = Ry.language?.startsWith('zh');
    if (query.isLoading) return t('common:loading');
    return H.createElement('span', {className:'text-sm text-muted-foreground'},
        query.isError ? (zh?'排行加载失败':'Unable to load rankings') : (zh?'这段时间暂无流量':'No traffic in this period'));
}

function BoardRankDialog({focus:{type,row}, close}) {
    const el = H.createElement;
    const node = type === 'node';
    const zh = Ry.language?.startsWith('zh');
    const [page, setPage] = H.useState(1);
    const [sort, setSort] = H.useState(node ? 'actual' : 'billed');
    const size = 20;
    const params = {type, id:row.id, start_time:row.start_time, end_time:row.end_time, sort, page, page_size:size};
    const query = pC({
        queryKey:['trafficRankDetails', params],
        queryFn: async ({signal}) => (await IL(ML+'/stat/getTrafficRankDetails',{params,signal})).data,
        retry:1, gcTime:0,
    });
    const data = query.data;
    const pages = Math.max(1, Math.ceil((data?.entries ?? 0) / size));
    const number = value => RS(Number(value));
    const muted = 'text-xs text-muted-foreground';
    const accent = '#1675c2';
    const countLabel = node ? (zh?'用户':'Users') : (zh?'节点':'Nodes');
    const actual = zh?'实际流量':'Actual';
    const billed = zh?'扣费流量':'Billed';
    const button = (label, onClick, disabled=false) =>
        el(Lf, {type:'button', size:'sm', variant:'outline', disabled, onClick}, label);
    const metric = (name,value) => el('div',{style:{padding:'4px 12px'}},
        el('div',{className:muted},name),el('div',{className:'mt-1 text-base font-semibold tabular-nums'},value));
    const dates = !data ? '' : (data.from === data.through ? data.from : data.from+' – '+data.through)
        +' · '+data.timezone;
    function heading(label, field) {
        const sorted = sort === field;
        return el('th', {className:'px-3 py-3 text-right font-medium', 'aria-sort':sorted?'descending':undefined},
            field ? el('button', {
                type:'button', style:sorted?{color:accent}:null, className:sorted?'font-semibold text-foreground':'underline underline-offset-4',
                onClick:()=>{setPage(1);setSort(field);},
            },label+(sorted?' ↓':'')) : label);
    }
    function line(item,index) {
        const share = data[sort] > 0 ? item[sort] / data[sort] : 0;
        const cell = (value,field) => el('td', {
            className:'px-3 py-3 text-right tabular-nums '+(sort===field?'font-semibold':''),
        }, number(value));
        return el('tr', {key:item.id,className:'border-b last:border-0 hover:bg-muted/50'},
            el('td',{style:{paddingLeft:22},className:'pr-2 text-muted-foreground tabular-nums'},(page-1)*size+index+1),
            el('td',{className:'px-2 py-3',style:{minWidth:164,whiteSpace:'normal',overflowWrap:'anywhere'}},
                el('div',{className:'font-medium'},item.name),
                el('div',{className:'mt-1 flex items-center gap-2'},
                    el('span',{className:muted},'#'+item.id),
                    el('div',{className:'h-1 flex-1 overflow-hidden rounded-full bg-muted'},
                        el('div',{className:'h-full rounded-full bg-primary',style:{background:accent,width:(100*share)+'%'}})),
                    el('span',{className:muted},(100*share).toFixed(1)+'%'))),
            cell(item.upload),cell(item.download),cell(item.actual,'actual'),cell(item.billed,'billed'));
    }
    const table = data && el('div', {style:{overflow:'auto',maxHeight:'46vh'},key:page+sort},
        el('table',{className:'w-full text-sm',style:{whiteSpace:'nowrap',fontSize:13}},
            el('thead',{className:'sticky top-0 bg-muted text-muted-foreground',style:{backgroundColor:'hsl(var(--muted))'}},
                el('tr',null,el('th',{style:{paddingLeft:22},className:'text-left'},'#'),
                    el('th',{className:'px-2 text-left'},countLabel),
                    heading(zh?'上行':'Upload'),heading(zh?'下行':'Download'),
                    heading(actual,'actual'),heading(billed,'billed'))),
            el('tbody',null,data.rows.map(line))));
    return el(htt,{open:true,onOpenChange:open=>{if(!open)close();}},
        el(ptt,{className:'gap-0 overflow-y-auto p-0',style:{maxWidth:'none',width:'min(780px, 94vw)',maxHeight:'92vh'}},
            el(mtt,{className:'space-y-1 border-b text-left',style:{padding:'20px 24px',textAlign:'left'}},
                el('div',{className:muted},node?(zh?'节点流量 · 用户明细':'Node usage by user'):(zh?'用户流量 · 节点明细':'User usage by node')),
                el(_tt,{className:'pr-6',style:{overflowWrap:'anywhere'}},row.name),
                el(vtt,{className:muted},dates)),
            query.isError ? el('div',{className:'space-y-3 p-6 text-center'},
                el('p',null,zh?'加载失败，请稍后重试。':'Could not load usage.'),
                button(zh?'重试':'Retry',()=>query.refetch()))
            : !data ? el('div',{className:'p-6 text-center',role:'status'},zh?'加载中…':'Loading…')
            : el(H.Fragment,null,
                el('div',{className:'grid grid-cols-3 gap-2',style:{padding:'14px 10px'}},
                    metric(countLabel,data.entries), metric(actual,number(data.actual)), metric(billed,number(data.billed))),
                data.rows.length ? table : el('p',{style:{padding:'4px 22px 20px'},className:'text-sm'},zh?'此时段没有可归属的明细。':'No attributed usage in this period.'),
                data.difference!==0 && el('div',{className:'border-t bg-muted/50 px-5 py-3 text-xs'},
                    data.difference>0 ? (zh?'未归属流量 ':'Unattributed traffic ')+number(data.difference)
                        +(zh?'。旧记录没有节点编号，近期上报可能仍在处理中。':'. Older records have no node ID. Recent reports may be processing.')
                    : (zh?'流量汇总正在同步，请稍后刷新。':'Usage totals are updating.')),
                el('div',{className:'flex items-center justify-between gap-2 border-t px-5 py-3'},
                    el('span',{className:muted},page+' / '+pages),
                    el('div',{className:'flex gap-2'},
                        button(zh?'上一页':'Previous',()=>setPage(page-1),page<=1),
                        button(zh?'下一页':'Next',()=>setPage(page+1),page>=pages))))));
}
