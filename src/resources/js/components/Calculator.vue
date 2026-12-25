<script setup>
import { ref } from 'vue';
import StationInput from './StationInput.vue';

const from = ref('700007');
const to = ref('673007');
const distance = ref(null);      // manual distance (km); empty = route over the КЗХ network
const kmZoneB = ref(null);       // km in tariff zone B (diesel), only with a manual distance
const cargo = ref('16101');
const wagon = ref('крытый');
const weight = ref(68);
const date = ref(new Date().toLocaleDateString('sv-SE')); // shipment date, Y-m-d; selects the rate period
const loading = ref(false);
const error = ref('');
const result = ref(null);

async function calc() {
    error.value = '';
    result.value = null;
    loading.value = true;
    try {
        const r = await fetch('/api/tariff/calculate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({
                from: Number(from.value) || null,
                to: Number(to.value) || null,
                distance: Number(distance.value) || null,
                km_zone_b: Number(kmZoneB.value) || 0,
                cargo_etsng: cargo.value,
                wagon: wagon.value,
                mass: Number(weight.value),
                date: date.value || null,
            }),
        });
        const j = await r.json();
        if (!r.ok || !j.ok) {
            error.value = (j.hint || j.error || 'Ошибка расчёта')
                + (j.missing?.length ? ' Нет в сети: ' + j.missing.join(', ') + '.' : '');
            return;
        }
        result.value = j;
    } catch (e) {
        error.value = 'Сетевая ошибка: ' + e.message;
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <div class="rm-card">
        <h1>RailMaster — расчёт тарифа КТЖ</h1>
        <p class="rm-sub">Прейскурант 10-01 (Казахстан), 2026 · атлас 9111 станций</p>

        <div class="rm-grid">
            <StationInput v-model="from" label="Станция отправления (ЕСР)" />
            <StationInput v-model="to" label="Станция назначения (ЕСР)" />
            <label class="fld">
                <span>Расстояние, км <small>(пусто — по сети узлов КЗХ; заполните, если станции нет в сети)</small></span>
                <input type="number" v-model.number="distance" min="1" placeholder="по сети" />
            </label>
            <label class="fld">
                <span>Из них на тепловозной тяге (зона B), км <small>(только при ручном расстоянии)</small></span>
                <input type="number" v-model.number="kmZoneB" min="0" placeholder="0" :disabled="!distance" />
            </label>
            <label class="fld">
                <span>Род груза (код ЕТСНГ)</span>
                <input type="text" v-model="cargo" placeholder="напр. 16101" />
            </label>
            <label class="fld">
                <span>Тип вагона</span>
                <input type="text" v-model="wagon" placeholder="крытый / платформа / полувагон" />
            </label>
            <label class="fld">
                <span>Масса груза, т</span>
                <input type="number" v-model.number="weight" min="1" />
            </label>
            <label class="fld">
                <span>Дата перевозки <small>(по ней выбираются ставки)</small></span>
                <input type="date" v-model="date" min="2026-01-01" />
            </label>
        </div>

        <button :disabled="loading" @click="calc">{{ loading ? 'Расчёт…' : 'Рассчитать тариф' }}</button>

        <p v-if="error" class="rm-error">{{ error }}</p>

        <div v-if="result" class="rm-result">
            <div>
                <b>Расстояние:</b> {{ result.distance }} км
                <small>({{ result.distance_source === 'network' ? 'по сети узлов' : 'вручную' }})</small>
            </div>
            <div v-if="result.route">
                <b>Тяга:</b> электро {{ result.route.km_e }} км, тепловоз {{ result.route.km_t }} км
                <small v-if="result.route.traction_assumed">(частично по допущению)</small>
            </div>
            <div v-if="result.route" class="rm-path">
                {{ result.route.path_names.length > 8
                    ? [...result.route.path_names.slice(0, 4), '…', ...result.route.path_names.slice(-3)].join(' → ')
                    : result.route.path_names.join(' → ') }}
            </div>
            <div v-if="result.rate">
                <b>Ставка:</b> {{ result.approximate ? '≈ ' : '' }}{{ result.rate }} ₸ (без НДС)
                <small>на {{ result.breakdown.rate_date.split('-').reverse().join('.') }}</small>
            </div>
            <div v-else class="rm-pending">Ставка не рассчитана. {{ result.breakdown?.note }}</div>
            <div v-for="w in result.warnings" :key="w" class="rm-pending">{{ w }}</div>
        </div>

        <p class="rm-note">
            Расстояние по сети узлов КЗХ, снятой с экрана маршрута Полюса: только для станций, которые есть в сети.
            Для остальных укажите км вручную.
        </p>
    </div>
</template>

<style scoped>
.rm-card { max-width: 660px; margin: 3rem auto; padding: 2rem; border-radius: 14px;
    background: #fff; box-shadow: 0 6px 24px rgba(0,0,0,.08); font-family: system-ui, sans-serif; }
h1 { font-size: 1.4rem; margin: 0 0 .25rem; }
.rm-sub { color: #667; margin: 0 0 1.5rem; }
.rm-grid { display: grid; gap: 1rem; margin-bottom: 1.5rem; }
.fld { display: flex; flex-direction: column; gap: .35rem; font-weight: 600; color: #334; }
.fld small { font-weight: 400; color: #889; }
.fld input { padding: .55rem .7rem; border: 1px solid #cdd; border-radius: 8px; font-size: 1rem; }
button { padding: .7rem 1.4rem; border: 0; border-radius: 8px; background: #1f6feb; color: #fff;
    font-size: 1rem; font-weight: 600; cursor: pointer; }
button:disabled { opacity: .6; cursor: default; }
.rm-error { margin-top: 1rem; padding: .7rem .9rem; background: #fdf0ee; border-radius: 8px; color: #c0392b; font-size: .9rem; }
.rm-result { margin-top: 1.5rem; padding: 1rem 1.2rem; background: #f1f7ff; border-radius: 10px; line-height: 1.6; }
.rm-result b { color: #1f6feb; }
.rm-pending { color: #8a6d00; }
.rm-path { font-size: .85rem; color: #556; }
.rm-note { margin-top: 1.5rem; font-size: .82rem; color: #889; }
</style>
