/** Name, allowance, seats and permission group in one column, so that the prices fit on a small screen. */
function BoardPlanName({plan}) {
    const el = H.createElement;
    const {name, tags, transfer_enable, speed_limit, device_limit, capacity_limit, active_users_count, group} = plan;
    const limits = [
        transfer_enable + ' GB',
        speed_limit ? speed_limit + ' Mbps' : boardText('不限速', 'no speed limit', 'без ограничения скорости'),
        device_limit ? device_limit + boardText(' 台设备', device_limit === 1 ? ' device' : ' devices', ' устр.') : boardText('不限设备', 'any devices', 'любое число устройств'),
    ];
    const seats = capacity_limit == null ? null : boardText('名额 ', 'Seats ', 'Мест ') + (active_users_count || 0) + ' / ' + capacity_limit;
    return el('div', {className:'whitespace-nowrap'}, el('div', {style:{maxWidth:'18rem', whiteSpace:'normal', overflowWrap:'anywhere'}}, name),
        [limits.join(', '), group && boardText('权限组 ', 'Group ', 'Группа ') + group.name, tags?.join(', '), seats].filter(Boolean).map((line, index) =>
            el('div', {key:index, className:'text-xs font-normal text-muted-foreground', style:{maxWidth:'15rem', whiteSpace:'normal'}}, line)));
}
function BoardPrices({prices, t}) {
    const el = H.createElement;
    const sold = ['monthly', 'quarterly', 'half_yearly', 'yearly', 'two_yearly', 'three_yearly', 'onetime', 'reset_traffic']
        .filter(period => prices?.[period] != null && prices[period] !== '');
    if (!sold.length) return el('span', {className:'text-xs text-muted-foreground'}, t('plan.columns.price_period.no_price'));
    return el('dl', {style:{display:'grid', gridTemplateColumns:'repeat(auto-fill, minmax(4.6rem, 1fr))', gap:'0.25rem 0.5rem', minWidth:'9.7rem'}},
        sold.map(period => el('div', {key:period, className:'whitespace-nowrap'},
            el('dt', {className:'text-xs text-muted-foreground'}, t('plan.columns.price_period.' + period)),
            el('dd', {className:'font-medium', style:{fontVariantNumeric:'tabular-nums'}}, xboardMoney.symbol + Number(prices[period]).toFixed(2)))));
}

/** The form of the bundle, on a page of its own. It takes the plan from this context. */
function BoardPlanPage() {
    const id = useBoardId(), shown = H.useRef(null);
    const [plan, setPlan] = H.useState(null), [ready, setReady] = H.useState(!id), [done, setDone] = H.useState(false);
    H.useEffect(() => {
        if (shown.current === id) return;
        shown.current = id;
        setReady(!id);
        setPlan(null);
        setDone(false);
        if (id) RD().then(({data}) => data.find(plan => String(plan.id) === id)).catch(() => null).then(found => {
            if (shown.current !== id) return;
            if (!found) return HQe.navigate('/finance/plan', {replace:true});
            // The form counts as changed when a period is missing here.
            setPlan({...found, prices:Object.fromEntries(Object.keys(s6t.prices).map(period => [period, found.prices?.[period]]))});
            setReady(true);
        });
    }, [id]);
    const onSaved = (form, answer) => {
        const saved = {...form.getValues(), id:plan ? plan.id : answer, force_update:false};
        setPlan(saved);
        setDone(true);
        Z0e.invalidateQueries();
        if (plan) return;
        shown.current = String(saved.id);
        boardMove('/finance/plan/edit/' + saved.id);
    };
    return ready && H.createElement(X3t.Provider, {value:{isOpen:true, editingPlan:plan, refreshData:onSaved, saved:done}}, H.createElement(l6t));
}
function BoardPlanShell({t, unsaved, busy, onSave, extraButtons, children}) {
    useBoardGuard(() => unsaved);
    return H.createElement(BoardEditPage, {back:'/finance/plan', backLabel:t('plan.title'), unsaved, saved:Q3t().saved, busy, onSave, extra:extraButtons}, H.createElement('div', {className:'px-4 md:px-0'}, children));
}
