<script setup>
import { computed, onMounted, ref } from 'vue';
import StationInput from './StationInput.vue';

const from = ref('700007');
const to = ref('673007');
const distance = ref(null);      // ручное расстояние (км); пусто — по сети узлов КЗХ
const kmZoneB = ref(null);       // км пути в тарифной зоне B (вне магистралей Алматы)
const cargo = ref('161');
const wagon = ref('крытый');
const weight = ref(68);
const date = ref(todayInAlmaty());
const loading = ref(false);
const error = ref('');
const result = ref(null);

const cargoes = ref([]);         // справочник групп груза с API
const wagons = ref([]);          // справочник типов вагона с API

/** Сегодняшняя дата в часовом поясе Казахстана — по нему выбирается период ставок. */
function todayInAlmaty() {
    return new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Almaty' }).format(new Date());
}

onMounted(async () => {
    try {
        const c = await fetch('/api/tariff/cargos');
        if (c.ok) cargoes.value = (await c.json()).cargoes ?? [];
    } catch (e) { /* справочник необязателен — код можно ввести вручную */ }
    try {
        const w = await fetch('/api/tariff/wagons');
        if (w.ok) wagons.value = (await w.json()).wagons ?? [];
    } catch (e) { /* аналогично */ }
});

const cargoName = computed(() => {
    const c = cargoes.value.find((x) => String(x.etsng) === String(cargo.value));
    return c ? c.name : null;
});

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

const money = (v) => (v === null || v === undefined ? '—'
    : new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 2 }).format(v) + ' ₸');

const COMPONENTS = [
    ['mzhs', 'МЖС', 'магистральная (инфраструктурная) составляющая'],
    ['lt', 'ЛТ', 'локомотивно-тяговая составляющая'],
    ['gk', 'ГК', 'грузовая (коммерческая) составляющая'],
    ['pv', 'ПВ', 'вагонная составляющая'],
];
</script>

<template>
    <div class="rm-card">
        <h1>RailMaster — расчёт тарифа КТЖ</h1>
        <p class="rm-sub">Прейскурант 10-01 (Казахстан) · ставки на 01.01.2026 и последующие периоды · атлас 9111 станций</p>

        <div class="rm-grid">
            <StationInput v-model="from" label="Станция отправления (ЕСР)" />
            <StationInput v-model="to" label="Станция назначения (ЕСР)" />
            <label class="fld">
                <span>Расстояние, км <small>(пусто — по сети узлов КЗХ; заполните, если станции нет в сети)</small></span>
                <input type="number" v-model.number="distance" min="1" placeholder="по сети" />
            </label>
            <label class="fld">
                <span>Км в тарифной зоне B <small>(вне магистралей Алматы: западнее Арыса, восток и все ветки; пусто — сервер оценит по неэлектрифицированной части маршрута)</small></span>
                <input type="number" v-model.number="kmZoneB" min="0" placeholder="0" />
            </label>
            <label class="fld">
                <span>Род груза (код ЕТСНГ)</span>
                <input type="text" v-model="cargo" list="rm-cargos" placeholder="напр. 161" />
                <datalist id="rm-cargos">
                    <option v-for="c in cargoes" :key="c.etsng" :value="c.etsng">{{ c.name }}</option>
                </datalist>
                <small v-if="cargoName">Подобрано: {{ cargoName }}</small>
            </label>
            <label class="fld">
                <span>Тип вагона</span>
                <input type="text" v-model="wagon" list="rm-wagons" placeholder="крытый / платформа / полувагон" />
                <datalist id="rm-wagons">
                    <option v-for="w in wagons" :key="w.name" :value="w.name">{{ w.scheme ? 'схема ' + w.scheme : '' }}</option>
                </datalist>
            </label>
            <label class="fld">
                <span>Масса груза, т</span>
                <input type="number" v-model.number="weight" min="1" />
            </label>
            <label class="fld">
                <span>Дата перевозки <small>(по ней выбираются ставки)</small></span>
                <input type="date" v-model="date" />
            </label>
        </div>

        <button :disabled="loading" @click="calc">{{ loading ? 'Расчёт…' : 'Рассчитать тариф' }}</button>

        <p v-if="error" class="rm-error">{{ error }}</p>

        <div v-if="result" class="rm-result">
            <div class="rm-total">
                <b>Ставка за вагон:</b>
                {{ result.approximate ? '≈ ' : '' }}{{ money(result.rate) }}
                <small>без НДС</small>
            </div>
            <div v-if="result.rate" class="rm-total rm-vat">
                <b>с НДС 16 %:</b> {{ money(result.breakdown.per_wagon_with_vat) }}
                <small>за тонну: {{ money(result.breakdown.per_tonne_with_vat) }}</small>
            </div>

            <h2>Пояснения к расчёту</h2>
            <table class="rm-explain">
                <tbody>
                    <tr><th>Расстояние</th>
                        <td>{{ result.breakdown.distance_km }} км
                            <small>({{ result.distance_source === 'network' ? 'по сети узлов КЗХ' : 'задано вручную' }})</small>
                            <template v-if="result.route">
                                · электро {{ result.route.km_e }} км, тепловоз {{ result.route.km_t }} км
                                <small v-if="result.route.traction_assumed">(частично по допущению)</small>
                            </template>
                        </td></tr>
                    <tr><th>Разбивка по зонам</th>
                        <td>зона A — {{ result.breakdown.km_zone_a }} км, зона B — {{ result.breakdown.km_zone_b }} км</td></tr>
                    <tr><th>Груз</th>
                        <td>{{ result.breakdown.cargo }} <small>(ЕТСНГ {{ result.breakdown.cargo_etsng }})</small></td></tr>
                    <tr><th>Вагон</th>
                        <td>{{ result.breakdown.wagon }} <small>(схема {{ result.breakdown.scheme }})</small></td></tr>
                    <tr><th>Масса</th><td>{{ result.breakdown.mass_t }} т</td></tr>
                    <tr><th>Тарифный пояс</th>
                        <td>N = {{ result.breakdown.belt_n }}
                            <small v-if="result.breakdown.multiplier_m">(множитель МЖС: {{ result.breakdown.multiplier_m }})</small>
                        </td></tr>
                    <tr><th>Период ставок</th>
                        <td>{{ result.breakdown.rate_date }}
                            <small>с {{ result.breakdown.rate_period?.from }}<template v-if="result.breakdown.rate_period?.to"> по {{ result.breakdown.rate_period.to }}</template></small>
                        </td></tr>
                    <tr v-for="[key, title, hint] in COMPONENTS" :key="key">
                        <th>{{ title }} <small>{{ hint }}</small></th>
                        <td>{{ money(result.breakdown.components?.[key]) }}</td></tr>
                    <tr class="rm-sum"><th>Итого за вагон</th>
                        <td>{{ money(result.breakdown.per_wagon_no_vat) }} <small>без НДС</small></td></tr>
                    <tr><th>За тонну</th>
                        <td>{{ money(result.breakdown.per_tonne_no_vat) }} <small>без НДС</small></td></tr>
                </tbody>
            </table>

            <div v-if="result.route" class="rm-path">
                Маршрут: {{ result.route.path_names.length > 8
                    ? [...result.route.path_names.slice(0, 4), '…', ...result.route.path_names.slice(-3)].join(' → ')
                    : result.route.path_names.join(' → ') }}
            </div>

            <div v-for="w in result.warnings" :key="w" class="rm-pending">⚠ {{ w }}</div>
            <p class="rm-note">{{ result.breakdown.note }}</p>
        </div>

        <p class="rm-note">
            Расстояние по сети узлов КЗХ снято с экрана маршрута Полюса: доступно только для станций этой сети,
            для остальных укажите километраж вручную. Разбивка по тарифным зонам A/B — топология сети,
            её тоже нужно задавать вручную. Расчёт — реконструкция движка Полюс-2026, а не его точный аналог:
            вне проверенных диапазонов ответ помечается как приблизительный.
        </p>
    </div>
</template>

<style scoped>
.rm-card { max-width: 760px; margin: 3rem auto; padding: 2rem; border-radius: 14px;
    background: #fff; box-shadow: 0 6px 24px rgba(0,0,0,.08); font-family: system-ui, sans-serif; color: #22303f; }
h1 { font-size: 1.4rem; margin: 0 0 .25rem; }
h2 { font-size: 1rem; margin: 1.4rem 0 .5rem; color: #1f6feb; }
.rm-sub { color: #667; margin: 0 0 1.5rem; }
.rm-grid { display: grid; gap: 1rem; margin-bottom: 1.5rem; }
.fld { display: flex; flex-direction: column; gap: .35rem; font-weight: 600; }
.fld small { font-weight: 400; color: #889; }
.fld input { padding: .55rem .7rem; border: 1px solid #cdd; border-radius: 8px; font-size: 1rem; font-weight: 400; }
button { padding: .7rem 1.4rem; border: 0; border-radius: 8px; background: #1f6feb; color: #fff;
    font-size: 1rem; font-weight: 600; cursor: pointer; }
button:disabled { opacity: .6; cursor: default; }
.rm-error { margin-top: 1rem; padding: .7rem .9rem; background: #fdf0ee; border-radius: 8px; color: #c0392b; font-size: .9rem; }
.rm-result { margin-top: 1.5rem; padding: 1rem 1.2rem; background: #f1f7ff; border-radius: 10px; line-height: 1.6; }
.rm-total { font-size: 1.05rem; }
.rm-total b { color: #1f6feb; }
.rm-total small { color: #667; margin-left: .3rem; }
.rm-vat { margin-top: .3rem; }
.rm-explain { width: 100%; border-collapse: collapse; margin-top: .5rem; font-size: .92rem; }
.rm-explain th { text-align: left; vertical-align: top; padding: .35rem .6rem .35rem 0; font-weight: 600; color: #334; width: 42%; }
.rm-explain th small { display: block; font-weight: 400; color: #889; font-size: .78rem; }
.rm-explain td { padding: .35rem 0; vertical-align: top; font-variant-numeric: tabular-nums; }
.rm-explain td small { color: #889; font-size: .8rem; }
.rm-explain tr.rm-sum th, .rm-explain tr.rm-sum td { border-top: 1px solid #cddfeF; font-weight: 700; padding-top: .5rem; }
.rm-pending { color: #8a6d00; margin-top: .4rem; }
.rm-path { font-size: .85rem; color: #556; margin-top: .6rem; }
.rm-note { margin-top: 1.5rem; font-size: .82rem; color: #889; }
</style>
