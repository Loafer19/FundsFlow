import { Gauge, TrendingUp } from '@lucide/vue'
import settings from '../../services/settings'

// Metric trackers (Analytics → My cards): number formatting and the modes, shared by the card, the
// drawer and the Add card editor.
export const TRACKER_MODES = [
    {
        value: 'meter',
        label: 'Meter (delta)',
        icon: Gauge,
        hint: 'Log the meter reading; the card shows what was used between two readings.',
    },
    {
        value: 'snapshot',
        label: 'Snapshot (value)',
        icon: TrendingUp,
        hint: 'Log the current value; the card shows the latest value and how it changed.',
    },
]

export const UNIT_SUGGESTIONS = ['kWh', 'km', 'm³', 'l', 'h', '$', '€', '₴', 'kg']

export const TRACKER_PRESETS = [
    { key: 'electricity', label: '⚡ Electricity', title: 'Electricity', unit: 'kWh', mode: 'meter' },
    { key: 'mileage', label: '🚗 Car mileage', title: 'Car mileage', unit: 'km', mode: 'meter' },
    { key: 'water', label: '💧 Water', title: 'Water', unit: 'm³', mode: 'meter' },
    { key: 'investments', label: '📈 Investments', title: 'Investments', unit: '$', mode: 'snapshot' },
]

// Grouped like money (the user's number format), up to 2 decimals: 12 560,5
export const metricNumber = (value) => {
    if (value == null || !Number.isFinite(Number(value))) return '—'
    const numeric = Number(value)
    return new Intl.NumberFormat(settings.moneyFormat || 'uk-UA', {
        maximumFractionDigits: Math.abs(numeric) < 1 && numeric !== 0 ? 3 : 2,
    }).format(Object.is(numeric, -0) ? 0 : numeric)
}

export const metricValue = (value, unit) => (value == null ? '—' : `${metricNumber(value)} ${unit ?? ''}`.trim())

export const signedValue = (value, unit) => {
    if (value == null) return ''
    const sign = Number(value) > 0 ? '+' : ''
    return `${sign}${metricValue(value, unit)}`
}

export const costText = (cost, unit) => (cost ? `${metricNumber(cost.per_unit)} / ${unit}` : '')

// A small picture per kind of unit (a tracker has no icon of its own); falls back to its tag's emoji.
const UNIT_EMOJI = {
    kwh: '⚡',
    'm³': '💧',
    m3: '💧',
    km: '🚗',
    mi: '🚗',
    l: '⛽',
    h: '⏱️',
    kg: '⚖️',
    $: '📈',
    '€': '📈',
    '₴': '📈',
}

export const trackerEmoji = (tracker) =>
    UNIT_EMOJI[String(tracker.unit ?? '').toLowerCase()] ?? tracker.tag?.emoji ?? ''
