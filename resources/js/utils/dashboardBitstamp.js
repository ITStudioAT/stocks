const bitstampValuePattern = /^-?\d+\.\d{2}$/;
const bitstampTimestampPattern = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(Z|[+-](\d{2}):(\d{2}))$/;

export function isValidBitstampValueEur(value) {
    return typeof value === 'string'
        && bitstampValuePattern.test(value)
        && Number.isFinite(Number(value));
}

export function parseBitstampFetchedAt(value) {
    if (typeof value !== 'string') {
        return null;
    }

    const match = bitstampTimestampPattern.exec(value);
    if (match === null) {
        return null;
    }

    const [, year, month, day, hours, minutes, seconds, , offsetHours, offsetMinutes] = match;
    const yearNumber = Number(year);
    const monthNumber = Number(month);
    const dayNumber = Number(day);
    const daysInMonth = new Date(Date.UTC(yearNumber, monthNumber, 0)).getUTCDate();

    if (monthNumber < 1 || monthNumber > 12
        || dayNumber < 1 || dayNumber > daysInMonth
        || Number(hours) > 23
        || Number(minutes) > 59
        || Number(seconds) > 59
        || (offsetHours !== undefined && (Number(offsetHours) > 23 || Number(offsetMinutes) > 59))
    ) {
        return null;
    }

    const timestamp = new Date(value);

    return Number.isNaN(timestamp.getTime()) ? null : timestamp;
}

export function isValidDashboardBitstamp(bitstamp) {
    if (!bitstamp || typeof bitstamp !== 'object' || Array.isArray(bitstamp)) {
        return false;
    }

    return isValidBitstampValueEur(bitstamp.value_eur) && parseBitstampFetchedAt(bitstamp.fetched_at) !== null;
}
