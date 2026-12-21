// Loaded before the pinned admin bundle initializes i18next.
const xboardMoney = (() => {
    const money = {};
    const locales = Object.values(window.XBOARD_TRANSLATIONS || {});
    const labels = [];
    for (const locale of locales) {
        const balance = locale.giftCard?.template?.form?.rewards?.balance;
        const limit = locale.settings?.invite?.commission_withdraw_limit;
        for (const [field, key] of [[balance, 'label'], [balance, 'placeholder'], [limit, 'title']]) {
            if (typeof field?.[key] === 'string') labels.push([field, key, field[key]]);
        }
        // The price already has a prefix. Keep only the interval after it.
        for (const section of [locale.subscribe, locale.settings?.subscribe]) {
            const units = section?.plan?.columns?.price_period?.unit || {};
            for (const [key, value] of Object.entries(units)) {
                units[key] = value.replace(/^元\//, '/');
            }
        }
    }

    function apply({ currency, currency_symbol }) {
        money.code = String(currency ?? '').trim().toUpperCase() || 'CNY';
        money.symbol = String(currency_symbol ?? '').trim() || (money.code === 'CNY' ? '¥' : money.code + ' ');
        for (const locale of locales) {
            if (locale.common?.currency) locale.common.currency.yuan = money.code;
        }
        for (const [field, key, original] of labels) {
            field[key] = original.replace(/\((元|Yuan)\)/g, () => '(' + money.code + ')');
        }
    }

    apply(window.settings);
    money.saved = (values, result) => {
        if (result?.data && ('currency' in values || 'currency_symbol' in values)) {
            for (const key of ['currency', 'currency_symbol']) {
                if (key in values) window.settings[key] = values[key];
            }
            apply(window.settings);
        }
        return result;
    };
    return money;
})();
