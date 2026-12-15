<?php
declare(strict_types=1);
require __DIR__ . '/../threedragonante/modules/php/Engine.php';
use Bga\Games\ThreeDragonAnte\{Engine, Cards};
$id = fn($k) => Cards::idOf($k);
// cards by rank for filler
$byRank = []; foreach (Cards::all() as $i => $c) $byRank[$c['rank']][] = $i;
function scenario(array $tabs, ?array $cry, array $extra = []): array {
    $seats = array_keys($tabs);
    $s = Engine::newState($seats, $seats[0]);
    foreach ($tabs as $p => $cards) { $s['players'][$p]['in'] = true; foreach ($cards as $c) $s['players'][$p]['tab'][] = is_array($c) ? $c : ['c' => $c, 'fd' => false]; }
    $s['cry'] = $cry; $s['crier'] = $cry['owner'] ?? $seats[0]; $s['round'] = 1;
    $s = array_replace($s, $extra);
    $e = new Engine($s, fn($a, $b) => $a, array_combine($seats, array_map(fn($p) => "P$p", $seats)));
    $e->s['tasks'] = [['type' => 'prestige', 'id' => 99]]; $e->s['seq'] = 100;
    (fn() => $this->t_prestige(array_pop($this->s['tasks']), null))->call($e);
    return [$e->s['winners'], $e];
}
$ok = 0;
function expect($name, $got, $want) { global $ok; if ($got !== $want) { echo "FAIL $name: got " . json_encode($got) . " want " . json_encode($want) . "\n"; exit(1); } $ok++; }
[$w] = scenario([1 => [$id('lovers'), $id('star')], 2 => [$id('dragon')]], ['c' => $id('witch'), 'owner' => 2, 'seat' => 2]);
expect('Lovers+7 (14) beats Dragon', $w, [1]);
[$w] = scenario([1 => [$id('lovers')], 2 => [$id('dragon')]], ['c' => $id('juggler'), 'owner' => 1, 'seat' => 1]);
expect('cry 7 partners The Lovers', $w, [1]);
[$w] = scenario([1 => [['c' => $id('lovers'), 'fd' => true], $id('star')], 2 => [$id('dragon')]], ['c' => $id('witch'), 'owner' => 2, 'seat' => 2]);
expect('face-down Lovers has no power', $w, [2]);
[$w] = scenario([1 => [$id('hangedman'), $id('dragon')], 2 => [$id('goddess'), $id('queen')]], ['c' => $id('witch'), 'owner' => 1, 'seat' => 1]);
expect('Hanged Man: lowest wins', $w, [2]);
[$w] = scenario([1 => [$id('champion'), $id('fool')], 2 => [$byRank[10][1], $id('king')]], ['c' => $id('witch'), 'owner' => 1, 'seat' => 1]);
expect('higher card still beats Champion', $w, [2]);
[$w] = scenario([1 => [$id('champion'), $id('fool')], 2 => [$id('bard'), $id('witch')]], ['c' => $id('assassin'), 'owner' => 1, 'seat' => 1]);
expect('Champion wins tie on top card', $w, [1]);
[$w] = scenario([1 => [$id('prince')], 2 => [$id('king')], 3 => [$id('queen')]], ['c' => $id('fool'), 'owner' => 1, 'seat' => 1]);
expect('Prince counts 13 with King elsewhere', $w, [1]);
// split + odd dragons to winner nearest dealer's left
[$w, $e] = scenario([1 => [$id('king')], 2 => [$id('queen')], 3 => [$id('fool')]], ['c' => $id('assassin'), 'owner' => 3, 'seat' => 3], ['pot' => 21, 'hoard' => 30, 'dealer' => 1]);
expect('split order', $w, [2, 1]);
expect('odd dragon to dealer-left tied player', [$e->s['players'][2]['stack'], $e->s['players'][1]['stack']], [276, 275]);
[$w, $e] = scenario([1 => [$id('usurer'), $id('fool')], 2 => [$id('dragon')]], ['c' => $id('assassin'), 'owner' => 1, 'seat' => 1], ['pot' => 10, 'hoard' => 20]);
expect('Usurer pays twice cry into pot, winner takes it', [$e->s['players'][1]['stack'], $e->s['players'][2]['stack']], [246, 284]);
[$w, $e] = scenario([1 => [$id('world'), $id('dragon')], 2 => [$id('fool')], 3 => [$id('goddess')]], ['c' => $id('miser'), 'owner' => 1, 'seat' => 1], ['pot' => 0, 'hoard' => 30]);
expect('World collects cry from each other player', $e->s['players'][1]['stack'], 250 + 30 + 6);
echo "$ok rulings OK\n";
