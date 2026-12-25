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
    return el('div', {className:'whitespace-nowrap', style:{minWidth:'10rem'}}, el('div', {style:{maxWidth:'18rem', whiteSpace:'normal', overflowWrap:'anywhere'}}, name),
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
    const id = useBoardId(), shown = H.useRef();
    const [plan, setPlan] = H.useState(null), [ready, setReady] = H.useState(false), [done, setDone] = H.useState(false);
    H.useEffect(() => () => { shown.current = undefined; }, []);
    H.useEffect(() => {
        if (shown.current === id) return;
        shown.current = id;
        setReady(id === null);
        setPlan(null);
        setDone(false);
        if (id !== null) RD().then(({data}) => data.find(plan => String(plan.id) === id)).catch(() => null).then(found => {
            if (shown.current !== id) return;
            if (!found) return boardMove('/finance/plan');
            setPlan({...found, prices:boardPeriods(found.prices)});
            setReady(true);
        });
    }, [id]);
    const onSaved = (form, sent, answer) => {
        boardReloadLists();
        const saved = {...sent, id:sent.id || answer, force_update:false};
        // The answer can come after the page was left.
        if (shown.current !== (sent.id ? String(sent.id) : null)) return boardDraft.late(boardPlanAddress(sent.id), saved, boardPlanAddress(saved.id));
        // At once, because a second save can follow before the form has the new plan.
        form.setValue('id', saved.id);
        form.setValue('force_update', false);
        boardSavedPlans.add(saved);
        setPlan(saved);
        setDone(true);
        if (sent.id) return;
        shown.current = String(saved.id);
        boardMove('/finance/plan/edit/' + saved.id);
    };
    return ready && H.createElement(X3t.Provider, {value:{isOpen:true, editingPlan:plan, refreshData:onSaved, saved:done}}, H.createElement(l6t));
}
const boardPlanAddress = id => '/finance/plan/edit/' + (id || 'new');
const boardSavedPlans = new WeakSet();
/** The form counts as changed when a period is missing. */
const boardPeriods = prices => Object.fromEntries(Object.keys(s6t.prices).map(period => [period, prices?.[period]]));
/** Fills the form with a plan. After saving, it keeps what was typed in the meantime. */
function boardFillPlan(form, plan) {
    const found = {...s6t, ...plan}, keepValues = boardSavedPlans.has(plan);
    form.reset(found, {keepValues});
    // Compares all fields with the plan.
    if (keepValues) return form.setValue('name', form.getValues('name'), {shouldDirty:true});
    const draft = boardDraft.take(boardPlanAddress(plan?.id), found);
    if (draft) form.reset({...draft, prices:boardPeriods(draft.prices)}, {keepDefaultValues:true});
}
function BoardPlanShell({t, form, unsaved, busy, onSave, extraButtons, children}) {
    const {editingPlan, saved} = Q3t();
    useBoardGuard(() => unsaved, () => boardDraft.keep(boardPlanAddress(editingPlan?.id), form.getValues(), {...s6t, ...editingPlan}));
    // Without this, Enter in a field presses the first button of the form, which removes a tag.
    const onKeyDown = event => { if (event.key === 'Enter' && event.target.tagName === 'INPUT') event.preventDefault(); };
    return H.createElement(BoardEditPage, {back:'/finance/plan', backLabel:t('plan.title'), unsaved, saved, busy, onSave, extra:extraButtons}, H.createElement('div', {className:'px-4 md:px-0', onKeyDown}, children));
}
