<template>
    <!-- One flat picker: a spending limit or any goal kind is a single click. -->
    <template v-if="!typeLocked && !form.id">
        <div class="mb-1.5 text-xs font-semibold">Type</div>
        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 mb-4" role="radiogroup" aria-label="Type">
            <button v-for="option in typeOptions" :key="option.value" type="button" role="radio"
                class="type-tile" :class="{ 'type-tile--active': pickedType === option.value }"
                :aria-checked="pickedType === option.value" @click="selectType(option.value)">
                <span class="type-tile__icon">
                    <component :is="option.icon" :size="16" />
                </span>
                <span class="min-w-0">
                    <span class="block text-sm font-semibold leading-tight">{{ option.label }}</span>
                    <span class="block text-xs text-base-content/60 leading-tight mt-0.5">{{ option.hint }}</span>
                </span>
            </button>
        </div>
    </template>
    <div v-else class="mb-4">
        <span class="badge badge-soft badge-primary gap-1">
            <component :is="currentOption.icon" :size="14" />
            {{ currentOption.label }}
        </span>
    </div>

    <div v-if="goal && kind === 'savings' && !form.id && !form.title?.trim()" class="mb-3">
        <div class="mb-1.5 text-xs font-semibold">Start from</div>
        <div class="flex flex-wrap gap-1.5">
            <button v-for="template in GOAL_TEMPLATES" :key="template.title" type="button" class="btn btn-sm btn-soft"
                @click="applyTemplate(template)">
                {{ template.title }}
            </button>
        </div>
    </div>

    <div class="mb-1.5 text-xs font-semibold">{{ goal ? 'Name' : 'Title (optional)' }}</div>
    <input type="text" v-model="form.title" :placeholder="goal ? namePlaceholder : 'Title (optional)'"
        aria-label="Title" class="input w-full mb-4" maxlength="255" autofocus />

    <template v-if="!goal || kind === 'savings' || kind === 'debt'">
        <div class="mb-1.5 text-xs font-semibold">{{ amountLabel }}</div>
        <AmountField v-model="form.amount" :signed="false" :max="99_999_999.99" :autofocus="false" grouped
            :placeholder="amountLabel" :label="amountLabel" />
    </template>

    <GoalKindFields v-if="goal && kind !== 'savings'" v-model="form" />

    <div v-if="!goal" class="mb-3">
        <div class="mb-1.5 text-xs font-semibold">Frequency</div>
        <SegmentedControl v-model="form.length" block size="sm" label="Budget length" :options="lengthOptions" />
    </div>

    <!-- One row of two fields for both types, so switching Limit/Goal swaps fields in place. -->
    <div v-if="!goal || kind !== 'runway' && kind !== 'savings_rate'" class="grid grid-cols-2 gap-3" :class="goal ? 'mb-4' : 'mb-1'">
        <div class="min-w-0">
            <label :for="startId" class="mb-1.5 text-xs font-semibold">Start date</label>
            <DateField v-model="form.start_date" :input-id="startId" aria-label="Start date"
                :min="goal ? '' : (form.start_min || '')" :max="goal ? startMax : today"
                @update:model-value="form.start_auto = false" />
        </div>
        <div v-if="goal && (kind === 'savings' || kind === 'debt')" class="min-w-0">
            <div class="mb-1.5 text-xs font-semibold">Deadline (optional)</div>
            <DateField v-model="form.target_date" clearable aria-label="Deadline" placeholder="No deadline"
                :min="deadlineMin || ''" />
        </div>
    </div>

    <p v-if="!goal" class="text-xs text-base-content/60 mb-4">
        Now {{ formatShort(limitBucket.start) }} – {{ formatShort(limitBucket.end) }} · {{ resetText }}<template
            v-if="form.paused"> · resumes from the start date</template>
        <template v-if="calendarStart">
            ·
            <button type="button" class="link link-primary" @click="form.start_date = calendarStart; form.start_auto = false">
                Start of this {{ form.length }}
            </button>
        </template>
    </p>

    <template v-if="goal && (kind === 'runway' || kind === 'savings_rate')"></template>
    <template v-else-if="jarLinked">
        <p class="text-sm text-base-content/70 mb-4">
            <span class="badge badge-sm badge-outline mr-1 align-middle">{{ jarLinked.linked ? 'Mono jar' : 'Unlinked jar' }}</span>
            Progress follows the jar balance in monobank. You can still set a target and a deadline.
        </p>
    </template>
    <template v-else>
        <div v-if="!goal" class="mb-3">
            <div class="flex items-center gap-1 text-sm text-base-content/60 mb-1">
                <span>Limit by</span>
                <span class="tooltip tooltip-right before:max-w-56 before:text-left" :data-tip="scopeHint" tabindex="0"
                    role="img" :aria-label="scopeHint">
                    <Info :size="14" />
                </span>
            </div>
            <SegmentedControl v-model="form.limit_by" block size="sm" label="Limit by" :options="limitByOptions" />
        </div>

        <template v-if="!goal && form.limit_by !== 'tags'">
            <div v-if="!availableTypes.length" class="text-sm text-base-content/60 mb-4">
                No transaction types yet. Create one in Settings → Transaction types first.
            </div>
            <div v-else class="flex flex-col gap-3 mb-4">
                <div>
                    <label :for="typeId" class="mb-1.5 text-xs font-semibold">Transaction type</label>
                    <select :id="typeId" v-model="form.scope_type_id" class="select w-full" aria-label="Transaction type">
                        <option value="" disabled>Pick a type…</option>
                        <option v-for="t in availableTypes" :key="t.id" :value="t.id">
                            {{ t.emoji ? `${t.emoji} ` : '' }}{{ t.name }}{{ t.archived_at ? ' (archived)' : '' }}
                        </option>
                    </select>
                </div>
                <div v-if="form.limit_by === 'field_sum'">
                    <label :for="fieldId" class="mb-1.5 text-xs font-semibold">Number field</label>
                    <select v-if="numericFields.length" :id="fieldId" v-model="form.scope_field" class="select w-full"
                        aria-label="Number field">
                        <option value="" disabled>Pick a field…</option>
                        <option v-for="f in numericFields" :key="f.key" :value="f.key">
                            {{ f.label }}{{ f.unit ? ` (${f.unit})` : '' }}
                        </option>
                    </select>
                    <p v-else class="text-xs text-base-content/60">
                        This type has no number fields yet.
                    </p>
                </div>
            </div>
        </template>
        <template v-else>
            <div class="flex items-center gap-1 text-sm text-base-content/60 mb-1">
                <span>Tags</span>
                <span class="tooltip tooltip-right before:max-w-56 before:text-left" :data-tip="tagsHint" tabindex="0"
                    role="img" :aria-label="tagsHint">
                    <Info :size="14" />
                </span>
            </div>
            <div v-if="selectedTags.length" class="flex flex-wrap gap-1.5 mb-2">
                <span v-for="tag in selectedTags" :key="tag.id" class="badge badge-info badge-soft gap-1 pr-0.5">
                    {{ tag.emoji }} {{ tag.title }}
                    <button type="button" class="btn btn-ghost btn-circle size-5 min-h-0 p-0"
                        :aria-label="`Remove ${tag.title}`" @click="removeTag(tag.id)">
                        <X :size="12" />
                    </button>
                </span>
            </div>
            <p v-else class="text-xs text-base-content/70 mb-2">
                {{ goal && kind === 'debt' ? 'Optional: pick a loan category or the account you pay it off to.' : 'Pick at least one tag to save.' }}
            </p>
            <details class="rounded-box border border-base-300 mb-4">
                <summary class="cursor-pointer px-3 py-2 text-sm">
                    {{ selectedTags.length ? 'Change tags' : 'Choose tags' }}
                </summary>
                <div class="px-3 pt-1">
                    <TagPicker v-model="form.tag_ids" />
                </div>
            </details>
        </template>
    </template>

    <details v-if="goal && kind === 'savings' && !jarLinked" class="mb-2" :open="showMore" @toggle="showMore = $event.target.open">
        <summary class="text-sm text-base-content/60 cursor-pointer mb-2 rounded-field px-1 -mx-1 py-0.5 hover:bg-base-200">More options</summary>
        <label class="block">
            <span class="mb-1.5 text-xs font-semibold">Already saved</span>
            <AmountField v-model="form.start_amount" :signed="false" :max="99_999_999.99" :autofocus="false" grouped
                :required="false" placeholder="0" label="Already saved" />
        </label>
    </details>
</template>

<script setup>
import { Flame, Gauge, Info, Landmark, LifeBuoy, Percent, Target, X } from '@lucide/vue'
import { computed, ref, useId, watch } from 'vue'
import { nowDateStr, parseLocalDate } from '../../services/formatters.js'
import { GOAL_KINDS } from '../../services/goalKinds.js'
import { bucketBounds } from '../../services/limits.js'
import { useTagsStore } from '../../services/tags.js'
import { useTransactionTypesStore } from '../../services/transactionTypes.js'
import AmountField from '../AmountField.vue'
import DateField from '../DateField.vue'
import SegmentedControl from '../SegmentedControl.vue'
import TagPicker from '../TagPicker.vue'
import GoalKindFields from './GoalKindFields.vue'

defineProps({
    // Edit modal: a limit cannot turn into a goal or back (the API keeps the type).
    typeLocked: { type: Boolean, default: false },
})

const form = defineModel({ type: Object, required: true })
const typesStore = useTransactionTypesStore()
const tagsStore = useTagsStore()

// Quick starts for a new goal: a name, plus a tag when the user already has a fitting one.
const GOAL_TEMPLATES = [
    { title: '🛟 Emergency fund', match: /saving|emergency|reserve|safety/i },
    { title: '🏖 Vacation', match: /travel|vacation|trip|holiday/i },
    { title: '💻 Laptop', match: /electronic|laptop|gadget|tech/i },
]

const applyTemplate = (template) => {
    form.value.title = template.title

    if (form.value.tag_ids?.length) return

    const tag = tagsStore.active.find((candidate) => template.match.test(candidate.title))
    if (tag) form.value.tag_ids = [tag.id]
}

const selectedTags = computed(() =>
    (form.value.tag_ids ?? []).map((id) => tagsStore.tags.find((tag) => tag.id === id)).filter(Boolean),
)

const removeTag = (id) => {
    form.value.tag_ids = form.value.tag_ids.filter((tagId) => tagId !== id)
}

const lengthOptions = [
    { value: 'week', label: 'Weekly' },
    { value: 'month', label: 'Monthly' },
    { value: 'year', label: 'Yearly' },
]

const limitByOptions = [
    { value: 'tags', label: 'Tags' },
    { value: 'type', label: 'Type' },
    { value: 'field_sum', label: 'Field' },
]

const goal = computed(() => form.value.type === 'goal')

// Short hints for the type tiles (2-3 words each).
const TYPE_HINTS = {
    limit: 'Cap per period',
    savings: 'Reach a target',
    runway: 'Months covered',
    streak: 'Days under a cap',
    debt: 'Count down to 0',
    savings_rate: 'Keep % of income',
}

const KIND_ICONS = { savings: Target, runway: LifeBuoy, streak: Flame, debt: Landmark, savings_rate: Percent }
const kindOptions = GOAL_KINDS.map((option) => ({ ...option, icon: KIND_ICONS[option.value] }))
const kind = computed(() => form.value.goal_type || 'savings')
const kindIcon = computed(() => KIND_ICONS[kind.value] ?? Target)
const kindLabel = computed(() => GOAL_KINDS.find((option) => option.value === kind.value)?.label ?? 'Savings')

const typeOptions = [
    { value: 'limit', label: 'Spending Limit', hint: TYPE_HINTS.limit, icon: Gauge },
    ...kindOptions.map((option) => ({ ...option, hint: TYPE_HINTS[option.value] ?? option.hint })),
]
const pickedType = computed(() => (goal.value ? kind.value : 'limit'))
const currentOption = computed(() =>
    goal.value ? { label: kindLabel.value, icon: kindIcon.value } : { label: 'Spending Limit', icon: Gauge },
)

const selectType = (value) => {
    if (value === 'limit') {
        form.value.type = 'limit'
        return
    }
    form.value.type = 'goal'
    setKind(value)
}

const setKind = (value) => {
    if (form.value.goal_type === value) return
    // Tags do not carry over: accounts, watched categories and contribution tags mean different things.
    form.value.goal_type = value
    form.value.tag_ids = []
}

const namePlaceholder = computed(
    () =>
        ({
            savings: 'Goal name, e.g. 🏖 Vacation',
            runway: 'Goal name, e.g. 🛟 Emergency fund',
            streak: 'Goal name, e.g. ☕ No cafe for 2 weeks',
            debt: 'Goal name, e.g. 🏦 Car loan',
            savings_rate: 'Goal name, e.g. 📈 Save a quarter',
        })[kind.value],
)

const amountLabel = computed(() => {
    if (!goal.value) return 'Amount'
    return kind.value === 'debt' ? 'Debt amount' : 'Target amount'
})
const jarLinked = computed(() => form.value.monobank_jar ?? null)
const today = computed(() => nowDateStr())

const NUMERIC_FIELD_TYPES = new Set(['number', 'computed'])

const visibleNumericFields = (type) => (type?.fields ?? []).filter((f) => !f.hidden && NUMERIC_FIELD_TYPES.has(f.type))

const availableTypes = computed(() => {
    const active = typesStore.active
    const currentId = Number(form.value.scope_type_id)
    if (!currentId) return active
    if (active.some((t) => t.id === currentId)) return active
    const existing = typesStore.byId(currentId)
    return existing ? [...active, existing] : active
})

const selectedType = computed(() => typesStore.byId(form.value.scope_type_id))

const numericFields = computed(() => {
    const fields = visibleNumericFields(selectedType.value)
    const currentKey = form.value.scope_field
    if (!currentKey || fields.some((f) => f.key === currentKey)) return fields
    const hidden = (selectedType.value?.fields ?? []).find(
        (f) => f.key === currentKey && NUMERIC_FIELD_TYPES.has(f.type),
    )
    return hidden ? [...fields, hidden] : fields
})

watch(
    () => [form.value.limit_by, form.value.scope_type_id],
    ([limitBy]) => {
        if (goal.value || limitBy === 'tags') return

        if (!form.value.scope_type_id && availableTypes.value.length) {
            const preferred =
                limitBy === 'field_sum'
                    ? (availableTypes.value.find((t) => visibleNumericFields(t).length > 0) ?? availableTypes.value[0])
                    : availableTypes.value[0]
            form.value.scope_type_id = preferred.id
            return
        }

        if (limitBy === 'field_sum') {
            const fields = numericFields.value
            if (!fields.some((f) => f.key === form.value.scope_field)) {
                form.value.scope_field = fields[0]?.key ?? ''
            }
        }
    },
    { immediate: true },
)

// Start: today or earlier, and not after the deadline.
const startMax = computed(() => [today.value, form.value.target_date].filter(Boolean).sort()[0])

// Deadline: today or later (the API rejects past ones), never before the start. Editing a goal
// whose deadline already passed keeps it valid while it stays untouched.
const deadlineKept = computed(
    () => Boolean(form.value.target_original) && form.value.target_date === form.value.target_original,
)
const deadlineMin = computed(
    () => [deadlineKept.value ? '' : today.value, form.value.start_date].filter(Boolean).sort().at(-1) || undefined,
)

const startId = useId()
const typeId = useId()
const fieldId = useId()

// Goal "More options" (already saved): open when editing a goal that has one.
const showMore = ref(false)

watch(
    () => form.value.id,
    () => {
        showMore.value = Boolean(Number(form.value.start_amount))
    },
    { immediate: true },
)

const formatShort = (dateStr) => parseLocalDate(dateStr).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })

const ordinal = (n) => {
    const tail = n % 100 >= 11 && n % 100 <= 13 ? 'th' : { 1: 'st', 2: 'nd', 3: 'rd' }[n % 10] || 'th'
    return `${n}${tail}`
}

// When the next period starts: "resets every Monday", "resets on the 14th", "resets every Oct 14".
const resetText = computed(() => {
    const next = parseLocalDate(limitBucket.value.end)
    next.setDate(next.getDate() + 1)
    if (form.value.length === 'week') return `resets every ${next.toLocaleDateString('en-US', { weekday: 'long' })}`
    if (form.value.length === 'year')
        return `resets every ${next.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}`
    return `resets on the ${ordinal(next.getDate())}`
})

const tagsHint = computed(() =>
    goal.value && kind.value === 'streak'
        ? 'Spending on these tags (and their child tags) counts against the daily cap'
        : goal.value && kind.value === 'debt'
          ? 'Expenses on these categories and transfers into these accounts count as payments'
          : goal.value
            ? 'Transactions with these tags since the start date count: expenses (transfers into savings) add to the goal, income (withdrawals) takes from it'
            : 'Spending on these tags counts toward the limit',
)

const scopeHint = computed(() => {
    if (form.value.limit_by === 'type') return 'Count all expenses with the picked transaction type'
    if (form.value.limit_by === 'field_sum') return 'Sum a numeric field (like Tips or Liters) on expenses of that type'
    return 'Count expenses carrying any of the picked tags (or their child tags)'
})

const validStart = computed(() => /^\d{4}-\d{2}-\d{2}$/.test(form.value.start_date ?? ''))

// Limits, edit modal: an untouched start keeps the budget's grid (budget.anchor_date,
// null = calendar weeks/months/years); a new start date becomes the new grid.
const startUnchanged = computed(
    () => Boolean(form.value.start_original) && form.value.start_date === form.value.start_original,
)

const limitAnchor = computed(() =>
    startUnchanged.value ? form.value.anchor_original || null : form.value.start_date || today.value,
)

// Edit modal, untouched start: the active period counts from its own first day even after an
// edit (no earlier than the start of the limit's run, chain_start); a new start counts from itself.
const limitBucket = computed(() => {
    const start =
        startUnchanged.value && form.value.chain_start
            ? form.value.chain_start
            : validStart.value
              ? form.value.start_date
              : today.value
    const bucket = bucketBounds(today.value, form.value.length, limitAnchor.value)

    return { start: [bucket.start, start].sort()[1], end: bucket.end }
})

// New budgets: until the user picks a start date, limits start at the beginning of the current
// calendar week/month/year (spending already made this period counts) and goals today.
watch(
    () => [form.value.type, form.value.length, form.value.start_auto],
    () => {
        if (!form.value.start_auto) return

        form.value.start_date = goal.value ? today.value : bucketBounds(today.value, form.value.length, null).start
    },
    { immediate: true },
)

// "Start of this month" shortcut: the calendar start, when allowed and not already set.
const calendarStart = computed(() => {
    const start = bucketBounds(today.value, form.value.length, null).start

    if (start === form.value.start_date || (form.value.start_min && start < form.value.start_min)) return null

    return start
})
</script>

<style scoped>
.type-tile {
    display: flex;
    align-items: flex-start;
    gap: 0.625rem;
    padding: 0.625rem;
    border: 1px solid var(--color-base-300);
    border-radius: var(--radius-box);
    background: var(--color-base-100);
    text-align: left;
    cursor: pointer;
    transition:
        background-color 0.2s ease,
        border-color 0.2s ease,
        box-shadow 0.2s ease;
}

.type-tile:hover {
    background: var(--color-base-200);
}

.type-tile:focus-visible {
    outline: 2px solid var(--color-primary);
    outline-offset: 1px;
}

.type-tile--active,
.type-tile--active:hover {
    border-color: var(--color-primary);
    background: color-mix(in oklab, var(--color-primary) 15%, var(--color-base-100));
    box-shadow: inset 0 0 0 1px var(--color-primary);
}

.type-tile__icon {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: none;
    width: 1.875rem;
    height: 1.875rem;
    border-radius: var(--radius-field);
    background: var(--color-base-200);
    color: var(--color-base-content);
    transition: background-color 0.2s ease;
}

.type-tile--active .type-tile__icon {
    background: var(--color-primary);
    color: var(--color-primary-content);
}
</style>
