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
    if (!months || months === 1 || !(plan.month_price > 0) || plan[period] == null) return 0;
    // In whole cents. With fractions, 10% would come out as 9%.
    const full = Math.round(plan.month_price) * months;
    return Math.max(0, Math.floor((full - Math.round(plan[period])) * 100 / full));
}
function boardPeriods(plan) {
    return Object.keys(boardMonths).filter(period => plan[period] != null);
}
function boardAllowance(plan, period) {
    // Without an end date the server never resets the traffic.
    const every = period === 'onetime_price' ? 'inTotal'
        : {0:'aMonth', 1:'aMonth', 2:'inTotal', 3:'aYear', 4:'aYear'}[plan.reset_method] || 'aMonth';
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
        features = features.filter(item => item?.feature?.trim?.());
        return features.length > 0 && h('ul', {class:'qb-features'}, features.map(item =>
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
/** After a server error the API client resolves without data. */
async function boardGet(path) {
    const response = await board.http.get(path);
    if (!response || response.data === undefined) throw new Error('No answer from ' + path);
    return response.data;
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
/** The addresses of the pages with the terms. */
function boardPolicies(links) {
    return Object.entries(links || {}).map(([name, url]) => ({text:boardSay(name), url}));
}
function boardPolicyLinks() {
    return boardPolicies(board.useApp().appConfig?.policies).map(({text, url}) => board.h('a', {key:url, href:url, target:'_blank', rel:'noopener'}, text));
}
/** The sign-up page of the theme shows this HTML next to its check box, and no check box without it. */
function boardConsent(links) {
    const policies = boardPolicies(links);
    return policies.length ? [boardSay('consent'), ...policies.map(({text, url}) => {
        const link = document.createElement('a');
        Object.assign(link, {href:url, target:'_blank', textContent:text});
        link.style.cssText = 'color:inherit; text-decoration:underline; margin:0 0.3em';
        return link.outerHTML;
    })].join(' ') : '';
}
function boardActivePlan() {
    const {plan_id, expired_at} = board.useUser().userInfo;
    return plan_id && (expired_at === null || expired_at * 1000 > Date.now()) ? plan_id : null;
}

const BoardPlans = board.define({name:'BoardPlans', setup() {
    const {h, ref, computed} = board;
    const user = board.useUser(), plans = ref([]), period = ref('month_price');
    const recurring = computed(() => plans.value.filter(plan => boardPeriods(plan).length));
    const single = computed(() => plans.value.filter(plan => plan.onetime_price != null));
    const periods = computed(() => Object.keys(boardMonths).filter(key => recurring.value.some(plan => plan[key] != null)));
    const page = boardLoader(async () => {
        const [data] = await Promise.all([
            boardGet('/user/plan/fetch'),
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
        if (key === 'onetime_price') return [h('strong', boardMoney(plan[key])), h('span', {class:'qb-muted'}, ' ' + boardSay('once'))];
        const saving = boardSaving(plan, key), notes = [];
        if (key !== period.value) {
            const only = boardPeriods(plan).length === 1;
            notes.push(boardSay(only ? 'onlyFor' : 'notFor', {period:boardSay(only ? key : period.value)}));
        }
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
            const [amount, every] = boardAllowance(plan, key), end = user.userInfo.expired_at;
            const until = end ? boardSay(end * 1000 > Date.now() ? 'yoursUntil' : 'yoursEnded', {date:boardDate(end)}) : boardSay('yours');
            const description = boardDescription(plan);
            return h('li', {key:plan.id, class:{'is-mine':mine}}, [
                h('div', {class:'qb-name'}, [
                    h('h3', plan.name),
                    ...(plan.tags || []).map(tag => h('span', {class:'qb-tag'}, tag)),
                    mine && h('p', {class:'qb-mine'}, until),
                ]),
                h('div', {class:'qb-allowance'}, [
                    h('p', [h('strong', {dir:'ltr'}, amount), h('span', {class:'qb-muted'}, ' ' + every)]),
                    h('p', {class:'qb-muted'}, boardLimits(plan).map(limit => h('span', limit))),
                ]),
                h('div', {class:'qb-price'}, price(plan, key)),
                mine && !plan.renew ? h('p', {class:'qb-muted'}, boardSay('noRenew')) : h('button', {type:'button', class:['qb-button', mine && 'is-quiet'], onClick:() => open(plan, key),
                    'aria-label':boardSay(mine ? 'renew' : 'choose') + ': ' + plan.name}, boardSay(mine ? 'renew' : 'choose')),
                description && h('details', {open:wide}, [h('summary', boardSay('included')), description]),
            ]);
        }));
    }

    return () => { const policies = boardPolicyLinks(); return boardPage(page.show(() => recurring.value.length || single.value.length ? [
        recurring.value.length > 0 && [
            h('header', {class:'qb-head'}, [h('h2', boardSay('choosePlan')), switcher()]),
            sheet(recurring.value, plan => plan[period.value] != null ? period.value : boardPeriods(plan)[0]),
        ],
        single.value.length > 0 && [
            h('header', {class:'qb-head'}, h('div', [h('h2', boardSay('onetimeTitle')), h('p', {class:'qb-muted'}, boardSay('onetimeText'))])),
            sheet(single.value, () => 'onetime_price'),
        ],
        policies.length > 0 && h('footer', {class:'qb-policies'}, policies),
    ] : boardNotice(boardSay('noPlans'), [boardSay('ticket'), () => board.router.push('/ticket')]))); };
}});

const BoardCheckout = board.define({name:'BoardCheckout', setup() {
    const {h, ref, computed} = board;
    const app = board.useApp(), user = board.useUser(), route = board.useRoute();
    const id = Number(route.params.plan_id);
    const plan = ref(null), period = ref(null), code = ref(''), coupon = ref(null), quote = ref(null), asking = ref(false), sending = ref(false);
    const busy = computed(() => asking.value || sending.value);
    const periods = computed(() => [
        ...boardPeriods(plan.value),
        ...(plan.value.onetime_price != null ? ['onetime_price'] : []),
        // Only members of this plan can buy a reset.
        ...(plan.value.reset_price != null && boardActivePlan() === id ? ['reset_price'] : []),
    ]);
    const chosen = coupon => ({plan_id:id, period:period.value, coupon_code:coupon});
    const page = boardLoader(async () => {
        const [data] = await Promise.all([
            boardGet('/user/plan/fetch?id=' + id),
            user.getUserInfo(),
        ]);
        if (!data) return board.router.push('/plan');
        plan.value = data;
        period.value = periods.value.includes(route.query.period) ? route.query.period : periods.value[0];
        if (period.value) calculate();
    });
    board.onMounted(page.run);

    let turn = 0, trying;
    /** Asks the server for the total, so that it is the one of the order: with discounts, credit and balance. */
    async function calculate(wanted = trying === undefined ? coupon.value?.code : trying) {
        const mine = ++turn;
        // Another period can be chosen before the answer comes. Here null means that the coupon was removed.
        trying = wanted;
        asking.value = true;
        let result = null;
        try {
            result = (await board.http.post('/user/order/quote', chosen(wanted))).data || null;
        } catch {
            // The API client has already shown the reason.
        }
        // The buyer chose something else in the meantime.
        if (mine !== turn) return;
        trying = undefined;
        coupon.value = result && wanted ? {code:wanted, name:result.coupon_name} : null;
        // A coupon can be limited to some periods.
        if (!result && wanted) return calculate(null);
        quote.value = result;
        asking.value = false;
    }
    function choose(key) {
        period.value = key;
        calculate();
    }
    async function order() {
        if (busy.value) return;
        sending.value = true;
        // What the buyer has seen. The questions below take time.
        const what = chosen(coupon.value?.code);
        try {
            // The server refused, for example because the plan is sold out. Then the unpaid order must stay.
            if (!quote.value) await calculate();
            if (!quote.value) return;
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
            const {data:number} = await board.http.post('/user/order/save', what);
            if (number) board.router.push('/order/' + number);
        } catch {
            // The API client has already shown the reason.
        } finally {
            sending.value = false;
        }
    }

    function option(key) {
        const single = !boardMonths[key], saving = boardSaving(plan.value, key);
        return h('label', {key, class:'qb-option'}, [
            h('input', {type:'radio', name:'qb-term', checked:period.value === key, disabled:sending.value, onChange:() => choose(key)}),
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
    const minus = (name, amount) => h('p', {class:'qb-line'}, [h('span', name), h('span', {dir:'ltr'}, (amount < 0 ? '+' : '−') + boardMoney(Math.abs(amount)))]);
    const total = () => h('p', {class:'qb-total', 'aria-live':'polite'}, [
        h('span', board.text('总计')),
        h('strong', boardMoney(quote.value ? quote.value.total : plan.value[period.value])),
        h('span', {class:'qb-muted'}, app.appConfig?.currency),
    ]);

    return () => { const policies = boardPolicyLinks(), description = plan.value && boardDescription(plan.value); return boardPage(page.show(() => plan.value && [
        h('button', {type:'button', class:'qb-back', onClick:() => board.router.push('/plan')}, boardSay('allPlans')),
        !period.value ? boardNotice(boardSay('noPeriods'), [boardSay('ticket'), () => board.router.push('/ticket')]) :
        h('div', {class:'qb-checkout'}, [
            h('section', [
                h('h2', plan.value.name),
                h('p', {class:'qb-facts'}, [boardAllowance(plan.value, period.value).join(' '), ...boardLimits(plan.value)].map(fact => h('span', fact))),
                h('fieldset', {class:'qb-panel'}, [h('legend', boardSay('howLong')), periods.value.map(option)]),
                description && h('div', {class:'qb-included'}, [h('h3', boardSay('included')), description]),
            ]),
            h('aside', {class:['qb-panel qb-order', asking.value && 'is-old']}, [
                h('h3', boardSay('order')),
                h('p', {class:'qb-line'}, [h('span', plan.value.name + ', ' + boardSay(period.value)), h('span', boardMoney(quote.value && !asking.value ? quote.value.price : plan.value[period.value]))]),
                coupon.value && minus([coupon.value.name, h('button', {type:'button', class:'qb-link', disabled:busy.value, onClick:() => { code.value = ''; calculate(null); }}, boardSay('remove'))], quote.value.coupon),
                quote.value && [
                    quote.value.member !== 0 && minus(boardSay('memberDiscount'), quote.value.member),
                    quote.value.credit !== 0 && minus(boardSay('planCredit'), quote.value.credit),
                    quote.value.balance !== 0 && minus(boardSay('fromBalance'), quote.value.balance),
                ],
                !coupon.value && h('form', {class:'qb-coupon', onSubmit:event => { event.preventDefault(); if (code.value.trim() && !busy.value) calculate(code.value.trim()); }}, [
                    h('input', {value:code.value, placeholder:boardSay('coupon'), 'aria-label':boardSay('coupon'), autocomplete:'off', disabled:sending.value,
                        onInput:event => { code.value = event.target.value; }}),
                    h('button', {class:'qb-button is-quiet', disabled:busy.value || !code.value.trim()}, boardSay('apply')),
                ]),
                h('div', {class:'qb-pay'}, [
                    total(),
                    h('button', {type:'button', class:'qb-button', disabled:busy.value, onClick:order}, boardSay('placeOrder')),
                ]),
                policies.length > 0 && h('p', {class:'qb-muted qb-policies'}, [h('span', boardSay('accept')), ...policies]),
                // Without an answer from the server, this is only the price.
                h('p', {class:'qb-muted'}, boardSay(quote.value || asking.value ? 'choosePay' : 'nextPage')),
            ]),
        ]),
    ])); };
}});

/** DOMParser does not run scripts or load images. Without <body>, it would move a leading <style> to the head. */
function boardParse(body) {
    return new DOMParser().parseFromString('<body>' + boardMarkdown.render(body || ''), 'text/html');
}
/** What the search looks through, and the part that reads as an introduction. */
function boardPlainText(body) {
    const page = boardParse(body);
    const read = skip => {
        page.querySelectorAll(skip).forEach(element => element.remove());
        return [...page.body.childNodes].filter(node => node.nodeType !== Node.COMMENT_NODE).map(node => node.textContent).join(' ')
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

// Browsers offer to translate a page by the language that it declares while it loads. The theme changes its pages without
// loading, so guides in another language than the rest of the site get a load of their own, with their language in the address.
const boardForeign = new URLSearchParams(window.location.search).get('guides');
/**
 * Whether the browser of the member is set to this language. Then it offers no translation of it.
 * Most browsers also have English in navigator.languages, and translate it all the same.
 */
function boardReads(language) {
    const plain = code => code.toLowerCase().replace(/^zh-(tw|hk|mo|hant).*/, 'hant').split('-')[0];
    return plain(navigator.language) === plain(language);
}
/** Loads the page again when it should declare another language than now. Returns whether it does. */
function boardDeclare(language, path, onward = false) {
    const foreign = language === boardLocale() || boardReads(language) ? null : language;
    if (foreign === boardForeign) return false;
    const address = new URL(window.location.href);
    address.hash = '#' + path;
    foreign ? address.searchParams.set('guides', foreign) : address.searchParams.delete('guides');
    // The way back leads to the guides only from a page that was opened from them.
    onward ? window.location.assign(address) : window.location.replace(address);
    return true;
}
board.router.beforeEach((to, from) => !boardForeign || to.path === '/knowledge' || !boardDeclare(boardLocale(), to.fullPath, from.matched.length > 0));
/** Marks what is in the language of the site. The browser leaves it alone when the member reads that language. */
function boardOwn(attributes = {}) {
    if (!boardForeign) return attributes;
    return {lang:boardLocale(), ...(boardReads(boardLocale()) && {translate:'no'}), ...attributes};
}
if (boardForeign) {
    // The menu and the bar at the top come later than this, and on a phone the menu comes when it is opened.
    new MutationObserver(() => document.querySelectorAll('aside, header, .n-drawer').forEach(part => {
        if (!part.lang && !part.closest('.qb')) Object.entries(boardOwn()).forEach(([name, value]) => part.setAttribute(name, value));
    })).observe(document.documentElement, {childList:true, subtree:true});
}
function boardLanguageName(code) {
    const name = {'zh-CN':'zh-Hans', 'zh-TW':'zh-Hant'}[code] || code.slice(0, 2);
    try {
        return new Intl.DisplayNames([boardLocale()], {type:'language'}).of(name);
    } catch {
        // A browser from before 2021, or a language that does not exist.
        return code;
    }
}

// The theme builds a page again whenever its address changes. This keeps the list, the search and the position
// between guides. Elsewhere, the member can buy a plan or change the link, and then sees other guides.
let boardGuides = {};
board.router.afterEach(to => { if (to.path !== '/knowledge') boardGuides = {}; });

const BoardGuides = board.define({name:'BoardGuides', setup() {
    const {h, ref, computed} = board;
    const owner = board.useUser().email + ' ' + boardLocale();
    if (boardGuides.owner !== owner || Date.now() - boardGuides.loaded > 300000) {
        boardGuides = {owner, loaded:Date.now(), articles:[], query:'', position:0};
    }
    const cache = boardGuides;
    const route = board.useRoute(), articles = ref(cache.articles), article = ref(null), query = ref(cache.query);
    board.watch(query, value => { cache.query = value; });
    const words = computed(() => query.value.toLowerCase().split(/\s+/).filter(Boolean));
    const categories = computed(() => [...new Set(articles.value.map(item => item.category))]);
    const matches = computed(() => articles.value
        .filter(item => words.value.every(word => [item.title, item.category, item.text, item.shown].join(' ').toLowerCase().includes(word)))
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
            const data = await boardGet('/user/knowledge/fetch?language=' + boardLocale());
            articles.value = cache.articles = Object.values(data).flat().map(item => ({...item, ...boardPlainText(item.body)}));
        }
        const id = Number(route.query.id);
        article.value = !id ? null : articles.value.find(item => item.id === id) || await boardGet('/user/knowledge/fetch?id=' + id);
        const count = {};
        articles.value.forEach(({language}) => { count[language] = (count[language] || 0) + 1; });
        const usual = Object.keys(count).sort((a, b) => count[b] - count[a])[0];
        // The member may have gone to another page by now. Otherwise the skeleton stays until the page loads again.
        if (route.path === '/knowledge' && boardDeclare(article.value?.language || usual || boardLocale(), route.fullPath)) await new Promise(() => {});
    });
    const scroller = () => document.querySelector('section.cus-scroll-y');
    /** A browser that has translated the list shows other words than the ones that came from the server. */
    function readShown() {
        document.querySelectorAll('.qb-guides section[id]').forEach(section => {
            const category = section.querySelector('h3').textContent;
            section.querySelectorAll('li').forEach(line => {
                const item = articles.value.find(({id}) => id === Number(line.dataset.id));
                item.shown = category + ' ' + line.textContent;
            });
        });
    }
    const foreign = language => language !== boardLocale() && !boardReads(language) && h('p', boardOwn({class:'qb-foreign', dir:'auto'}), boardSay('foreign', {language:boardLanguageName(language)}));
    board.onMounted(async () => {
        await page.run();
        if (!article.value) requestAnimationFrame(() => { if (scroller()) scroller().scrollTop = cache.position; });
    });

    function row(item, excerpt) {
        const found = words.value.length ? item.text.toLowerCase().indexOf(words.value[0]) : -1;
        const source = found < 0 ? item.intro : item.text, at = Math.max(0, found - 40);
        const text = (at ? '…' : '') + source.slice(at, at + 130) + (source.length > at + 130 ? '…' : '');
        const remember = () => { if (!article.value && scroller()) cache.position = scroller().scrollTop; };
        // A translated text has other nodes than Vue made, so a new search makes a new line.
        return h('li', {key:item.id + ' ' + words.value.join(' '), 'data-id':item.id}, h('a', {href:'#/knowledge?id=' + item.id, onClick:remember}, [
            h('strong', boardMark(item.title, words.value)),
            excerpt && text && h('span', {class:'qb-muted'}, boardMark(text, words.value)),
        ]));
    }
    function list() {
        const ticket = [boardSay('ticket'), () => board.router.push('/ticket')];
        if (!articles.value.length) return boardNotice(boardSay('noGuides'), ticket);
        const jump = index => document.getElementById('qb-category-' + index).scrollIntoView({behavior:'smooth'});
        return [
            h('header', boardOwn({class:'qb-head'}), [
                h('h2', boardSay('guides')),
                h('input', {type:'search', class:'qb-search', value:query.value, placeholder:boardSay('search'), 'aria-label':boardSay('search'),
                    onInput:event => { readShown(); query.value = event.target.value; }}),
            ]),
            boardForeign && foreign(boardForeign),
            words.value.length ? (matches.value.length ? h('section', {class:'qb-panel', 'aria-live':'polite'}, h('ul', {class:'qb-list'}, matches.value.map(item => row(item, true))))
                : boardNotice(boardSay('noMatch', {query:query.value.trim()}), ticket)) : h('div', {class:'qb-guides'}, [
                categories.value.length > 1 && h('nav', {'aria-label':boardSay('guides')}, categories.value.map((name, index) =>
                    h('button', {type:'button', key:name, onClick:() => jump(index)}, name))),
                h('div', [
                    suggested.value.length > 0 && h('section', {class:'qb-panel is-suggested'}, [
                        h('h3', boardOwn(), boardSay('device')), h('ul', {class:'qb-list'}, suggested.value.map(item => row(item, true))),
                    ]),
                    ...categories.value.map((name, index) => h('section', {key:name, class:'qb-panel', id:'qb-category-' + index}, [
                        h('h3', name), h('ul', {class:'qb-list'}, articles.value.filter(item => item.category === name).map(item => row(item, false))),
                    ])),
                ]),
            ]),
        ];
    }

    const rendered = computed(() => {
        const page = boardParse(article.value?.body);
        const first = page.body.firstElementChild;
        if (first?.tagName === 'H1' && first.textContent.trim() === article.value.title.trim()) first.remove();
        const headings = [...page.querySelectorAll('h2, h3')].map((heading, index) => {
            heading.id = 'qb-part-' + index;
            return {id:heading.id, text:heading.textContent, sub:heading.tagName === 'H3'};
        });
        // A translated command or address does not work, and the subscription link should not leave the browser.
        page.querySelectorAll('pre, code, kbd, textarea, .v2board-no-access').forEach(element => element.setAttribute('translate', 'no'));
        const texts = page.createTreeWalker(page.body, NodeFilter.SHOW_TEXT), found = [];
        // These hold no elements.
        const plain = 'style, script, textarea, select, svg, math';
        while (texts.nextNode()) if (!texts.currentNode.parentElement.closest(plain)) found.push(texts.currentNode);
        found.forEach(node => node.replaceWith(...node.data.split(/(\w+:\/\/[!-~]+|[\w+/=%-]{40,})/).map((part, index) => {
            if (index % 2 === 0) return part;
            const address = page.createElement('span');
            address.setAttribute('translate', 'no');
            address.textContent = part;
            return address;
        })));
        page.querySelectorAll('pre').forEach(block => {
            const frame = page.createElement('div'), button = page.createElement('button');
            frame.className = 'qb-code';
            button.type = 'button';
            button.dataset.copy = '';
            if (boardForeign) button.setAttribute('translate', 'no');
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
        const {html, headings} = rendered.value, {title, category, language, updated_at, id} = article.value;
        const more = articles.value.filter(item => item.category === category && item.id !== id).slice(0, 5);
        const copyCode = event => {
            if (event.target.dataset?.copy !== undefined) board.copy(event.target.previousElementSibling.textContent.trim());
        };
        return [
            h('button', boardOwn({type:'button', class:'qb-back', onClick:() => open()}), boardSay('allGuides')),
            h('div', {class:['qb-reader', headings.length > 2 && 'has-contents']}, [
                h('article', {class:'qb-panel', dir:'auto', lang:language}, [
                    h('h1', title),
                    h('p', boardOwn({class:'qb-muted'}), boardSay('updated', {date:boardDate(updated_at)})),
                    foreign(language),
                    h('div', {key:id, class:'markdown-body custom-html-style', innerHTML:html, onClick:copyCode}),
                ]),
                headings.length > 2 && h('nav', {'aria-label':boardSay('onPage')}, [h('h3', boardOwn(), boardSay('onPage')), headings.map(item =>
                    h('button', {type:'button', key:item.id, class:{'is-sub':item.sub},
                        onClick:() => document.getElementById(item.id).scrollIntoView({behavior:'smooth'})}, item.text))]),
                h('footer', [
                    more.length > 0 && h('section', {class:'qb-panel'}, [h('h3', boardSay('more', {category})), h('ul', {class:'qb-list'}, more.map(item => row(item, false)))]),
                    h('p', boardOwn({class:'qb-muted'}), [boardSay('stuck') + ' ', h('a', {href:'#/ticket'}, boardSay('ticket'))]),
                ]),
            ]),
        ];
    }
    return () => boardPage(page.show(() => article.value ? read() : list()));
}});

// Browsers also choose the font for Chinese, Japanese and Latin text by this.
document.documentElement.lang = boardForeign || boardLocale();

const boardStyle = document.createElement('style');
boardStyle.textContent = boardStyles;
document.head.append(boardStyle);
