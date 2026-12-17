<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { computed, onMounted, ref } from 'vue'
import DevelopedBy from '../components/DevelopedBy.vue'

defineProps({ demoAccess: Boolean })

const page = usePage()
const status = computed(() => page.props.flash?.status)
const form = useForm({ username: '', password: '' })
const userInput = ref(null)
const error = computed(() => form.errors.username || form.errors.password || '')

const submit = () => {
    form.transform((data) => ({ ...data, username: data.username.trim() }))
        .post('/login', { onFinish: () => form.reset('password') })
}

onMounted(() => userInput.value?.focus())
</script>

<template>
    <Head title="Ingreso" />
    <section class="login-screen">
        <form class="login-card" @submit.prevent="submit">
            <div class="login-brand">
                <h1><img class="brand-logo login-conecta-logo" src="/img/ivess-conecta.png" alt="IVESS CONECTA"></h1>
                <p>Acceso seguro a la plataforma de monitoreo</p>
            </div>
            <p v-if="status" class="form-status" role="status">{{ status }}</p>
            <label class="field"><span>Usuario o mail</span><input id="login-user" ref="userInput" v-model="form.username" type="text" autocomplete="username" required></label>
            <label class="field"><span>Contraseña</span><input id="login-password" v-model="form.password" type="password" autocomplete="current-password" required></label>
            <button class="login-button" type="submit" :disabled="form.processing">INGRESAR</button>
            <div class="login-error" role="alert">{{ error }}</div>
            <p class="login-link"><Link href="/olvide-contrasena">¿Olvidaste tu contraseña?</Link></p>
            <p v-if="demoAccess" class="login-help">Acceso demostrativo: usuario <b>admin</b> · contraseña <b>IVESS40</b></p>
        </form>
        <DevelopedBy />
    </section>
</template>
