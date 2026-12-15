<?php
declare(strict_types=1);
require __DIR__ . '/../../threedragonante/modules/php/Engine.php';
use Bga\Games\ThreeDragonAnte\{Engine, Cards};
mt_srand((int)($argv[1] ?? 11));
$seats = [101, 102, 103, 104];
$names = [101 => 'Ryan', 102 => 'Morgan', 103 => 'Sasha', 104 => 'Dee'];
$e = new Engine(Engine::newState($seats, 104), fn($a, $b) => mt_rand($a, $b), $names);
$e->run();
for ($i = 0; $i < 4000; $i++) {
    $p = $e->s['pending'];
    if ($e->s['round'] >= 3 && $e->s['lap'] === 3 && $p['pid'] === 101 && str_contains($p['prompt'], 'must play')) break;
    $ids = array_column($p['options'], 'id');
    $pick = in_array('pay', $ids) ? 'pay' : (in_array('call', $ids) ? 'call' : (in_array('brood', $ids) ? 'brood' : $ids[array_key_last($ids)]));
    if (in_array('no', $ids)) $pick = 'no';
    if (in_array('stay', $ids)) $pick = 'stay';
    $e->answer($p['pid'], $pick);
}
$players = [];
foreach ($names as $pid => $n) $players[$pid] = ['name' => $n, 'color' => ['ff0000', '008000', '0000ff', 'ffa500'][$pid - 101]];
echo json_encode(['view' => $e->view(101), 'cards' => Cards::all(), 'players' => $players, 'pending' => $e->s['pending']]);
