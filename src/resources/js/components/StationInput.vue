<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    modelValue: { type: [String, Number], default: '' },
    label: { type: String, default: 'Станция' },
});
const emit = defineEmits(['update:modelValue']);

const text = ref(String(props.modelValue ?? ''));
const suggestions = ref([]);
const open = ref(false);
const status = ref(null);     // null | 'ok' | 'bad'
const resolved = ref(null);   // station name when valid
let timer = null;

watch(() => props.modelValue, (v) => {
    if (String(v ?? '') !== text.value) { text.value = String(v ?? ''); maybeValidate(); }
});

function onInput() {
    emit('update:modelValue', text.value);
    status.value = null; resolved.value = null;
    clearTimeout(timer);
    timer = setTimeout(query, 200);
}

async function query() {
    const q = text.value.trim();
    if (q.length < 2) { suggestions.value = []; open.value = false; return; }
    const r = await fetch(`/api/tariff/stations/search?q=${encodeURIComponent(q)}`);
    const j = await r.json();
    suggestions.value = j.stations ?? [];
    open.value = suggestions.value.length > 0;
    maybeValidate();
}

async function maybeValidate() {
    const d = text.value.replace(/\D/g, '');
    if (d.length === 6) {
        const r = await fetch(`/api/tariff/stations/${d}/check`);
        const j = await r.json();
        status.value = (j.check_digit_valid && j.in_atlas) ? 'ok' : 'bad';
        resolved.value = j.name ?? null;
    }
}

function pick(s) {
    text.value = String(s.esr);
    emit('update:modelValue', text.value);
    open.value = false;
    status.value = 'ok';
    resolved.value = s.name;
}
</script>

<template>
    <label class="si">
        <span>{{ label }}</span>
        <div class="si-box">
            <input
                v-model="text" @input="onInput" @focus="open = suggestions.length > 0"
                @blur="setTimeout(() => open = false, 150)"
                placeholder="код ЕСР или название станции"
                :class="{ ok: status === 'ok', bad: status === 'bad' }" />
            <span v-if="status === 'ok' && resolved" class="badge ok">✓ {{ resolved }}</span>
            <span v-else-if="status === 'bad'" class="badge bad">✗ нет в атласе</span>
            <ul v-if="open" class="si-list">
                <li v-for="s in suggestions" :key="s.esr" @mousedown.prevent="pick(s)">
                    <b>{{ s.esr }}</b> {{ s.name }}<span v-if="s.city" class="city"> · {{ s.city }}</span>
                </li>
            </ul>
        </div>
    </label>
</template>

<style scoped>
.si { display: flex; flex-direction: column; gap: .35rem; font-weight: 600; color: #334; }
.si-box { position: relative; }
input { width: 100%; box-sizing: border-box; padding: .55rem .7rem; border: 1px solid #cdd; border-radius: 8px; font-size: 1rem; }
input.ok { border-color: #2e9e5b; }
input.bad { border-color: #c0392b; }
.badge { display: block; margin-top: .3rem; font-size: .8rem; font-weight: 600; }
.badge.ok { color: #2e9e5b; }
.badge.bad { color: #c0392b; }
.si-list { position: absolute; z-index: 10; left: 0; right: 0; margin: .25rem 0 0; padding: 0; list-style: none;
    background: #fff; border: 1px solid #cdd; border-radius: 8px; max-height: 260px; overflow: auto; box-shadow: 0 6px 18px rgba(0,0,0,.12); }
.si-list li { padding: .45rem .7rem; cursor: pointer; font-weight: 500; }
.si-list li b { color: #1f6feb; font-variant-numeric: tabular-nums; }
.si-list li .city { color: #889; font-weight: 400; }
.si-list li:hover { background: #f1f7ff; }
</style>
