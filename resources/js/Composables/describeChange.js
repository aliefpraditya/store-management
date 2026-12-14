/**
 * How a figure moved against the period before, from the percent the server worked out: a rise or a fall with its size, or
 * nothing to say when there was nothing before to move from. The tone is the colour the change is told in: green for good
 * news and red for bad, which for a cost (expenses) is the other way round, see `isRiseBad`.
 *
 * @param {string|null|undefined} percent
 * @param {{isRiseBad?: boolean}} [options] `isRiseBad`: the figure is a cost, so a rise is told as bad news.
 * @returns {{text: string, tone: 'up'|'down'|'flat'|'none'}}
 */
export function describeChange(percent, { isRiseBad = false } = {}) {
    if (percent === null || percent === undefined) {
        return { text: 'tidak ada pembanding', tone: 'none' };
    }

    const change = Number(percent);

    if (change === 0) {
        return { text: 'sama', tone: 'flat' };
    }

    const isGood = isRiseBad ? change < 0 : change > 0;

    return { text: `${change > 0 ? '▲' : '▼'} ${Math.abs(change).toFixed(1)}%`, tone: isGood ? 'up' : 'down' };
}
