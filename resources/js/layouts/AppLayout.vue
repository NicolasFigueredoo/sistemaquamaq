<script setup>
import { router } from '@inertiajs/vue3'
import DevelopedBy from '../components/DevelopedBy.vue'

defineProps({
    subtitle: { type: String, required: true },
})

const logout = () => router.post('/logout')
</script>

<template>
    <div class="app">
        <header class="topbar">
            <div class="brand">
                <h1><img class="brand-logo conecta-logo" src="/img/ivess-conecta.png" alt="IVESS CONECTA"></h1>
                <p id="subtitle">{{ subtitle }}</p>
            </div>
            <div class="top-actions">
                <button type="button" @click="router.visit('/perfil')">MI PERFIL</button>
                <button type="button" @click="logout">SALIR</button>
            </div>
        </header>
        <main>
            <slot />
        </main>
        <DevelopedBy />
    </div>
</template>
