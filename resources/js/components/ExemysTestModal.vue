<script setup>
// Consulta en vivo a la API de Exemys (equivale a `php artisan exemys:fetch`).
import { onBeforeUnmount, onMounted, ref } from 'vue'

const props = defineProps({ plant: Object })
const emit = defineEmits(['close'])

const loading = ref(false)
const data = ref(null)
const error = ref('')

async function load() {
    loading.value = true
    error.value = ''
    try {
        const res = await fetch(`/plantas/${props.plant.code}/exemys`, { headers: { Accept: 'application/json' } })
        const body = await res.json().catch(() => ({}))
        if (!res.ok) throw new Error(body.error || body.message || `HTTP ${res.status}`)
        data.value = body
    } catch (e) {
        error.value = e.message
    } finally {
        loading.value = false
    }
}

// Envío manual de los límites de la web a los canales de escritura del módulo (pantalla local).
const sending = ref(false)
const writes = ref(null)

const xsrf = () => decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.slice(11) ?? '')

async function sendLimits() {
    if (!data.value?.online && !confirm('El módulo figura desconectado. ¿Enviar igual?')) return
    sending.value = true
    error.value = ''
    writes.value = null
    try {
        const res = await fetch(`/plantas/${props.plant.code}/exemys/limites`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
        })
        const body = await res.json().catch(() => ({}))
        if (!res.ok) throw new Error(body.error || body.message || `HTTP ${res.status}`)
        writes.value = body.writes
        await load()
    } catch (e) {
        error.value = e.message
    } finally {
        sending.value = false
    }
}

const differs = (row) => row.web !== null && (row.module === null || Math.abs(row.web - row.module) > 1e-6)

const onKey = (event) => {
    if (event.key === 'Escape') emit('close')
}
onMounted(() => {
    document.addEventListener('keydown', onKey)
    load()
})
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))
</script>

<template>
    <section class="modal-layer" @click.self="emit('close')">
        <div class="modal">
            <div class="modal-top">
                <h2>Exemys · {{ data?.desc ?? '' }}</h2>
                <button class="modal-close" type="button" aria-label="Cerrar" @click="emit('close')">×</button>
            </div>

            <div v-if="error" class="form-errors" role="alert"><p>{{ error }}</p></div>

            <template v-if="data">
                <p class="exemys-meta">
                    <span :style="{ color: data.online ? 'var(--green)' : 'var(--red)' }">{{ data.online ? 'En línea' : 'Desconectado' }}</span>
                    · último reporte hace {{ data.last_report }}
                </p>
                <table class="events-table exemys-table">
                    <thead><tr><th>Canal</th><th>Valor</th></tr></thead>
                    <tbody>
                        <tr v-for="io in data.ios" :key="io.id">
                            <td>{{ io.desc }}</td>
                            <td><b>{{ io.value ?? '—' }}</b> {{ io.unit }}</td>
                        </tr>
                    </tbody>
                </table>

                <template v-if="data.limits?.length">
                    <h3 class="exemys-subtitle">Límites → pantalla local</h3>
                    <p class="exemys-meta">
                        Envío automático: <b>{{ data.auto_write ? 'activado' : 'desactivado' }}</b>
                    </p>
                    <table class="events-table exemys-table">
                        <thead><tr><th>Canal</th><th>Límite</th><th>Web</th><th>Módulo</th></tr></thead>
                        <tbody>
                            <tr v-for="row in data.limits" :key="row.channel">
                                <td>{{ row.channel }}</td>
                                <td>{{ row.label }}</td>
                                <td><b>{{ row.web ?? '—' }}</b></td>
                                <td :style="{ color: differs(row) ? 'var(--red)' : 'var(--green)' }"><b>{{ row.module ?? '—' }}</b></td>
                            </tr>
                        </tbody>
                    </table>
                    <ul v-if="writes" class="exemys-writes">
                        <li v-for="w in writes" :key="w.channel" :style="{ color: w.error ? 'var(--red)' : 'var(--green)' }">
                            {{ w.channel }} = {{ w.value }}: {{ w.error ?? 'enviado' }}
                        </li>
                    </ul>
                </template>
            </template>
            <p v-else-if="loading" class="exemys-meta">Consultando…</p>

            <button class="save-button" type="button" :disabled="loading || sending" @click="load">ACTUALIZAR</button>
            <button v-if="data?.limits?.length" class="save-button" type="button" :disabled="loading || sending" @click="sendLimits">
                {{ sending ? 'ENVIANDO…' : 'ENVIAR LÍMITES AL MÓDULO' }}
            </button>
        </div>
    </section>
</template>
