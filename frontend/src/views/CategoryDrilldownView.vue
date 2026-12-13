<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import { apiBaseUrl, apiFetch } from '@/lib/api'
import { useAuthStore } from '@/stores/auth'

interface DrilldownResponse {
  category: { id: number; name: string; color: string | null; category_type: string } | null
  summary: {
    total: string
    count: number
    months_with_bookings: number
    average_per_month: string
  }
  subcategories: Array<{ id: number; name: string }>
  years: Array<{
    year: number
    total: string
    count: number
    subcategories: Record<string, string>
  }>
  months: Array<{ year: number; values: string[] }>
  top_counterparties: Array<{ name: string; total: string; count: number }>
}

interface TransactionRow {
  id: number
  booking_date: string
  account_name: string | null
  counterparty_name: string | null
  description: string | null
  group_name: string | null
  subcategory_id: number | null
  subcategory_name: string | null
  amount: number
}

const DIRECT_KEY = 'direct'
const SEGMENT_COLORS = ['#6366f1', '#f59e0b', '#10b981', '#ef4444', '#06b6d4', '#8b5cf6', '#ec4899', '#84cc16']
const MONTH_LABELS = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez']
const TRANSACTION_LIMIT = 300

const route = useRoute()
const authStore = useAuthStore()
const categoryId = computed(() => Number(route.params.categoryId))

const data = ref<DrilldownResponse | null>(null)
const transactions = ref<TransactionRow[]>([])
const transactionTotal = ref('0.00')
const availableYears = ref<number[]>([])
const loading = ref(false)
const exporting = ref(false)
const error = ref('')

const preset = ref<'all' | 'last12' | 'custom' | number>('all')
const dateFrom = ref('')
const dateTo = ref('')
const subcategoryId = ref<number | null>(null)
const minAmount = ref('')
const maxAmount = ref('')
const searchQuery = ref('')

function isoDate(date: Date): string {
  return date.toISOString().slice(0, 10)
}

// Voreinstellungen setzen nur die Datumsfelder; danach bleiben sie frei editierbar.
watch(preset, (value) => {
  if (value === 'all') {
    dateFrom.value = ''
    dateTo.value = ''
  } else if (value === 'last12') {
    const today = new Date()
    const yearAgo = new Date(today)
    yearAgo.setFullYear(today.getFullYear() - 1)
    dateFrom.value = isoDate(yearAgo)
    dateTo.value = isoDate(today)
  } else if (typeof value === 'number') {
    dateFrom.value = `${value}-01-01`
    dateTo.value = `${value}-12-31`
  }
})

function buildParams(): URLSearchParams {
  const params = new URLSearchParams()

  if (dateFrom.value) params.set('from', dateFrom.value)
  if (dateTo.value) params.set('to', dateTo.value)
  if (subcategoryId.value !== null) params.set('subcategory_id', String(subcategoryId.value))
  if (minAmount.value.trim()) params.set('min_amount', minAmount.value.trim().replace(',', '.'))
  if (maxAmount.value.trim()) params.set('max_amount', maxAmount.value.trim().replace(',', '.'))
  if (searchQuery.value.trim()) params.set('query', searchQuery.value.trim())

  return params
}

async function loadData(): Promise<void> {
  if (!Number.isFinite(categoryId.value)) {
    error.value = 'Ungültige Kategorie.'
    return
  }

  loading.value = true
  error.value = ''

  try {
    const params = buildParams().toString()
    const suffix = params ? `?${params}` : ''

    const [drilldown, rows] = await Promise.all([
      apiFetch<DrilldownResponse>(`/api/analysis/categories/${categoryId.value}${suffix}`, {}, authStore.token),
      apiFetch<{ transactions: TransactionRow[]; summary: { total: string; count: number } }>(
        `/api/analysis/categories/${categoryId.value}/transactions${suffix}`,
        {},
        authStore.token,
      ),
    ])

    data.value = drilldown
    transactions.value = rows.transactions
    transactionTotal.value = rows.summary.total

    // Die Jahresauswahl kommt aus der ersten ungefilterten Antwort und bleibt danach stabil.
    if (availableYears.value.length === 0 && params === '') {
      availableYears.value = drilldown.years.map((year) => year.year)
    }
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Auswertung konnte nicht geladen werden.'
  } finally {
    loading.value = false
  }
}

let debounceTimer: number | undefined

function scheduleLoad(): void {
  window.clearTimeout(debounceTimer)
  debounceTimer = window.setTimeout(loadData, 250)
}

watch([dateFrom, dateTo, subcategoryId], scheduleLoad)
watch([minAmount, maxAmount, searchQuery], scheduleLoad)
watch(categoryId, () => {
  subcategoryId.value = null
  availableYears.value = []
  loadData()
})

onMounted(loadData)

function resetFilters(): void {
  preset.value = 'all'
  subcategoryId.value = null
  minAmount.value = ''
  maxAmount.value = ''
  searchQuery.value = ''
}

function formatMoney(amount: number | string): string {
  return new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' }).format(Number(amount))
}

function formatDate(date: string): string {
  return new Intl.DateTimeFormat('de-DE').format(new Date(`${date}T00:00:00`))
}

const subcategoryNames = computed<Record<string, string>>(() => {
  const names: Record<string, string> = { [DIRECT_KEY]: 'Direkt (ohne Unterkategorie)' }

  for (const sub of data.value?.subcategories ?? []) {
    names[String(sub.id)] = sub.name
  }

  return names
})

const segmentKeys = computed(() => {
  const keys = new Set<string>()

  for (const year of data.value?.years ?? []) {
    Object.keys(year.subcategories).forEach((key) => keys.add(key))
  }

  return Array.from(keys).sort((left, right) => {
    if (left === DIRECT_KEY) return 1
    if (right === DIRECT_KEY) return -1
    return (subcategoryNames.value[left] ?? '').localeCompare(subcategoryNames.value[right] ?? '', 'de')
  })
})

function segmentColor(key: string): string {
  if (key === DIRECT_KEY) return '#94a3b8'
  const index = segmentKeys.value.indexOf(key)
  return SEGMENT_COLORS[index % SEGMENT_COLORS.length] ?? '#6366f1'
}

const maxYearTotal = computed(() => Math.max(1, ...(data.value?.years ?? []).map((year) => Number(year.total))))

const yearRows = computed(() =>
  (data.value?.years ?? []).map((year, index, all) => {
    const previous = index > 0 ? Number(all[index - 1]?.total ?? 0) : null
    const current = Number(year.total)
    const monthsWithValues =
      (data.value?.months ?? []).find((row) => row.year === year.year)?.values.filter((value) => Number(value) > 0).length ?? 0

    return {
      ...year,
      delta: previous && previous > 0 ? ((current - previous) / previous) * 100 : null,
      averagePerMonth: monthsWithValues > 0 ? current / monthsWithValues : 0,
    }
  }),
)

const maxMonthValue = computed(() => Math.max(1, ...(data.value?.months ?? []).flatMap((row) => row.values.map(Number))))

function heatStyle(value: string): Record<string, string> {
  const intensity = Math.min(1, Number(value) / maxMonthValue.value)

  if (intensity <= 0) {
    return {}
  }

  return {
    background: `color-mix(in srgb, var(--color-accent-strong) ${Math.round(intensity * 85) + 10}%, transparent)`,
  }
}

const maxCounterpartyTotal = computed(() =>
  Math.max(1, ...(data.value?.top_counterparties ?? []).map((entry) => Number(entry.total))),
)

const visibleTransactions = computed(() => transactions.value.slice(0, TRANSACTION_LIMIT))

async function exportCsv(): Promise<void> {
  exporting.value = true
  error.value = ''

  try {
    const params = buildParams().toString()
    const response = await fetch(
      `${apiBaseUrl}/api/analysis/categories/${categoryId.value}/export${params ? `?${params}` : ''}`,
      {
        headers: {
          Accept: 'text/csv',
          Authorization: `Bearer ${authStore.token}`,
        },
      },
    )

    if (!response.ok) {
      throw new Error('Export fehlgeschlagen.')
    }

    const disposition = response.headers.get('content-disposition') ?? ''
    const fileName = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? 'ausgaben.csv'
    const url = URL.createObjectURL(await response.blob())
    const link = document.createElement('a')

    link.href = url
    link.download = fileName
    link.click()
    URL.revokeObjectURL(url)
  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Export fehlgeschlagen.'
  } finally {
    exporting.value = false
  }
}
</script>

<template>
  <section class="stack drilldown">
    <article class="card drilldown-header">
      <div class="drilldown-header__title">
        <RouterLink class="back-link" :to="{ name: 'analysis' }">← Auswertung</RouterLink>
        <p class="eyebrow">Kategorie-Drilldown</p>
        <h2>{{ data?.category?.name ?? 'Kategorie' }}</h2>
      </div>
      <button class="primary-button" type="button" :disabled="exporting || !data" @click="exportCsv">
        {{ exporting ? 'Exportiere…' : 'Gefilterte Buchungen als CSV' }}
      </button>
    </article>

    <article class="card filter-panel">
      <div class="filter-grid">
        <label>
          <span>Zeitraum</span>
          <select v-model="preset">
            <option value="all">Alle Jahre</option>
            <option value="last12">Letzte 12 Monate</option>
            <option v-for="year in [...availableYears].sort((a, b) => b - a)" :key="year" :value="year">
              {{ year }}
            </option>
            <option value="custom">Eigener Zeitraum</option>
          </select>
        </label>
        <label>
          <span>Von</span>
          <input v-model="dateFrom" type="date" />
        </label>
        <label>
          <span>Bis</span>
          <input v-model="dateTo" type="date" />
        </label>
        <label>
          <span>Betrag von / bis (€)</span>
          <div class="amount-range">
            <input v-model="minAmount" type="text" inputmode="decimal" placeholder="min" />
            <input v-model="maxAmount" type="text" inputmode="decimal" placeholder="max" />
          </div>
        </label>
        <label class="filter-grid__wide">
          <span>Gegenpartei oder Verwendungszweck</span>
          <input v-model="searchQuery" type="search" placeholder="z. B. Werkstatt oder Deseo" />
        </label>
      </div>

      <div v-if="data?.subcategories.length" class="chip-row">
        <button
          type="button"
          class="filter-button"
          :class="{ active: subcategoryId === null }"
          @click="subcategoryId = null"
        >
          Alle Unterkategorien
        </button>
        <button
          v-for="sub in data.subcategories"
          :key="sub.id"
          type="button"
          class="filter-button"
          :class="{ active: subcategoryId === sub.id }"
          @click="subcategoryId = subcategoryId === sub.id ? null : sub.id"
        >
          {{ sub.name }}
        </button>
      </div>

      <div class="filter-footer">
        <span v-if="loading" class="muted">Lade…</span>
        <button type="button" class="link-button" @click="resetFilters">Filter zurücksetzen</button>
      </div>
    </article>

    <p v-if="error" class="error-note">{{ error }}</p>

    <template v-if="data">
      <section class="kpi-row">
        <article class="card kpi">
          <span class="muted">Summe</span>
          <strong class="negative">{{ formatMoney(data.summary.total) }}</strong>
        </article>
        <article class="card kpi">
          <span class="muted">Buchungen</span>
          <strong>{{ data.summary.count }}</strong>
        </article>
        <article class="card kpi">
          <span class="muted">Ø pro Monat (mit Buchungen)</span>
          <strong>{{ formatMoney(data.summary.average_per_month) }}</strong>
          <small class="muted">über {{ data.summary.months_with_bookings }} Monate</small>
        </article>
      </section>

      <article class="card">
        <div class="section-title">
          <h3>Jahresübersicht</h3>
          <div class="legend">
            <span v-for="key in segmentKeys" :key="key" class="legend__item">
              <i :style="{ background: segmentColor(key) }" />{{ subcategoryNames[key] ?? key }}
            </span>
          </div>
        </div>

        <p v-if="!yearRows.length" class="muted">Keine Buchungen im gewählten Filter.</p>

        <table v-else class="year-table">
          <thead>
            <tr>
              <th>Jahr</th>
              <th class="num">Summe</th>
              <th class="num">Δ Vorjahr</th>
              <th class="num">Ø pro Monat</th>
              <th class="num">Buchungen</th>
              <th>Verlauf nach Unterkategorie</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in yearRows" :key="row.year">
              <td><strong>{{ row.year }}</strong></td>
              <td class="num">{{ formatMoney(row.total) }}</td>
              <td class="num">
                <span v-if="row.delta !== null" :class="row.delta > 0 ? 'negative' : 'positive'">
                  {{ row.delta > 0 ? '+' : '' }}{{ row.delta.toFixed(0) }} %
                </span>
                <span v-else class="muted">–</span>
              </td>
              <td class="num">{{ formatMoney(row.averagePerMonth) }}</td>
              <td class="num">{{ row.count }}</td>
              <td>
                <div class="stacked-bar" :style="{ width: `${(Number(row.total) / maxYearTotal) * 100}%` }">
                  <span
                    v-for="key in segmentKeys"
                    v-show="Number(row.subcategories[key] ?? 0) > 0"
                    :key="key"
                    class="stacked-bar__segment"
                    :style="{
                      background: segmentColor(key),
                      flexGrow: Number(row.subcategories[key] ?? 0),
                    }"
                    :title="`${subcategoryNames[key] ?? key}: ${formatMoney(row.subcategories[key] ?? 0)}`"
                  />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </article>

      <article class="card">
        <div class="section-title">
          <h3>Monatsübersicht</h3>
          <span class="muted">dunkler = höhere Ausgaben</span>
        </div>
        <div class="heatmap">
          <div class="heatmap__head" />
          <div v-for="label in MONTH_LABELS" :key="label" class="heatmap__head">{{ label }}</div>
          <template v-for="row in data.months" :key="row.year">
            <div class="heatmap__year">{{ row.year }}</div>
            <div
              v-for="(value, index) in row.values"
              :key="index"
              class="heatmap__cell"
              :style="heatStyle(value)"
              :title="`${MONTH_LABELS[index]} ${row.year}: ${formatMoney(value)}`"
            >
              <span v-if="Number(value) > 0">{{ Math.round(Number(value)) }}</span>
            </div>
          </template>
        </div>
      </article>

      <div class="two-column">
        <article class="card">
          <div class="section-title">
            <h3>Größte Gegenparteien</h3>
          </div>
          <ul class="counterparty-list">
            <li v-for="entry in data.top_counterparties" :key="entry.name">
              <div class="counterparty-list__head">
                <span>{{ entry.name }}</span>
                <strong>{{ formatMoney(entry.total) }}</strong>
              </div>
              <div class="counterparty-list__bar">
                <i :style="{ width: `${(Number(entry.total) / maxCounterpartyTotal) * 100}%` }" />
              </div>
              <small class="muted">{{ entry.count }} Buchungen</small>
            </li>
          </ul>
        </article>

        <article class="card">
          <div class="section-title">
            <h3>Buchungen</h3>
            <span class="muted">{{ transactions.length }} Treffer · {{ formatMoney(transactionTotal) }}</span>
          </div>
          <p v-if="!transactions.length" class="muted">Keine Buchungen für diesen Filter.</p>
          <div v-else class="booking-list">
            <div v-for="row in visibleTransactions" :key="row.id" class="booking-row">
              <div>
                <strong>{{ row.counterparty_name || row.description || 'Buchung' }}</strong>
                <small class="muted">
                  {{ formatDate(row.booking_date) }} · {{ row.account_name }}
                  <span v-if="row.subcategory_name" class="chip">{{ row.subcategory_name }}</span>
                </small>
              </div>
              <span class="num negative">{{ formatMoney(Math.abs(row.amount)) }}</span>
            </div>
            <p v-if="transactions.length > TRANSACTION_LIMIT" class="muted">
              Die ersten {{ TRANSACTION_LIMIT }} Buchungen werden angezeigt, der CSV-Export enthält alle {{ transactions.length }}.
            </p>
          </div>
        </article>
      </div>
    </template>
  </section>
</template>

<style scoped>
.drilldown-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  gap: 1rem;
  flex-wrap: wrap;
}

.drilldown-header h2 {
  margin: 0;
}

.back-link {
  color: var(--color-accent-strong);
  font-size: 0.9rem;
  text-decoration: none;
}

.filter-panel {
  display: grid;
  gap: 0.9rem;
}

.filter-grid {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
}

.filter-grid label {
  display: grid;
  gap: 0.3rem;
  font-size: 0.85rem;
}

.filter-grid input,
.filter-grid select {
  border: 1px solid var(--color-border);
  border-radius: 10px;
  background: var(--color-surface-strong);
  color: var(--color-text);
  padding: 0.5rem 0.6rem;
  min-width: 0;
}

.filter-grid__wide {
  grid-column: span 2;
}

.amount-range {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.4rem;
}

.chip-row,
.legend {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.filter-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 0.85rem;
}

.link-button {
  border: none;
  background: none;
  color: var(--color-accent-strong);
  cursor: pointer;
  padding: 0;
}

.kpi-row {
  display: grid;
  gap: 1rem;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
}

.kpi {
  display: grid;
  gap: 0.3rem;
}

.kpi strong {
  font-size: 1.4rem;
}

.section-title {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: 0.75rem;
  flex-wrap: wrap;
  margin-bottom: 0.75rem;
}

.section-title h3 {
  margin: 0;
}

.legend__item {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  font-size: 0.8rem;
}

.legend__item i {
  width: 0.7rem;
  height: 0.7rem;
  border-radius: 3px;
  display: inline-block;
}

.year-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.9rem;
}

.year-table th,
.year-table td {
  padding: 0.5rem 0.4rem;
  border-bottom: 1px solid var(--color-border);
  text-align: left;
  vertical-align: middle;
}

.num {
  text-align: right;
  white-space: nowrap;
}

.stacked-bar {
  display: flex;
  height: 0.9rem;
  min-width: 4px;
  border-radius: 6px;
  overflow: hidden;
  background: var(--color-background-mute);
}

.stacked-bar__segment {
  display: block;
  min-width: 2px;
}

.heatmap {
  display: grid;
  grid-template-columns: 56px repeat(12, minmax(0, 1fr));
  gap: 4px;
  font-size: 0.8rem;
}

.heatmap__head,
.heatmap__year {
  display: flex;
  align-items: center;
  color: var(--color-text-muted, #64748b);
}

.heatmap__head {
  justify-content: center;
}

.heatmap__cell {
  border-radius: 6px;
  min-height: 2.2rem;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--color-border);
  font-size: 0.72rem;
}

.two-column {
  display: grid;
  gap: 1rem;
  grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
  align-items: start;
}

.counterparty-list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: grid;
  gap: 0.75rem;
}

.counterparty-list__head {
  display: flex;
  justify-content: space-between;
  gap: 0.5rem;
  font-size: 0.9rem;
}

.counterparty-list__bar {
  height: 0.4rem;
  background: var(--color-background-mute);
  border-radius: 6px;
  overflow: hidden;
  margin: 0.25rem 0;
}

.counterparty-list__bar i {
  display: block;
  height: 100%;
  background: linear-gradient(90deg, #6366f1, #f59e0b);
}

.booking-list {
  display: grid;
  max-height: 520px;
  overflow-y: auto;
}

.booking-row {
  display: flex;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.5rem 0;
  border-bottom: 1px solid var(--color-border);
}

.booking-row small {
  display: block;
}

.chip {
  display: inline-block;
  margin-left: 0.4rem;
  padding: 0.1rem 0.45rem;
  border-radius: 999px;
  background: var(--color-background-mute);
  font-size: 0.72rem;
  font-weight: 700;
}

.error-note {
  color: #dc2626;
}

@media (max-width: 720px) {
  .filter-grid__wide {
    grid-column: span 1;
  }
}
</style>
