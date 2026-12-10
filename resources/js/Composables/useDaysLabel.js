/**
 * A number of days as people say it: whole years and half years in "tahun" and "bulan", anything else in "hari".
 * @param {number} days
 * @returns {string} For example `730` → "2 tahun", `180` → "6 bulan", `14` → "14 hari".
 */
export function describeDays(days) {
    if (days >= 365 && days % 365 === 0) {
        return `${days / 365} tahun`;
    }

    if (days >= 180 && days % 30 === 0) {
        return `${days / 30} bulan`;
    }

    return `${days} hari`;
}
