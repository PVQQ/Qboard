// Source of the plan, checkout and guide pages of the member theme.
// App\Support\ThemePages appends this file to the compiled theme, so the short names in `board` are the bundle's own.
const board = {
    h: li, ref: Et, computed: ai, watch: lr, onMounted: Dn, define: zn, Page: Zj, Markdown: qV,
    http: EN, router: qN, useRoute: Yl, useApp: _N, useUser: BN, copy: Xf,
    text: key => jf.global.t(key),
};
const boardMonths = {month_price:1, quarter_price:3, half_year_price:6, year_price:12, two_year_price:24, three_year_price:36};
const boardMarkdown = new board.Markdown({html:true});

function boardLocale() {
    return board.useApp().lang || 'zh-CN';
}
function boardSay(key, values = {}) {
    const text = (boardMessages[boardLocale()] || boardMessages['en-US'])[key];
    return text.replace(/\{(\w+)\}/g, (match, name) => values[name] ?? match);
}
function boardDate(seconds) {
    return new Intl.DateTimeFormat(boardLocale(), {dateStyle:'medium'}).format(new Date(seconds * 1000));
}
function boardMoney(cents) {
    return (board.useApp().appConfig?.currency_symbol || '¥') + (cents / 100).toFixed(2);
}
function boardMonthly(plan, period) {
    return Math.round(plan[period] / boardMonths[period]);
}
/** How much cheaper a period is than paying month by month, in percent. */
function boardSaving(plan, period) {
    const months = boardMonths[period];
    if (!months || months === 1 || !(plan.month_price > 0) || !(plan[period] > 0)) return 0;
    return Math.max(0, Math.floor((1 - plan[period] / (plan.month_price * months)) * 100));
}
function boardPeriods(plan) {
    return Object.keys(boardMonths).filter(period => plan[period] > 0);
}
function boardAllowance(plan) {
    const every = {0:'aMonth', 1:'aMonth', 2:'inTotal', 3:'aYear', 4:'aYear'}[plan.reset_method] || 'aMonth';
    return [plan.transfer_enable + ' GB', boardSay(every)];
}
function boardLimits(plan) {
    const devices = plan.device_limit;
    return [
        plan.speed_limit ? boardSay('speed', {n:plan.speed_limit}) : boardSay('speedFree'),
        devices ? boardSay(devices === 1 ? 'deviceOne' : 'devices', {n:devices}) : boardSay('devicesFree'),
    ];
}
/** The plan description is Markdown, or a JSON list of {feature, support}. */
function boardDescription(plan) {
    const {h} = board;
    let features = null;
    try { features = JSON.parse(plan.content); } catch {}
    if (Array.isArray(features)) {
        return h('ul', {class:'qb-features'}, features.map(item =>
            h('li', {class:item.support ? null : 'is-missing'}, item.feature)));
    }
    return plan.content ? h('div', {class:'markdown-body', innerHTML:boardMarkdown.render(plan.content)}) : null;
}
function boardPage(content) {
    return board.h(board.Page, null, {default:() => [board.h('div', {class:'qb', dir:boardLocale() === 'fa-IR' ? 'rtl' : null}, content)]});
}
function boardNotice(text, action) {
    const {h} = board;
    return h('div', {class:'qb-notice'}, [h('p', text), action && h('button', {type:'button', class:'qb-button', onClick:action[1]}, action[0])]);
}
function boardLoading() {
    return board.h('div', {class:'qb-loading', 'aria-busy':'true'}, [1, 2, 3].map(() => board.h('span')));
}
/** Loads data for a page and keeps track of loading and failure. The API client shows the error message itself. */
function boardLoader(load) {
    const state = board.ref('loading');
    const run = async () => {
        state.value = 'loading';
        try {
            await load();
            state.value = 'ready';
        } catch {
            state.value = 'failed';
        }
    };
    const show = content => state.value === 'loading' ? boardLoading()
        : state.value === 'failed' ? boardNotice(boardSay('failed'), [boardSay('retry'), run]) : content();
    return {run, show};
}
/** Resolves to false when the dialog is closed in any other way. */
function boardAsk(options) {
    return new Promise(resolve => window.$dialog.confirm({
        title:board.text('注意'), type:'info', onAfterLeave:() => resolve(false), ...options,
    }).then(resolve));
}
function boardActivePlan() {
    const {plan_id, expired_at} = board.useUser().userInfo;
    return plan_id && (expired_at === null || expired_at * 1000 > Date.now()) ? plan_id : null;
}

const BoardPlans = board.define({name:'BoardPlans', setup() {
    const {h, ref, computed} = board;
    const user = board.useUser(), plans = ref([]), period = ref('month_price');
    const recurring = computed(() => plans.value.filter(plan => boardPeriods(plan).length));
    const single = computed(() => plans.value.filter(plan => plan.onetime_price > 0));
    const periods = computed(() => Object.keys(boardMonths).filter(key => recurring.value.some(plan => plan[key] > 0)));
    const page = boardLoader(async () => {
        const [{data}] = await Promise.all([
            board.http.get('/user/plan/fetch'),
            user.userInfo.email ? null : user.getUserInfo(),
        ]);
        plans.value = data;
        period.value = periods.value[0] ?? 'month_price';
    });
    board.onMounted(page.run);

    const open = (plan, key) => board.router.push({path:'/plan/' + plan.id, query:{period:key}});
    // Below this width the plans become a list, and their descriptions start closed.
    const wide = window.matchMedia('(min-width: 768px)').matches;

    function switcher() {
        if (periods.value.length < 2) return null;
        return h('div', {class:'qb-switch', role:'radiogroup', 'aria-label':boardSay('period')}, periods.value.map(key => {
            const saving = Math.max(...recurring.value.map(plan => boardSaving(plan, key)));
            return h('label', {key}, [
                h('input', {type:'radio', name:'qb-period', checked:period.value === key, onChange:() => { period.value = key; }}),
                h('span', [boardSay(key), saving > 0 && h('small', '−' + saving + '%')]),
            ]);
        }));
    }
    function price(plan, key) {
        if (key === 'onetime_price') return [h('strong', boardMoney(plan[key])), h('span', {class:'qb-muted'}, boardSay('once'))];
        const saving = boardSaving(plan, key), notes = [];
        if (key !== period.value) notes.push(boardSay('onlyFor', {period:boardSay(key)}));
        if (boardMonths[key] > 1) notes.push(boardSay('billed', {price:boardMoney(plan[key]), period:boardSay(key)}));
        return [
            h('strong', boardMoney(boardMonthly(plan, key))),
            h('span', {class:'qb-muted'}, ' ' + boardSay('aMonth')),
            h('p', {class:'qb-billed'}, [notes.join(' '), saving > 0 && h('b', boardSay('save', {n:saving}))]),
        ];
    }
    function sheet(list, periodOf) {
        const current = user.userInfo.plan_id;
        return h('ul', {class:'qb-sheet', style:{'--columns':Math.min(list.length, 4)}}, list.map(plan => {
            const key = periodOf(plan), mine = plan.id === current;
            const [amount, every] = boardAllowance(plan);
            const until = mine && user.userInfo.expired_at ? boardSay('yoursUntil', {date:boardDate(user.userInfo.expired_at)}) : boardSay('yours');
            const description = boardDescription(plan);
            return h('li', {key:plan.id, class:{'is-mine':mine}}, [
                h('div', {class:'qb-name'}, [
                    h('h3', plan.name),
                    ...(plan.tags || []).map(tag => h('span', {class:'qb-tag'}, tag)),
                    mine && h('p', {class:'qb-mine'}, until),
                ]),
                h('div', {class:'qb-allowance'}, [
                    h('p', [h('strong', amount), h('span', {class:'qb-muted'}, ' ' + every)]),
                    h('p', {class:'qb-muted'}, boardLimits(plan).map(limit => h('span', limit))),
                ]),
                h('div', {class:'qb-price'}, price(plan, key)),
                h('button', {type:'button', class:['qb-button', mine && 'is-quiet'], onClick:() => open(plan, key),
                    'aria-label':boardSay(mine ? 'renew' : 'choose') + ': ' + plan.name}, boardSay(mine ? 'renew' : 'choose')),
                description && h('details', {open:wide}, [h('summary', boardSay('included')), description]),
            ]);
        }));
    }

    return () => boardPage(page.show(() => plans.value.length ? [
        recurring.value.length > 0 && [
            h('header', {class:'qb-head'}, [h('h2', boardSay('choosePlan')), switcher()]),
            sheet(recurring.value, plan => plan[period.value] > 0 ? period.value : boardPeriods(plan)[0]),
        ],
        single.value.length > 0 && [
            h('header', {class:'qb-head'}, h('div', [h('h2', boardSay('onetimeTitle')), h('p', {class:'qb-muted'}, boardSay('onetimeText'))])),
            sheet(single.value, () => 'onetime_price'),
        ],
    ] : boardNotice(boardSay('noPlans'), [boardSay('ticket'), () => board.router.push('/ticket')])));
}});

const BoardCheckout = board.define({name:'BoardCheckout', setup() {
    const {h, ref, computed} = board;
    const app = board.useApp(), user = board.useUser(), route = board.useRoute();
    const id = Number(route.params.plan_id);
    const plan = ref(null), period = ref(null), code = ref(''), coupon = ref(null), checking = ref(false), sending = ref(false);
    const periods = computed(() => [
        ...boardPeriods(plan.value),
        ...(plan.value.onetime_price > 0 ? ['onetime_price'] : []),
        // Only members of this plan can buy a reset.
        ...(plan.value.reset_price > 0 && boardActivePlan() === id ? ['reset_price'] : []),
    ]);
    const price = computed(() => plan.value[period.value] || 0);
    const discount = computed(() => {
        if (!coupon.value) return 0;
        const {type, value} = coupon.value;
        return Math.min(price.value, type === 1 ? value : Math.floor(price.value * value / 100));
    });
    const page = boardLoader(async () => {
        const [{data}] = await Promise.all([
            board.http.get('/user/plan/fetch?id=' + id),
            user.getUserInfo(),
        ]);
        if (!data) return board.router.push('/plan');
        plan.value = data;
        period.value = periods.value.includes(route.query.period) ? route.query.period : periods.value[0];
    });
    board.onMounted(page.run);

    async function applyCoupon(event) {
        event.preventDefault();
        if (!code.value.trim() || checking.value) return;
        checking.value = true;
        try {
            const {data} = await board.http.post('/user/coupon/check', {code:code.value.trim(), plan_id:id, period:period.value});
            coupon.value = data || null;
        } catch {
            coupon.value = null;
        } finally {
            checking.value = false;
        }
    }
    function choose(key) {
        period.value = key;
        // A coupon can be limited to some periods, so check it again.
        if (coupon.value) applyCoupon(new Event('submit'));
    }
    async function save() {
        const {data} = await board.http.post('/user/order/save', {plan_id:id, period:period.value, coupon_code:coupon.value?.code});
        if (data) board.router.push('/order/' + data);
    }
    async function order() {
        if (sending.value) return;
        sending.value = true;
        try {
            const {data:orders} = await board.http.get('/user/order/fetch');
            const unpaid = orders?.find(item => item.status === 0);
            if (unpaid) {
                const replace = await boardAsk({
                    positiveText:board.text('确认取消'), negativeText:board.text('返回我的订单'),
                    content:board.text('你还有未完成的订单，购买前需要先进行取消，确定取消先前的订单吗？'),
                    cancel:() => board.router.push('/order'),
                });
                if (!replace) return;
                const {data} = await board.http.post('/user/order/cancel', {trade_no:unpaid.trade_no});
                if (!data) return;
            }
            const active = boardActivePlan();
            if (active && active !== id && !await boardAsk({content:board.text('请注意，变更订阅会导致当前订阅被覆盖。')})) return;
            await save();
        } catch {
            // The API client has already shown the reason.
        } finally {
            sending.value = false;
        }
    }

    function option(key) {
        const single = !boardMonths[key], saving = boardSaving(plan.value, key);
        return h('label', {key, class:'qb-option'}, [
            h('input', {type:'radio', name:'qb-term', checked:period.value === key, onChange:() => choose(key)}),
            h('span', {class:'qb-grow'}, [
                h('strong', boardSay(key)),
                saving > 0 && h('b', boardSay('save', {n:saving})),
                key === 'reset_price' && h('small', boardSay('resetText')),
            ]),
            h('span', {class:'qb-amount'}, [
                h('strong', boardMoney(plan.value[key])),
                !single && boardMonths[key] > 1 && h('small', boardMoney(boardMonthly(plan.value, key)) + ' ' + boardSay('aMonth')),
            ]),
        ]);
    }
    const total = () => h('p', {class:'qb-total'}, [
        h('span', board.text('总计')),
        h('strong', boardMoney(price.value - discount.value)),
        h('span', {class:'qb-muted'}, app.appConfig?.currency),
    ]);

    return () => boardPage(page.show(() => plan.value && [
        h('button', {type:'button', class:'qb-back', onClick:() => board.router.push('/plan')}, boardSay('allPlans')),
        h('div', {class:'qb-checkout'}, [
            h('section', [
                h('h2', plan.value.name),
                h('p', {class:'qb-facts'}, [boardAllowance(plan.value).join(' '), ...boardLimits(plan.value)].map(fact => h('span', fact))),
                h('fieldset', {class:'qb-panel'}, [h('legend', boardSay('howLong')), periods.value.map(option)]),
                plan.value.content && h('div', {class:'qb-included'}, [h('h3', boardSay('included')), boardDescription(plan.value)]),
            ]),
            h('aside', {class:'qb-panel qb-order'}, [
                h('h3', boardSay('order')),
                h('p', {class:'qb-line'}, [h('span', plan.value.name + ', ' + boardSay(period.value)), h('span', boardMoney(price.value))]),
                discount.value > 0 && h('p', {class:'qb-line'}, [
                    h('span', [coupon.value.name, h('button', {type:'button', class:'qb-link', onClick:() => { coupon.value = null; code.value = ''; }}, boardSay('remove'))]),
                    h('span', '−' + boardMoney(discount.value)),
                ]),
                !coupon.value && h('form', {class:'qb-coupon', onSubmit:applyCoupon}, [
                    h('input', {value:code.value, placeholder:boardSay('coupon'), 'aria-label':boardSay('coupon'), autocomplete:'off',
                        onInput:event => { code.value = event.target.value; }}),
                    h('button', {class:'qb-button is-quiet', disabled:checking.value || !code.value.trim()}, boardSay('apply')),
                ]),
                h('div', {class:'qb-pay'}, [
                    total(),
                    h('button', {type:'button', class:'qb-button', disabled:sending.value, onClick:order}, boardSay('placeOrder')),
                ]),
                h('p', {class:'qb-muted'}, boardSay('nextPage')),
            ]),
        ]),
    ]));
}});

/** What the search looks through, and the part that reads as an introduction. */
function boardPlainText(body) {
    const page = new DOMParser().parseFromString(boardMarkdown.render(body || ''), 'text/html');
    const read = skip => {
        page.querySelectorAll(skip).forEach(element => element.remove());
        return [...page.body.childNodes].map(node => node.textContent).join(' ')
            .replace(/https?:\/\/\S+/g, '').replace(/\s+/g, ' ').trim();
    };
    return {text:read('pre, style, script'), intro:read('h1, h2, h3, h4, table')};
}
/** Which categories and titles belong to the device in use. */
function boardDevice() {
    const agent = navigator.userAgent;
    if (/iPhone|iPad|iPod/.test(agent) || (/Macintosh/.test(agent) && navigator.maxTouchPoints > 1)) return /\bios\b|iphone|ipad|苹果手机/i;
    if (/Android/.test(agent)) return /android|安卓|安卓手机/i;
    if (/Windows/.test(agent)) return /windows|\bwin\b/i;
    if (/Macintosh/.test(agent)) return /mac ?os|\bmac\b|苹果电脑/i;
    return /Linux/.test(agent) ? /linux/i : null;
}
function boardMark(text, words) {
    const pattern = words.map(word => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|');
    return pattern ? text.split(new RegExp('(' + pattern + ')', 'gi')).map((part, index) => index % 2 ? board.h('mark', part) : part) : text;
}

const BoardGuides = board.define({name:'BoardGuides', setup() {
    const {h, ref, computed} = board;
    const route = board.useRoute(), articles = ref([]), article = ref(null), query = ref('');
    const words = computed(() => query.value.toLowerCase().split(/\s+/).filter(Boolean));
    const categories = computed(() => [...new Set(articles.value.map(item => item.category))]);
    const matches = computed(() => articles.value
        .filter(item => words.value.every(word => (item.title + ' ' + item.category + ' ' + item.text).toLowerCase().includes(word)))
        // Guides with a match in the title are the better answer.
        .sort((a, b) => hits(b) - hits(a)));
    const hits = item => words.value.filter(word => item.title.toLowerCase().includes(word)).length;
    const device = boardDevice();
    const suggested = computed(() => {
        if (!device) return [];
        const fits = articles.value.filter(item => device.test(item.category) || device.test(item.title));
        // Without other categories the suggestion would only repeat the list.
        return fits.length < articles.value.length ? fits.slice(0, 3) : [];
    });
    const open = id => board.router.push({path:'/knowledge', query:id ? {id} : {}});
    // Articles call these two from their own buttons and links.
    window.copy = board.copy;
    window.jump = open;

    const page = boardLoader(async () => {
        if (!articles.value.length) {
            const {data} = await board.http.get('/user/knowledge/fetch?language=' + boardLocale());
            articles.value = Object.values(data || {}).flat().map(item => ({...item, ...boardPlainText(item.body)}));
        }
        const id = Number(route.query.id);
        article.value = !id ? null : articles.value.find(item => item.id === id)
            || (await board.http.get('/user/knowledge/fetch?id=' + id + '&language=' + boardLocale())).data;
    });
    board.onMounted(page.run);
    board.watch(() => route.query.id, async () => {
        if (route.path !== '/knowledge') return;
        await page.run();
        document.querySelector('.qb')?.scrollIntoView();
    });

    function row(item, excerpt) {
        const found = words.value.length ? item.text.toLowerCase().indexOf(words.value[0]) : -1;
        const source = found < 0 ? item.intro : item.text, at = Math.max(0, found - 40);
        const text = (at ? '…' : '') + source.slice(at, at + 130) + (source.length > at + 130 ? '…' : '');
        return h('li', {key:item.id}, h('a', {href:'#/knowledge?id=' + item.id}, [
            h('strong', boardMark(item.title, words.value)),
            excerpt && text && h('span', {class:'qb-muted'}, boardMark(text, words.value)),
        ]));
    }
    function list() {
        const ticket = [boardSay('ticket'), () => board.router.push('/ticket')];
        if (!articles.value.length) return boardNotice(boardSay('noGuides'), ticket);
        const jump = index => document.getElementById('qb-category-' + index).scrollIntoView({behavior:'smooth'});
        return [
            h('header', {class:'qb-head'}, [
                h('h2', boardSay('guides')),
                h('input', {type:'search', class:'qb-search', value:query.value, placeholder:boardSay('search'), 'aria-label':boardSay('search'),
                    onInput:event => { query.value = event.target.value; }}),
            ]),
            words.value.length ? (matches.value.length ? h('section', {class:'qb-panel', 'aria-live':'polite'}, h('ul', {class:'qb-list'}, matches.value.map(item => row(item, true))))
                : boardNotice(boardSay('noMatch', {query:query.value.trim()}), ticket)) : h('div', {class:'qb-guides'}, [
                categories.value.length > 1 && h('nav', {'aria-label':boardSay('guides')}, categories.value.map((name, index) =>
                    h('button', {type:'button', key:name, onClick:() => jump(index)}, name))),
                h('div', [
                    suggested.value.length > 0 && h('section', {class:'qb-panel is-suggested'}, [
                        h('h3', boardSay('device')), h('ul', {class:'qb-list'}, suggested.value.map(item => row(item, true))),
                    ]),
                    ...categories.value.map((name, index) => h('section', {key:name, class:'qb-panel', id:'qb-category-' + index}, [
                        h('h3', name), h('ul', {class:'qb-list'}, articles.value.filter(item => item.category === name).map(item => row(item, false))),
                    ])),
                ]),
            ]),
        ];
    }

    const rendered = computed(() => {
        // DOMParser does not run scripts or load images while the article is prepared.
        const page = new DOMParser().parseFromString(boardMarkdown.render(article.value?.body || ''), 'text/html');
        const first = page.body.firstElementChild;
        if (first?.tagName === 'H1' && first.textContent.trim() === article.value.title.trim()) first.remove();
        const headings = [...page.querySelectorAll('h2, h3')].map((heading, index) => {
            heading.id = 'qb-part-' + index;
            return {id:heading.id, text:heading.textContent, sub:heading.tagName === 'H3'};
        });
        page.querySelectorAll('pre').forEach(block => {
            const frame = page.createElement('div'), button = page.createElement('button');
            frame.className = 'qb-code';
            button.type = 'button';
            button.dataset.copy = '';
            button.textContent = boardSay('copy');
            block.replaceWith(frame);
            frame.append(block, button);
        });
        page.querySelectorAll('table').forEach(table => {
            const frame = page.createElement('div');
            frame.className = 'qb-table';
            table.replaceWith(frame);
            frame.append(table);
        });
        page.querySelectorAll('a[href^="http"]').forEach(link => { link.target = '_blank'; link.rel = 'noopener'; });
        return {html:page.body.innerHTML, headings};
    });
    function read() {
        const {html, headings} = rendered.value, {title, category, updated_at, id} = article.value;
        const more = articles.value.filter(item => item.category === category && item.id !== id).slice(0, 5);
        const copyCode = event => {
            if (event.target.dataset?.copy !== undefined) board.copy(event.target.previousElementSibling.textContent.trim());
        };
        return [
            h('button', {type:'button', class:'qb-back', onClick:() => open()}, boardSay('allGuides')),
            h('div', {class:['qb-reader', headings.length > 2 && 'has-contents']}, [
                h('article', {class:'qb-panel'}, [
                    h('h1', title),
                    h('p', {class:'qb-muted'}, boardSay('updated', {date:boardDate(updated_at)})),
                    h('div', {key:id, class:'markdown-body custom-html-style', innerHTML:html, onClick:copyCode}),
                ]),
                headings.length > 2 && h('nav', {'aria-label':boardSay('onPage')}, [h('h3', boardSay('onPage')), headings.map(item =>
                    h('button', {type:'button', key:item.id, class:{'is-sub':item.sub},
                        onClick:() => document.getElementById(item.id).scrollIntoView({behavior:'smooth'})}, item.text))]),
                h('footer', [
                    more.length > 0 && h('section', {class:'qb-panel'}, [h('h3', boardSay('more', {category})), h('ul', {class:'qb-list'}, more.map(item => row(item, false)))]),
                    h('p', {class:'qb-muted'}, [boardSay('stuck') + ' ', h('a', {href:'#/ticket'}, boardSay('ticket'))]),
                ]),
            ]),
        ];
    }
    return () => boardPage(page.show(() => article.value ? read() : list()));
}});

// Browsers choose the font for Chinese, Japanese and Latin text by the language of the page.
document.documentElement.lang = boardLocale();

const boardStyle = document.createElement('style');
boardStyle.textContent = boardStyles;
document.head.append(boardStyle);
