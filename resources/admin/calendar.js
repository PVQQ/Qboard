// Send calendar labels. The backend resolves "today" on each refresh, including after midnight.
function boardRankQuery(type, period, dates) {
    if (period !== 'custom') return {type, period};
    const date = d => [d.getFullYear(), d.getMonth()+1, d.getDate()].map(n => String(n).padStart(2,'0')).join('-');
    return {type, period, start_date:date(dates.from), end_date:date(dates.to)};
}

function boardZone() {
    return H.createElement('small', {className:'ml-2 text-xs text-muted-foreground'}, window.settings.traffic_timezone);
}
