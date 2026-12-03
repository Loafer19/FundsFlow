<template>
    <div :class="{ 'relative h-full w-full': fill }">
        <BarChart :data="chartData" :options="chartOptions" :plugins="[breakPlugin]" />
    </div>
</template>

<script setup>
import { BarElement, CategoryScale, Chart as ChartJS, Legend, LinearScale, Tooltip } from 'chart.js'
import { computed, inject } from 'vue'
import { Bar as BarChart } from 'vue-chartjs'
import { themeColor, useChartTheme } from '../../services/chartTheme.js'
import { formatMoneyCompact } from '../../services/formatters.js'

ChartJS.register(BarElement, CategoryScale, LinearScale, Tooltip, Legend)

const LEGEND_ORDER = { Income: 0, Expenses: 1, Previous: 2 }

const props = defineProps({
    balances: {
        type: Object,
        required: true,
    },
    // Optional previous-period buckets ({ positive, negative } objects), aligned by index.
    previous: {
        type: Array,
        default: null,
    },
    // Optional label formatter for the bucket keys (default: the date format setting), e.g. months.
    labelFormat: {
        type: Function,
        default: null,
    },
    // Optional tooltip title formatter for the bucket keys (default: labelFormat).
    tooltipFormat: {
        type: Function,
        default: null,
    },
    aspectRatio: {
        type: Number,
        default: 2,
    },
    // 0 keeps x labels horizontal (Chart.js then skips labels that do not fit).
    maxTickRotation: {
        type: Number,
        default: 50,
    },
    // Fill the parent's height instead of keeping aspectRatio (the parent sets a height per breakpoint).
    fill: {
        type: Boolean,
        default: false,
    },
    // Bars are clickable: emits `bar-click` with the bucket key and shows a pointer cursor.
    clickable: {
        type: Boolean,
        default: false,
    },
    // Income / Expenses / Previous (Trend-style). Off by default so other call sites stay unchanged.
    legend: {
        type: Boolean,
        default: false,
    },
})

const emit = defineEmits(['bar-click'])

const formatDate = inject('formatDate')
const formatMoney = inject('formatMoney')
const label = (key) => (props.labelFormat ?? formatDate)(key)
const tooltipLabel = (key) => (props.tooltipFormat ?? label)(key)

const { colors, narrow } = useChartTheme()

const keys = computed(() => Object.keys(props.balances))

// Previous bars aligned to the current buckets (a longer previous period is cut off).
const previousValues = computed(() => keys.value.map((_, i) => props.previous?.[i] || { positive: 0, negative: 0 }))

// A previous bar more than OUTLIER_RATIO x the biggest current bar would flatten everything else. It is drawn
// shorter (just above the normal range) with a break marker and its real value; the axis keeps the normal range.
const OUTLIER_RATIO = 2
const breaks = computed(() => {
    const none = { pos: null, neg: null }
    if (!props.previous) return none

    const current = Object.values(props.balances)
    const base = Math.max(0, ...current.flatMap((t) => [t.positive, -t.negative]))
    if (base === 0) return none

    const limit = base * OUTLIER_RATIO
    const side = (key, sign) => {
        const prev = previousValues.value.map((t) => sign * t[key])
        if (!prev.some((v) => v > limit)) return null

        const normal = Math.max(base, ...prev.filter((v) => v <= limit))

        return { limit, normal, shown: normal * 1.35, axis: normal * 1.6 }
    }

    return { pos: side('positive', 1), neg: side('negative', -1) }
})

const clipped = (key, value) => {
    const side = key === 'positive' ? breaks.value.pos : breaks.value.neg
    const sign = key === 'positive' ? 1 : -1

    return side && sign * value > side.limit ? sign * side.shown : value
}

const previousDatasets = () => {
    if (!props.previous) return []
    const values = previousValues.value
    const fill = themeColor('--color-base-content', 0.12)
    const stroke = colors.value.muted
    const make = (key, named) => ({
        label: named ? 'Previous' : '',
        stack: 'previous',
        data: values.map((t) => clipped(key, t[key])),
        backgroundColor: fill,
        borderColor: stroke,
        borderWidth: 1.5,
        tooltip: {
            callbacks: {
                label: (context) => `Previous: ${formatMoney(values[context.dataIndex][key])}`,
            },
        },
    })
    return [make('positive', true), make('negative', false)]
}

const chartData = computed(() => {
    const dates = keys.value
    const current = (key, name, color) => ({
        label: name,
        stack: 'current',
        data: Object.values(props.balances).map((t) => t[key]),
        backgroundColor: color,
        tooltip: {
            callbacks: {
                label: (context) => `${tooltipLabel(dates[context.dataIndex])}: ${formatMoney(context.raw)}`,
            },
        },
    })

    return {
        labels: dates.map(label),
        datasets: [
            ...previousDatasets(),
            current('positive', 'Income', colors.value.success),
            current('negative', 'Expenses', colors.value.error),
        ],
    }
})

const hiddenTick = (value) => {
    const { pos, neg } = breaks.value

    return Boolean((pos && value > pos.normal * 1.001) || (neg && value < -neg.normal * 1.001))
}

// Draws "//" across each clipped previous bar and its real value at the tip.
const breakPlugin = {
    id: 'axisBreak',
    afterDatasetsDraw(chart) {
        const items = chart.options.plugins?.axisBreak?.items ?? []
        if (!items.length) return

        const { ctx, chartArea } = chart
        const background = themeColor('--color-base-100')
        ctx.save()

        for (const item of items) {
            const bar = chart.getDatasetMeta(item.datasetIndex).data[item.index]
            if (!bar) continue

            const { x, y, base, width } = bar.getProps(['x', 'y', 'base', 'width'], true)
            const half = Math.max(width / 2, 4) + 3
            const mid = base + (y - base) * 0.6

            ctx.beginPath()
            ctx.moveTo(x - half, mid)
            ctx.lineTo(x + half, mid - 8)
            ctx.lineTo(x + half, mid + 2)
            ctx.lineTo(x - half, mid + 10)
            ctx.closePath()
            ctx.fillStyle = background
            ctx.fill()

            ctx.lineWidth = 1.5
            ctx.strokeStyle = colors.value.muted
            ctx.beginPath()
            ctx.moveTo(x - half, mid)
            ctx.lineTo(x + half, mid - 8)
            ctx.moveTo(x - half, mid + 10)
            ctx.lineTo(x + half, mid + 2)
            ctx.stroke()

            const text = narrow.value ? formatMoneyCompact(item.real) : formatMoney(item.real)
            ctx.font = `600 ${narrow.value ? 10 : 11}px sans-serif`
            ctx.fillStyle = colors.value.text
            ctx.textAlign = 'center'
            ctx.textBaseline = item.real > 0 ? 'bottom' : 'top'
            const half2 = ctx.measureText(text).width / 2
            ctx.fillText(
                text,
                Math.min(Math.max(x, chartArea.left + half2), chartArea.right - half2),
                item.real > 0 ? y - 4 : y + 4,
            )
        }

        ctx.restore()
    },
}

// Which previous bars are drawn clipped: [{ datasetIndex, index, real }] (datasets 0 / 1 = positive / negative).
const clippedItems = computed(() => {
    const items = []
    previousValues.value.forEach((t, index) => {
        if (breaks.value.pos && t.positive > breaks.value.pos.limit)
            items.push({ datasetIndex: 0, index, real: t.positive })
        if (breaks.value.neg && -t.negative > breaks.value.neg.limit)
            items.push({ datasetIndex: 1, index, real: t.negative })
    })

    return items
})

const chartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: !props.fill,
    aspectRatio: props.aspectRatio,
    onClick: (_event, elements) => {
        if (!props.clickable || !elements.length) return
        emit('bar-click', keys.value[elements[0].index])
    },
    onHover: (event, elements) => {
        if (!props.clickable || !event.native?.target) return
        event.native.target.style.cursor = elements.length ? 'pointer' : 'default'
    },
    scales: {
        x: {
            stacked: true,
            ticks: {
                maxRotation: narrow.value ? 0 : props.maxTickRotation,
                autoSkipPadding: narrow.value ? 12 : 3,
                color: colors.value.text,
                font: { size: narrow.value ? 10 : 12 },
            },
            grid: {
                display: !narrow.value,
                color: colors.value.grid,
            },
        },
        y: {
            ...(breaks.value.pos ? { max: breaks.value.pos.axis } : {}),
            ...(breaks.value.neg ? { min: -breaks.value.neg.axis } : {}),
            ticks: {
                maxTicksLimit: narrow.value ? 6 : 11,
                callback: (value) =>
                    hiddenTick(value) ? '' : narrow.value ? formatMoneyCompact(value) : formatMoney(value),
                color: colors.value.text,
                font: { size: narrow.value ? 10 : 12 },
            },
            grid: {
                color: (context) => (hiddenTick(context.tick.value) ? 'transparent' : colors.value.grid),
            },
        },
    },
    plugins: {
        legend: {
            display: props.legend,
            position: 'top',
            align: 'end',
            labels: {
                boxWidth: 14,
                boxHeight: 10,
                padding: 10,
                color: colors.value.text,
                font: { size: narrow.value ? 10 : 12 },
                filter: (item) => Boolean(item.text),
                sort: (a, b) => (LEGEND_ORDER[a.text] ?? 9) - (LEGEND_ORDER[b.text] ?? 9),
            },
        },
        tooltip: {
            displayColors: false,
            callbacks: {
                title: () => '',
            },
        },
        axisBreak: { items: clippedItems.value },
    },
}))
</script>

<style scoped></style>
