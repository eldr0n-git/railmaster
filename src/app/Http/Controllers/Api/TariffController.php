<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Tariff\DistanceCalculator;
use App\Services\Tariff\EsrCode;
use App\Services\Tariff\KzhNetwork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TariffController extends Controller
{
    public function __construct(private DistanceCalculator $distance, private KzhNetwork $network) {}

    public function stations(): JsonResponse
    {
        $stations = DB::table('kzh_stations')->orderBy('code')->get(['code', 'zone'])
            ->map(fn ($s) => [
                'code' => (int) $s->code,                 // 5-digit internal
                'esr'  => EsrCode::toEsr((int) $s->code),  // 6-digit ЕСР (with check digit)
                'zone' => (int) $s->zone,
            ]);

        return response()->json(['ok' => true, 'stations' => $stations]);
    }

    /** Search the full atlas (9111 stations) by ЕСР-code prefix or station name. */
    public function searchStations(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['ok' => true, 'stations' => []]);
        }

        $digits = preg_replace('/\D/', '', $q);
        $query = DB::table('stations');

        if ($digits !== '' && mb_strlen($digits) >= mb_strlen($q) - 1) {
            $query->where('esr', 'like', $digits.'%')->orderBy('esr');
        } else {
            $query->where('name', 'ilike', $q.'%')->orderBy('name');
        }

        $rows = $query->limit(20)->get(['esr', 'name', 'city', 'type']);

        return response()->json(['ok' => true, 'stations' => $rows]);
    }

    /** Validate a single ЕСР code: exists in atlas + correct check digit. */
    public function checkStation(string $esr): JsonResponse
    {
        $esrInt = (int) preg_replace('/\D/', '', $esr);
        $valid = EsrCode::isValidEsr($esrInt);
        $station = DB::table('stations')->where('esr', str_pad((string) $esrInt, 6, '0', STR_PAD_LEFT))->first(['name', 'city']);

        return response()->json([
            'ok' => true,
            'esr' => $esr,
            'check_digit_valid' => $valid,
            'in_atlas' => $station !== null,
            'name' => $station->name ?? null,
            'city' => $station->city ?? null,
        ]);
    }

    public function distance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'integer'],
            'to'   => ['required', 'integer'],
            'mode' => ['nullable', 'integer'],
        ]);

        $result = $this->distance->byStations(
            (int) $data['from'],
            (int) $data['to'],
            (int) ($data['mode'] ?? 1),
        );

        if ($result === null) {
            return response()->json([
                'ok'    => false,
                'error' => 'station_not_found',
            ], 422);
        }

        return response()->json(['ok' => true] + $result);
    }

    /** Station-to-station route over the КЗХ network: tariff km and its split by traction (§12.18). */
    public function route(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'integer'],
            'to'   => ['required', 'integer'],
        ]);

        $route = $this->network->route((string) $data['from'], (string) $data['to']);
        if ($route === null) {
            return response()->json(['ok' => false, 'error' => 'station_not_in_network',
                'missing' => $this->missingStations((string) $data['from'], (string) $data['to'])], 422);
        }

        return response()->json(['ok' => true] + $route + [
            'path_names' => array_map(fn ($esr) => $this->network->names[$esr], $route['path']),
        ]);
    }

    public function calculate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'distance'     => ['nullable', 'integer', 'min:1'],   // manual distance (km) if routing unavailable
            'from'         => ['nullable', 'integer'],
            'to'           => ['nullable', 'integer'],
            'cargo_etsng'  => ['nullable', 'string'],
            'wagon'        => ['nullable', 'string'],
            'mass'         => ['required', 'numeric', 'min:0.1'],
            'km_zone_b'    => ['nullable', 'integer', 'min:0'],   // km in tariff zone B (884.41); 0 = all zone A
            'date'         => ['nullable', 'date_format:Y-m-d'],  // shipment date, selects the rate period; default today
        ]);

        // distance: manual override, else the КЗХ network (km and the diesel part as zone B)
        $distance = $data['distance'] ?? null;
        $kmZoneB = (int) ($data['km_zone_b'] ?? 0);
        $distanceSource = 'manual';
        $route = null;
        if ($distance === null && !empty($data['from']) && !empty($data['to'])) {
            $route = $this->network->route((string) $data['from'], (string) $data['to']);
            if ($route !== null) {
                $distance = $route['km'];
                $kmZoneB = $route['km_t'];
                $distanceSource = 'network';
            }
        }

        if ($distance === null) {
            $missing = !empty($data['from']) && !empty($data['to'])
                ? $this->missingStations((string) $data['from'], (string) $data['to']) : [];

            return response()->json(['ok' => false, 'error' => 'distance_required', 'missing' => $missing,
                'hint' => $missing
                    ? 'Станции нет в сети узлов КЗХ — укажите расстояние (км) и км в зоне B вручную.'
                    : 'Укажите станции или расстояние (км) вручную.'], 422);
        }

        $rate = app(\App\Services\Tariff\KzhTariffCalculator::class)
            ->calculate($distance, $data['cargo_etsng'] ?? null, $data['wagon'] ?? null, (float) $data['mass'], $kmZoneB, $data['date'] ?? null);
        if ($route !== null && $route['traction_assumed'] && isset($rate['warnings'])) {
            $rate['warnings'][] = 'Вид тяги на части участков маршрута выведен по допущению: км в зоне B могут быть неточны.';
        }

        return response()->json([
            'ok' => true,
            'distance' => $distance,
            'distance_source' => $distanceSource,
            'route' => $route === null ? null : $route + [
                'path_names' => array_map(fn ($esr) => $this->network->names[$esr], $route['path']),
            ],
            'mass' => (float) $data['mass'],
        ] + $rate);
    }

    /** ЕСР codes of the two stations that are not nodes of the network. */
    private function missingStations(string $from, string $to): array
    {
        return array_values(array_filter([$from, $to], fn ($esr) => !$this->network->has($esr)));
    }
}
