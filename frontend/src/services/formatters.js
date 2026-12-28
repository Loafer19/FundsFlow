import settings, { normalizeTimezone } from './settings'

export const formatDateOptions = {
    'Day first': ['DD.MM.YYYY', 'DD/MM/YYYY', 'DD-MM-YYYY', 'DD.MM', 'DD/MM', 'DD-MM'],
    'Month first': ['MM/DD/YYYY', 'MM/DD'],
    'Year first': ['YYYY/MM/DD'],
    'With month name': [
        'long Month with Day & Year',
        'short Month with Day & Year',
        'long Month with Day',
        'short Month with Day',
    ],
}

// What each stored format key looks like, in plain words (the keys are saved in preferences).
export const dateFormatLabels = {
    'DD.MM.YYYY': 'day.month.year',
    'DD/MM/YYYY': 'day/month/year',
    'DD-MM-YYYY': 'day-month-year',
    'DD.MM': 'day.month',
    'DD/MM': 'day/month',
    'DD-MM': 'day-month',
    'MM/DD/YYYY': 'month/day/year',
    'MM/DD': 'month/day',
    'YYYY/MM/DD': 'year/month/day',
    'long Month with Day & Year': 'long month with year',
    'short Month with Day & Year': 'short month with year',
    'long Month with Day': 'long month',
    'short Month with Day': 'short month',
}

export const dateFormatMap = {
    'YYYY/MM/DD': { month: '2-digit', day: '2-digit', year: 'numeric', locale: 'zh-CN' },
    'MM/DD/YYYY': { month: '2-digit', day: '2-digit', year: 'numeric', locale: 'en-US' },
    'MM/DD': { month: '2-digit', day: '2-digit', locale: 'en-US' },
    'long Month with Day & Year': { day: '2-digit', month: 'long', year: 'numeric' },
    'short Month with Day & Year': { day: '2-digit', month: 'short', year: 'numeric' },
    'long Month with Day': { day: '2-digit', month: 'long' },
    'short Month with Day': { day: '2-digit', month: 'short' },
    'DD-MM-YYYY': { day: '2-digit', month: '2-digit', year: 'numeric', locale: 'nl-NL' },
    'DD/MM/YYYY': { day: '2-digit', month: '2-digit', year: 'numeric', locale: 'en-GB' },
    'DD.MM.YYYY': { day: '2-digit', month: '2-digit', year: 'numeric', locale: 'uk-UA' },
    'DD-MM': { day: '2-digit', month: '2-digit', locale: 'nl-NL' },
    'DD/MM': { day: '2-digit', month: '2-digit', locale: 'en-GB' },
    'DD.MM': { day: '2-digit', month: '2-digit', locale: 'uk-UA' },
}

// Date-only values and midnight timestamps are calendar days. new Date('YYYY-MM-DD') and
// new Date('…T00:00:00Z') are UTC midnight, which is the previous local day west of UTC.
const asCalendarOrInstant = (date) => {
    if (typeof date === 'string') {
        const match = /^(\d{4}-\d{2}-\d{2})(?:[ T]00:00:00(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?$/.exec(date)
        if (match) {
            const [year, month, day] = match[1].split('-').map(Number)
            return new Date(year, month - 1, day)
        }
    }

    return date instanceof Date ? date : new Date(date)
}

// Today (or any date) in one specific format, for the settings picker's live examples.
export const dateFormatExample = (key, date = new Date()) => {
    const config = dateFormatMap[key]

    return config ? new Intl.DateTimeFormat(config.locale, config).format(date) : ''
}

export const formatDate = (date) => {
    const config = dateFormatMap[settings.dateFormat] ?? dateFormatMap['DD.MM.YYYY']
    const value = asCalendarOrInstant(date)

    if (!(value instanceof Date) || Number.isNaN(value.getTime())) return ''

    return new Intl.DateTimeFormat(config.locale, config).format(value)
}

// "09.2027", "2027/09", "September 2027": the user's date format without the day.
export const formatMonthYear = (date) => {
    const config = dateFormatMap[settings.dateFormat] ?? dateFormatMap['DD.MM.YYYY']
    const value = asCalendarOrInstant(date)

    if (!(value instanceof Date) || Number.isNaN(value.getTime())) return ''

    const month = config.month === 'long' || config.month === 'short' ? config.month : '2-digit'

    return new Intl.DateTimeFormat(config.locale ?? 'en-US', { month, year: 'numeric' }).format(value)
}

export const formatDateTime = (value) => {
    const date = new Date(value)
    if (Number.isNaN(date.getTime())) return String(value ?? '')

    const time = new Intl.DateTimeFormat(undefined, {
        hour: 'numeric',
        minute: '2-digit',
        timeZone: settings.timezone || undefined,
    }).format(date)

    return `${formatDate(date)} · ${time}`
}

export const formatMoneyOptions = {
    '1.234,56': 'de-DE',
    '1 234,56': 'uk-UA',
    '1,234.56': 'en-US',
    "1'234.56": 'de-CH',
    '12,34,567.89': 'en-IN',
}

export const formatMoney = (amount) => {
    const numeric = Number(amount)
    const value = Object.is(numeric, -0) ? 0 : numeric
    const options = {
        style: 'decimal',
        minimumFractionDigits: 0,
        maximumFractionDigits: settings.decimals ? 2 : 0,
        signDisplay: 'negative',
    }

    return new Intl.NumberFormat(settings.moneyFormat, options).format(value)
}

export const formatDecimal = (value, maxDecimals = 2, minDecimals = 0) => {
    const numeric = Number(value)
    if (!Number.isFinite(numeric)) return '—'
    const normalized = Object.is(numeric, -0) ? 0 : numeric
    return new Intl.NumberFormat(settings.moneyFormat, {
        style: 'decimal',
        minimumFractionDigits: minDecimals,
        maximumFractionDigits: maxDecimals,
    }).format(normalized)
}

export const formatPercentage = (value, { digits = 1, trimZero = false } = {}) => {
    if (value === Number.POSITIVE_INFINITY) return '∞'
    if (value === Number.NEGATIVE_INFINITY) return '−∞'
    const numeric = Number(value)
    if (value == null || Number.isNaN(numeric)) return 'N/A'
    return `${formatDecimal(numeric, digits, trimZero ? 0 : digits)}%`
}

export const toLocalDateStr = (value) => {
    if (value == null || value === '') return ''

    if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}/.test(value)) {
        return value.slice(0, 10)
    }

    const date = value instanceof Date ? value : new Date(value)
    const year = date.getFullYear()
    const month = String(date.getMonth() + 1).padStart(2, '0')
    const day = String(date.getDate()).padStart(2, '0')

    return `${year}-${month}-${day}`
}

export const nowDateStr = () =>
    new Intl.DateTimeFormat('en-CA', {
        timeZone: settings.timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date())

const rawTimezoneOptions =
    typeof Intl.supportedValuesOf === 'function'
        ? Intl.supportedValuesOf('timeZone')
        : ['UTC', 'Europe/Kyiv', 'Europe/London', 'Europe/Warsaw', 'America/New_York']

export const timezoneOptions = [...new Set(['UTC', ...rawTimezoneOptions.map(normalizeTimezone)])]

// "2026-01-16" as a wall-clock Date — new Date(dateOnlyString) parses as UTC
// midnight and can land on the wrong local day. Pair for toLocalDateStr().
export const parseLocalDate = (dateStr) => {
    const [year, month, day] = dateStr.split('-').map(Number)

    return new Date(year, month - 1, day)
}

export const transactionSourceLabels = {
    web: 'Web',
    telegram: 'Telegram',
    recurring: 'Recurring',
    mcp: 'MCP',
    monobank: 'Bank: Monobank',
    import: 'File import',
    webhook: 'Wallet webhook',
}

export const getTransactionSourceLabel = (source) => transactionSourceLabels[source] ?? transactionSourceLabels.web

export const apiFieldErrors = (error) => {
    const errors = error.response?.data?.errors
    if (!errors || typeof errors !== 'object' || errors instanceof Blob) return {}

    const fields = {}

    for (const [key, value] of Object.entries(errors)) {
        const message = Array.isArray(value) ? value.find(Boolean) : value
        if (message) fields[key] = String(message)
    }

    return fields
}

export const apiErrorMessage = (error, prefix = '') => {
    const data = error.response?.data
    const fieldErrors = apiFieldErrors(error)
    const fieldMessages = Object.values(fieldErrors).filter(Boolean)

    if (fieldMessages.length) {
        return prefix + fieldMessages.join(' ')
    }

    if (error.response?.status === 429) {
        const sec = error.retryAfter
        const base =
            (data && typeof data === 'object' && !(data instanceof Blob) && (data.error || data.message)) ||
            'Too many requests.'
        const wait = /try again/i.test(base)
            ? ''
            : Number.isFinite(sec)
              ? ` Try again in ${sec}s.`
              : ' Try again shortly.'

        return prefix + base + wait
    }

    const message = data && typeof data === 'object' && !(data instanceof Blob) ? data.error || data.message : null

    if (message) return prefix + message

    if (!error.response) {
        return prefix + 'Network error. Check your connection and try again.'
    }

    if (error.response.status >= 500) {
        return prefix + 'The server had a problem. Try again.'
    }

    return prefix + 'Something went wrong. Try again.'
}

// Short axis labels on narrow charts: 12 345 → "12.3K". Always English suffixes (uk-UA would print "тис."),
// so the app UI stays in English whatever the money format.
export const formatMoneyCompact = (amount) =>
    new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 1 }).format(amount)
