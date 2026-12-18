<script setup>
// Gráfico de tendencia: rango de 1 h, 1 día, 7 días o 30 días, escala vertical según los datos visibles.
// Las horas sin datos (equipo caído) cortan la línea en lugar de inventar valores.
// Los tramos con el equipo detenido (encendido sin producir) se pintan en gris; produciendo, en su color.
// La barra de abajo corre la ventana hacia atrás (hasta 30 días): esos tramos se piden al servidor.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useFormat } from '../lib/format'

const props = defineProps({
    variable: { type: Object, required: true }, // { key, name, alertName, unit, decimals, chartColor }
    setpoint: { type: Number, required: true },
    setpointHigh: { type: Number, default: null }, // variables con rango: segunda línea (máximo)
    ranges: { type: Object, required: true },   // { '1h': { from, to, gap, series: { key: [[ms, valor, detenido], ...] } }, ... }
    plantCode: { type: String, required: true },
})

const { formatComma, formatDateTime, formatShort, formatClock } = useFormat()

const OPTIONS = [
    { key: '1h', label: '1 h', days: 0 },
    { key: '1d', label: '1 día', days: 1 },
    { key: '7d', label: '7 días', days: 7 },
    { key: '30d', label: '30 días', days: 30 },
]
const DAY = 86400000
const STOPPED_COLOR = '#91a5b5' // gris (--gray): equipo detenido

// days = 0 → última hora; 1 → 24 h (las dos con lecturas crudas); 2 a 30 → promedios horarios recortados.
const days = ref(1)
const title = computed(() => {
    if (end.value != null) return days.value === 0 ? '1 hora' : days.value === 1 ? '24 horas' : `${days.value} días`
    if (days.value === 0) return 'última hora'
    return days.value === 1 ? 'últimas 24 horas' : `últimos ${days.value} días`
})

// ── Desplazamiento: end = fin de la ventana (null = hasta ahora, con los datos que llegan por polling) ──
const HOUR = 3600000
const BACK = 30 * DAY
const end = ref(null)
const windowMs = computed(() => (days.value === 0 ? HOUR : days.value * DAY))
const nowMs = computed(() => props.ranges?.['1h']?.to ?? Date.now())
const maxOffset = computed(() => Math.max(0, BACK - windowMs.value))
const offset = computed(() => (end.value == null ? 0 : nowMs.value - end.value))
const panStep = computed(() => (days.value === 0 ? HOUR / 4 : days.value === 1 ? HOUR : DAY))
const fetched = ref(null) // { from, to, gap, points } del tramo pedido
const loading = ref(false)
const panLabel = computed(() => {
    if (end.value == null) return 'Hasta ahora'
    const to = end.value
    const from = to - windowMs.value
    return `${formatShort(from)} a ${formatShort(to)}`
})

let request = null
let fetchTimer
function moveTo(newOffset) {
    const o = clamp(Math.round(newOffset), 0, maxOffset.value)
    readout.value = defaultReadout
    if (o < panStep.value / 2) {
        end.value = null
        fetched.value = null
        loading.value = false
        request?.abort()
        render()
        return
    }
    end.value = nowMs.value - o
    clearTimeout(fetchTimer)
    loading.value = true
    fetchTimer = setTimeout(load, 200)
}

async function load() {
    request?.abort()
    const controller = (request = new AbortController())
    const to = end.value
    const from = to - windowMs.value
    try {
        const url = `/plantas/${encodeURIComponent(props.plantCode)}/grafico?variable=${props.variable.key}&from=${Math.round(from)}&to=${Math.round(to)}`
        const res = await fetch(url, { headers: { Accept: 'application/json' }, signal: controller.signal })
        if (!res.ok) throw new Error(res.status)
        fetched.value = await res.json()
    } catch (e) {
        if (e.name === 'AbortError') return
        fetched.value = { from, to, gap: HOUR, points: [] }
    }
    if (request === controller) loading.value = false
    render()
}

function currentRange() {
    if (end.value != null) {
        const f = fetched.value
        const from = end.value - windowMs.value
        return { from, to: end.value, gap: f?.gap ?? HOUR, series: { [props.variable.key]: f && f.to === end.value ? f.points : [] } }
    }
    if (days.value === 0) return props.ranges?.['1h']
    if (days.value === 1) return props.ranges?.['1d']
    const base = props.ranges?.['30d']
    if (!base) return null
    const from = base.to - days.value * DAY
    const series = {}
    for (const [key, points] of Object.entries(base.series)) series[key] = points.filter((p) => p[0] >= from)
    return { ...base, from, series }
}

const scroll = ref(null)
const svg = ref(null)
const readout = ref('')
const defaultReadout = `<span class="trend-key">● Cruce del setpoint.</span> <span class="trend-key-stopped">— ${props.variable.equipment ?? 'Equipo'} detenida.</span> Haga clic para consultar fecha, hora y valor.`
readout.value = defaultReadout

let geometry = null

const clamp = (value, min, max) => Math.min(max, Math.max(min, value))

// Escala vertical: datos visibles + setpoint, con un margen. Redondea a valores "lindos".
function scale(values, limits) {
    let min = Math.min(...limits, ...values)
    let max = Math.max(...limits, ...values)
    const span = max - min || Math.max(Math.abs(max) * 0.1, 1)
    const positive = min >= 0
    min -= span * 0.1
    max += span * 0.1
    if (positive) min = Math.max(0, min) // sin valores negativos, la escala no baja de 0
    const step = 10 ** Math.floor(Math.log10(max - min)) / 2
    return { min: Math.floor(min / step) * step, max: Math.ceil(max / step) * step }
}

function render() {
    const el = scroll.value
    if (!el || !svg.value) return

    const r = currentRange()
    if (!r) return
    const points = r.series[props.variable.key] || []
    const decimals = props.variable.decimals
    const unit = props.variable.unit
    const setpoint = props.setpoint
    const limits = props.setpointHigh != null ? [setpoint, props.setpointHigh] : [setpoint]
    const { min, max } = scale(points.map((p) => p[1]), limits)

    const width = Math.max(320, el.clientWidth || 720)
    const left = 52, right = 20, top = 18, plotHeight = 170, plotWidth = width - left - right
    const x = (t) => left + ((t - r.from) / (r.to - r.from)) * plotWidth
    const y = (value) => top + ((max - clamp(value, min, max)) / (max - min)) * plotHeight
    const timeLabel = days.value <= 1 ? (t) => formatClock(t).slice(0, 5) : formatShort

    let markup = ''
    ;[0, 0.5, 1].forEach((f) => {
        const yy = top + f * plotHeight
        const value = max - f * (max - min)
        markup += `<line class="trend-grid" x1="${left}" y1="${yy}" x2="${width - right}" y2="${yy}"/><text class="trend-axis" x="4" y="${yy + 4}">${formatComma(value, decimals)}</text>`
    })
    const ticks = width < 600 ? 3 : 6
    for (let i = 0; i < ticks; i++) {
        const t = r.from + ((r.to - r.from) * i) / ticks
        const xx = x(t)
        markup += `<line class="trend-grid" x1="${xx}" y1="${top}" x2="${xx}" y2="${top + plotHeight}"/><text class="trend-axis" x="${xx + 4}" y="${top + plotHeight + 25}">${timeLabel(t)}</text>`
    }

    // Tramos continuos: se corta donde hay un hueco mayor al esperado. Donde el equipo pasa de producir
    // a detenido (o al revés) empieza otro tramo de otro color, unido al anterior para que no quede un hueco.
    const segments = []
    let segment = null
    points.forEach((p, i) => {
        const xy = `${x(p[0]).toFixed(1)},${y(p[1]).toFixed(1)}`
        const stopped = !!p[2]
        const gap = i > 0 && p[0] - points[i - 1][0] > r.gap
        if (!segment || gap || segment.stopped !== stopped) {
            if (segment) segments.push(segment)
            const prev = segment && !gap ? segment.points[segment.points.length - 1] : null
            segment = { stopped, points: prev ? [prev] : [] }
        }
        segment.points.push(xy)
    })
    if (segment) segments.push(segment)

    const crossings = []
    for (const limit of limits) {
        for (let i = 1; i < points.length; i++) {
            const [ta, a] = points[i - 1]
            const [tb, b] = points[i]
            if (tb - ta > r.gap) continue
            if ((a < limit && b >= limit) || (a >= limit && b < limit)) {
                const t = ta + (tb - ta) * ((limit - a) / (b - a))
                crossings.push({ cx: x(t), cy: y(limit), time: t, limit })
            }
        }
    }
    const label = (limit) => (limits.length > 1 ? (limit === setpoint ? 'MÍNIMO' : 'MÁXIMO') : 'SETPOINT')

    const color = props.variable.chartColor
    const key = props.variable.key
    markup += limits.map((limit) => {
        const ly = y(limit)
        return `<line class="trend-setpoint" x1="${left}" y1="${ly}" x2="${width - right}" y2="${ly}"/>`
            + `<text class="trend-setpoint-label" x="${left + 8}" y="${Math.max(13, ly - 6)}">${label(limit)} ${formatComma(limit, decimals)} ${unit}</text>`
    }).join('')
        + segments.map((s) => {
            const c = s.stopped ? STOPPED_COLOR : color
            return s.points.length === 1
                ? `<circle cx="${s.points[0].split(',')[0]}" cy="${s.points[0].split(',')[1]}" r="2" fill="${c}"/>`
                : `<polyline class="trend-path" stroke="${c}" points="${s.points.join(' ')}"/>`
        }).join('')
        + crossings.map((p) => `<circle class="trend-milestone" cx="${p.cx}" cy="${p.cy}" r="5"><title>${formatDateTime(p.time)} · cruce del ${label(p.limit).toLowerCase()} · ${formatComma(p.limit, decimals)} ${unit}</title></circle>`).join('')
        + (points.length ? '' : `<text class="trend-axis" x="${left + plotWidth / 2}" y="${top + plotHeight * 0.3}" text-anchor="middle">${loading.value ? 'Cargando…' : 'Sin datos en este período'}</text>`)
        + `<line id="${key}-guide" x1="0" y1="${top}" x2="0" y2="${top + plotHeight}" stroke="#183651" stroke-width="1" opacity="0"/>`
        + `<circle id="${key}-selected" class="trend-selected" cx="0" cy="0" r="5" opacity="0"/>`
        + `<rect class="trend-hit" x="${left}" y="${top}" width="${plotWidth}" height="${plotHeight}"/>`

    svg.value.setAttribute('viewBox', `0 0 ${width} 230`)
    svg.value.style.width = `${width}px`
    svg.value.innerHTML = markup
    geometry = { width, left, plotWidth, points, r, x, y, decimals, unit }
}

function onSvgClick(event) {
    if (!geometry || !event.target.classList?.contains('trend-hit')) return
    const { width, left, plotWidth, points, r, x, y, decimals, unit } = geometry
    const rect = svg.value.getBoundingClientRect()
    const clickX = (event.clientX - rect.left) * (width / rect.width)
    const t = r.from + clamp((clickX - left) / plotWidth, 0, 1) * (r.to - r.from)
    const key = props.variable.key
    const guide = svg.value.querySelector(`#${key}-guide`)
    const marker = svg.value.querySelector(`#${key}-selected`)

    // Punto más cercano al clic; si está lejos (hueco), "sin datos".
    let nearest = null
    for (const p of points) {
        if (!nearest || Math.abs(p[0] - t) < Math.abs(nearest[0] - t)) nearest = p
    }
    selectedAt = t
    const xx = nearest && Math.abs(nearest[0] - t) <= r.gap ? x(nearest[0]) : clickX
    guide.setAttribute('x1', xx)
    guide.setAttribute('x2', xx)
    guide.setAttribute('opacity', '1')
    if (!nearest || Math.abs(nearest[0] - t) > r.gap) {
        marker.setAttribute('opacity', '0')
        readout.value = `<strong>${formatDateTime(t)}</strong> · Sin datos`
        return
    }
    marker.setAttribute('cx', xx)
    marker.setAttribute('cy', y(nearest[1]))
    marker.setAttribute('opacity', '1')
    const stopped = nearest[2] ? ` · <span class="trend-key-stopped">${props.variable.equipment ?? 'Equipo'} detenida</span>` : ''
    readout.value = `<strong>${formatDateTime(nearest[0])}</strong> · ${formatComma(nearest[1], decimals)} ${unit}${stopped}`
}

// Al achicar la ventana después de hacer clic en un punto, la nueva queda centrada en ese momento
// (p. ej. clic en un pico de ayer y "1 h" muestra esa hora). Si no, se conserva el fin de la ventana.
let selectedAt = null
function setDays(value) {
    const previous = windowMs.value
    days.value = Number(value)
    readout.value = defaultReadout
    const keepEnd = end.value ?? nowMs.value
    const center = selectedAt != null && windowMs.value < previous ? selectedAt + windowMs.value / 2 : keepEnd
    selectedAt = null
    if (center >= nowMs.value - panStep.value / 2 && end.value == null) {
        render()
        return
    }
    moveTo(nowMs.value - center)
}

let resizeTimer
const onResize = () => {
    clearTimeout(resizeTimer)
    resizeTimer = setTimeout(render, 120)
}

onMounted(() => {
    nextTick(render)
    window.addEventListener('resize', onResize, { passive: true })
})
onBeforeUnmount(() => {
    window.removeEventListener('resize', onResize)
    clearTimeout(resizeTimer)
    clearTimeout(fetchTimer)
    request?.abort()
})

// Datos nuevos del polling o setpoint cambiado: se redibuja manteniendo el rango elegido.
watch(() => [props.ranges, props.setpoint, props.setpointHigh], render)
</script>

<template>
    <article class="panel trend-panel" :data-chart="variable.key">
        <div class="panel-head">
            <div><h3>{{ variable.name }}</h3><span>Histórico de {{ title }} · {{ variable.unit }}</span></div>
            <div class="trend-range">
                <label class="trend-days">
                    <span>{{ days === 0 ? '1 h' : `${days} ${days === 1 ? 'día' : 'días'}` }}</span>
                    <input type="range" min="1" max="30" step="1" :value="Math.max(1, days)" aria-label="Días a mostrar" @input="setDays($event.target.value)">
                </label>
                <div class="trend-controls">
                    <button v-for="o in OPTIONS" :key="o.key" type="button" :class="{ active: days === o.days }" @click="setDays(o.days)">{{ o.label }}</button>
                </div>
            </div>
        </div>
        <div ref="scroll" class="trend-scroll">
            <svg ref="svg" class="trend-svg" role="img" :aria-label="`Histórico de ${variable.alertName.toLowerCase()}`" @click="onSvgClick"></svg>
        </div>
        <div v-if="maxOffset > 0" class="trend-panbar">
            <button type="button" class="trend-pan-step" :disabled="offset >= maxOffset" aria-label="Más atrás" @click="moveTo(offset + panStep)">‹</button>
            <input class="trend-pan" type="range" min="0" :max="maxOffset" :step="panStep" :value="maxOffset - offset" aria-label="Desplazar el período" @input="moveTo(maxOffset - Number($event.target.value))">
            <button type="button" class="trend-pan-step" :disabled="end == null" aria-label="Más adelante" @click="moveTo(offset - panStep)">›</button>
            <span class="trend-pan-label">{{ panLabel }}</span>
            <button v-if="end != null" type="button" class="trend-pan-now" @click="moveTo(0)">Ahora</button>
        </div>
        <div class="trend-readout" aria-live="polite" v-html="readout"></div>
    </article>
</template>
