function boardUsage(row, direction) {
    const raw = row['raw_'+direction];
    const rate = Number(row.server_rate);
    return raw != null ? RS(raw) : rate > 0 ? RS(row[direction]/rate) : '—';
}
