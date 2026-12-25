<?php

namespace App\Services\Tariff;

/**
 * КТЖ (Kazakhstan) tariff distance — реконструкция VtkTb.Dll NET_KZHDIST.
 *
 * Алгоритм (проверено по движку):
 *   1. код станции -> тарифный пояс (belt), 1..N (N=23)
 *   2. Za=min(пояс), Zb=max(пояс)
 *   3. строго верхнетреугольный индекс матрицы расстояний:
 *        idx = (Za-1)*(2N-Za)/2 + (Zb-Za) - 1
 *   4. distance_km = matrix[idx]   (тот же пояс => 0)
 *
 * Поведение зависит от режима (param_1 в NET_KZHDIST, байт [ebp+8]) — см. константу MODES.
 *
 * ПОДТВЕРЖДЕНО (дизассемблер VtkTb.Dll 0x437a21..0x437e74, REVERSE_ENGINEERING.md §3.2/§6a.1):
 *   - param_1 сравнивается только с 2; для любого другого значения дополнительной ветки нет;
 *   - в цикле поиска станция->пояс пять спец-кодов пропускаются всегда, без проверки режима:
 *     71010 (0x11562), 70780 (0x1147c), 68871 (0x10d07), 71060 (0x11594), 69590 (0x10fd6).
 *     В документации для 68871 указан 69383, но 69383 в таблице станций отсутствует,
 *     а 68871 есть (пояс 20); в distance_kzh.json excluded_station_codes лежит 69383;
 *   - ветка param_1 == 2:
 *       • если пояс отправления или назначения 18 или 19 — расстояние 0 (ошибка);
 *       • если расстояние >= 6 км и одна из станций 69370 — из расстояния вычитается 6 км
 *         (в асме это CMP distance, 6; в документации названо веткой «пояс < 6»);
 *       • для пар поясов (8,10) и (10,20) при расстоянии 1385 км результат заменяется на 1382 км.
 *
 * ПРЕДПОЛОЖЕНО (точный смысл режимов в вызывающем коде не восстановлен):
 *   - режим 1 — обычный расчёт; спец-коды из distance_kzh.json ($data->isExcluded())
 *     исключаются во всех режимах;
 *   - режимы кроме 1 и 2 обрабатываются как режим 1 (в асме есть только ветка ==2);
 *   - в обоих режимах к списку isExcluded() добавлен 68871 из асма;
 *   - пара (10,20) в режиме 2 недостижима, т.к. единственная станция пояса 20 (68871)
 *     исключена, но правило сохранено как в асме.
 *
 * Все правки поведения режимов — в массиве MODES.
 */
class DistanceCalculator
{
    public const DEFAULT_MODE = 1;
    public const BORDER_MODE = 2;

    /**
     * Настройки режимов NET_KZHDIST (param_1):
     *   excluded_codes      — дополнительные спец-коды, не сопоставляемые с поясом
     *                         (в дополнение к $data->isExcluded());
     *   excluded_zones      — пояса, для которых режим возвращает «не найдено»;
     *   station_deductions  — код станции => ['minus_km' => ..., 'min_distance' => ...];
     *   distance_fixes      — [[пояс_1, пояс_2, было_км, стало_км], ...].
     */
    public const MODES = [
        self::DEFAULT_MODE => [
            'excluded_codes'     => [68871],
            'excluded_zones'     => [],
            'station_deductions' => [],
            'distance_fixes'     => [],
        ],
        self::BORDER_MODE => [
            'excluded_codes'     => [68871],
            'excluded_zones'     => [18, 19],
            'station_deductions' => [69370 => ['minus_km' => 6, 'min_distance' => 6]],
            'distance_fixes'     => [[8, 10, 1385, 1382], [10, 20, 1385, 1382]],
        ],
    ];

    public function __construct(private KzhDistanceData $data) {}

    /**
     * @return array{distance:int,zone_from:int,zone_to:int}|null null если станция неизвестна или исключена
     */
    public function byStations(int $fromCode, int $toCode, int $mode = self::DEFAULT_MODE): ?array
    {
        $cfg = self::MODES[$mode] ?? self::MODES[self::DEFAULT_MODE];

        // принимаем 6-значные коды ЕСР (с контрольной цифрой) или 5-значные внутренние
        $fromCode = EsrCode::toInternal($fromCode);
        $toCode   = EsrCode::toInternal($toCode);

        // спец-коды NET_KZHDIST: список из distance_kzh.json + правки режима
        if ($this->data->isExcluded($fromCode) || $this->data->isExcluded($toCode)
            || in_array($fromCode, $cfg['excluded_codes'], true)
            || in_array($toCode, $cfg['excluded_codes'], true)) {
            return null;
        }

        $za = $this->data->zoneOf($fromCode);
        $zb = $this->data->zoneOf($toCode);
        if ($za === null || $zb === null || $za === 0 || $zb === 0) {
            return null;
        }
        if (in_array($za, $cfg['excluded_zones'], true) || in_array($zb, $cfg['excluded_zones'], true)) {
            return null;
        }

        $distance = $this->byZones($za, $zb);
        if ($distance === null) {
            return null;
        }

        foreach ($cfg['station_deductions'] as $code => $rule) {
            if (($fromCode === $code || $toCode === $code) && $distance >= $rule['min_distance']) {
                $distance -= $rule['minus_km'];
            }
        }
        [$lo, $hi] = $za <= $zb ? [$za, $zb] : [$zb, $za];
        foreach ($cfg['distance_fixes'] as [$fa, $fb, $from, $to]) {
            if ($lo === $fa && $hi === $fb && $distance === $from) {
                $distance = $to;
            }
        }

        return [
            'distance'  => $distance,
            'zone_from' => $za,
            'zone_to'   => $zb,
        ];
    }

    /** Расстояние (км) между двумя поясами, null если индекс вне матрицы. */
    public function byZones(int $za, int $zb): ?int
    {
        if ($za < 1 || $zb < 1) {
            return null;
        }
        if ($za > $zb) {
            [$za, $zb] = [$zb, $za];
        }
        if ($za === $zb) {
            return 0;
        }

        $n = $this->data->nZones;
        $idx = intdiv(($za - 1) * (2 * $n - $za), 2) + ($zb - $za) - 1;

        return $this->data->matrix[$idx] ?? null;
    }
}
