<?php
// Random-bot stress test for the engine: php tests/sim.php [games] [seed]
declare(strict_types=1);

use Bga\Games\ThreeDragonAnte\Engine;
use Bga\Games\ThreeDragonAnte\Cards;

require __DIR__ . '/../threedragonante/modules/php/Engine.php';

$games = (int)($argv[1] ?? 300);
$seed = (int)($argv[2] ?? 1);
$stake = (int)($argv[3] ?? 250);
mt_srand($seed);
$rand = fn(int $a, int $b) => mt_rand($a, $b);

$stats = ['rounds' => 0, 'decisions' => 0, 'outs' => 0, 'maxRounds' => 0, 'byPlayers' => [], 'powers' => []];

function check(Engine $e, int $n): void
{
    $s = $e->s;
    $total = $s['pot'] + $s['hoard'];
    foreach ($s['players'] as $pid => $p) {
        if ($p['stack'] < 0) throw new RuntimeException("negative stack $pid");
        $total += $p['stack'];
    }
    $expect = $s['stake'] * $n + $s['hoardAdded'];
    if ($total !== $expect) throw new RuntimeException("dragons not conserved: $total vs $expect");
    // every card in exactly one place
    $seen = [];
    $add = function ($c, $where) use (&$seen) {
        if (isset($seen[$c])) throw new RuntimeException("card $c duplicated ({$seen[$c]} and $where)");
        $seen[$c] = $where;
    };
    if ($s['round'] > 0 && !$s['over']) {
        foreach ($s['deck'] as $c) $add($c, 'deck');
        foreach ($s['discard'] as $c) $add($c, 'discard');
        if ($s['cry']) $add($s['cry']['c'], 'nest');
        foreach ($s['players'] as $pid => $p) {
            foreach ($p['hand'] as $c) $add($c, "hand$pid");
            foreach ($p['tab'] as $x) $add($x['c'], "tab$pid");
        }
        if ($s['phase'] !== 'setup' && count($seen) !== 49) throw new RuntimeException('card count ' . count($seen));
    }
}

for ($g = 0; $g < $games; $g++) {
    $n = 3 + $g % 3;
    $seats = range(101, 100 + $n);
    $names = array_combine($seats, array_map(fn($p) => "P$p", $seats));
    $e = new Engine(Engine::newState($seats, $seats[mt_rand(0, $n - 1)], $stake), $rand, $names);
    $e->run();
    $steps = 0;
    while (!$e->s['over']) {
        check($e, $n);
        $p = $e->s['pending'];
        $ids = array_column($p['options'], 'id');
        // Bots: mostly passive in betting so games end, otherwise uniform.
        $pick = $ids[mt_rand(0, count($ids) - 1)];
        $raise = array_values(array_filter($ids, fn($x) => str_starts_with($x, 'raise') || str_starts_with($x, 'bet')));
        if ($raise && mt_rand(0, 9) < 8) {
            $passive = array_values(array_diff($ids, $raise));
            if (in_array('fold', $passive, true) && mt_rand(0, 3) > 0) $passive = array_values(array_diff($passive, ['fold']));
            $pick = $passive[mt_rand(0, count($passive) - 1)];
        }
        if (in_array('pass', $ids, true) && mt_rand(0, 2) > 0) $pick = $ids[mt_rand(1, count($ids) - 1)];
        $e->events = [];
        $e->answer($p['pid'], $pick);
        foreach ($e->events as $ev) {
            if (preg_match('/^(\$\{card_name\}: |The [A-Z][a-z]+)/', $ev['msg'])) $stats['powers'][explode(':', $ev['msg'])[0]] = 1;
        }
        // views must be JSON-encodable and never leak another player's hand
        foreach ($seats as $v) {
            $view = $e->view($v);
            foreach ($view['players'] as $pid => $pv) if ($pid !== $v && $pv['hand'] !== null) throw new RuntimeException('hand leak');
        }
        json_encode($e->s, JSON_THROW_ON_ERROR);
        if (++$steps > 50000) throw new RuntimeException("game $g did not finish");
        $stats['decisions']++;
    }
    check($e, $n);
    $stats['rounds'] += $e->s['round'];
    $stats['maxRounds'] = max($stats['maxRounds'], $e->s['round']);
    $stats['outs'] += count(array_filter($e->s['players'], fn($p) => $p['out']));
    $stats['byPlayers'][$n][] = $e->s['round'];
}
foreach ($stats['byPlayers'] as $n => $r) echo "$n players: avg " . round(array_sum($r) / count($r), 1) . " rounds, max " . max($r) . "\n";
echo "games=$games decisions={$stats['decisions']} outs={$stats['outs']}\n";
ksort(Engine::$trace); echo json_encode(Engine::$trace), "\n";
$missing = array_diff(array_map(fn($c) => $c['key'], array_filter(Cards::all(), fn($c) => in_array('onplay', $c['kinds']))), array_keys(Engine::$trace));
echo "never resolved: " . implode(',', $missing) . "\n";
echo "OK\n";
