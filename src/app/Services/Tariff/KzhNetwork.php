<?php

namespace App\Services\Tariff;

/**
 * КЗХ network for station-to-station tariff distances (C:/Ltr2026/REVERSE_ENGINEERING.md §12.18).
 *
 * Built from the «Маршрут перевозки» listings of the Полюс GUI: nodes are listed route points (ЕСР),
 * edges join consecutive points with the tariff km between them and the km under electric traction.
 * The tariff distance is the shortest path (the CIS keep the shortest-direction rule of Тарифное
 * руководство № 4); km_e is the electric part of that path, km_t = km − km_e is the diesel part,
 * which the calculator charges at the zone B base rates.
 *
 * Source JSON: database/seeders/data/kzh_network.json (exported by _tools/extract/export_network_json.py).
 */
class KzhNetwork
{
    private static ?array $cache = null;

    /** @var array<string,string> ЕСР => name */
    public array $names = [];
    /** @var array<string,list<array{0:string,1:int,2:int,3:bool}>> ЕСР => [[neighbour, km, km_e, traction assumed], ...] */
    private array $adj = [];

    public function __construct(?string $path = null)
    {
        $default = database_path('seeders/data/kzh_network.json');
        $path ??= $default;
        if ($path === $default && self::$cache !== null) {
            $json = self::$cache;
        } else {
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($path));
            $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if ($path === $default) {
                self::$cache = $json;
            }
        }

        $this->names = $json['nodes'];
        foreach ($json['edges'] as [$a, $b, $km, $kmE, $assumed]) {
            $this->adj[$a][] = [$b, (int) $km, (int) $kmE, (bool) $assumed];
            $this->adj[$b][] = [$a, (int) $km, (int) $kmE, (bool) $assumed];
        }
    }

    public function has(string $esr): bool
    {
        return isset($this->adj[self::norm($esr)]);
    }

    /**
     * Shortest route between two stations, or null if either is not a node of the network.
     *
     * @return array{km:int,km_e:int,km_t:int,traction_assumed:bool,path:list<string>}|null
     */
    public function route(string $from, string $to): ?array
    {
        $from = self::norm($from);
        $to = self::norm($to);
        if (!isset($this->adj[$from], $this->adj[$to])) {
            return null;
        }

        $dist = [$from => 0];
        $prev = [];
        $heap = new \SplPriorityQueue();
        $heap->insert($from, 0);
        while (!$heap->isEmpty()) {
            $u = $heap->extract();
            if ($u === $to) {
                break;
            }
            foreach ($this->adj[$u] as $i => [$v, $km]) {
                $d = $dist[$u] + $km;
                if (!isset($dist[$v]) || $d < $dist[$v]) {
                    $dist[$v] = $d;
                    $prev[$v] = [$u, $i];
                    $heap->insert($v, -$d);
                }
            }
        }
        if (!isset($dist[$to])) {
            return null;
        }

        $kmE = 0;
        $assumed = false;
        $path = [$to];
        for ($v = $to; $v !== $from; $v = $u) {
            [$u, $i] = $prev[$v];
            $kmE += $this->adj[$u][$i][2];
            $assumed = $assumed || $this->adj[$u][$i][3];
            $path[] = $u;
        }

        return [
            'km' => $dist[$to],
            'km_e' => $kmE,
            'km_t' => $dist[$to] - $kmE,
            'traction_assumed' => $assumed,
            'path' => array_reverse($path),
        ];
    }

    private static function norm(string $esr): string
    {
        return str_pad(preg_replace('/\D/', '', $esr), 6, '0', STR_PAD_LEFT);
    }
}
