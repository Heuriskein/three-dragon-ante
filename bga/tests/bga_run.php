<?php
// Drive Game.php through full games with the stub framework: php tests/bga_run.php [games] [stake]
declare(strict_types=1);
define('APP_GAMEMODULE_PATH', __DIR__ . '/stub/');
require __DIR__ . '/../threedragonante/modules/php/Game.php';
use Bga\Games\ThreeDragonAnte\Game;
use Bga\Games\ThreeDragonAnte\Engine;

$games = (int)($argv[1] ?? 20);
mt_srand(7);
include __DIR__ . '/../threedragonante/states.inc.php';
for ($g = 0; $g < $games; $g++) {
    Table::$db = ['state' => null, 'players' => []]; Table::$notifs = [];
    $n = 3 + $g % 3;
    $players = [];
    for ($i = 0; $i < $n; $i++) $players[2000 + $i] = ['player_canal' => 'x', 'player_name' => "Bot$i", 'player_avatar' => ''];
    $game = new Game();
    $game->gamestate->states = $machinestates;
    (fn() => $this->setupNewGame($players))->call($game);
    $game->gamestate->nextState('');
    $steps = 0;
    while ($game->gamestate->state()['name'] === 'decision') {
        $args = $game->argDecision();
        $opts = $args['_private']['active']['options'];
        // labels must only reference args they carry
        foreach ($opts as $o) {
            preg_match_all('/\$\{(\w+)\}/', $o['label'], $m);
            foreach ($m[1] as $k) if (!array_key_exists($k, $o['largs'])) throw new Exception("label arg $k missing: {$o['label']}");
        }
        preg_match_all('/\$\{(\w+)\}/', $args['desc']['log'], $m);
        foreach ($m[1] as $k) if (!array_key_exists($k, $args['desc']['args'])) throw new Exception("prompt arg $k missing: {$args['desc']['log']}");
        foreach (Table::$notifs as [$to, $type, $msg, $a]) {
            preg_match_all('/\$\{(\w+)\}/', $msg, $m);
            foreach ($m[1] as $k) if (!array_key_exists($k, $a)) throw new Exception("log arg $k missing: $msg");
        }
        Table::$notifs = [];
        $ids = array_column($opts, 'id');
        $passive = array_values(array_filter($ids, fn($x) => !preg_match('/^(raise|bet)/', $x)));
        $pick = (mt_rand(0, 9) < 8 && $passive) ? $passive[mt_rand(0, count($passive) - 1)] : $ids[mt_rand(0, count($ids) - 1)];
        if (in_array('pass', $ids, true) && mt_rand(0, 1)) $pick = $ids[mt_rand(1, count($ids) - 1)];
        $game->currentPlayer = $game->getActivePlayerId();
        $all = (fn() => $this->getAllDatas())->call($game);
        json_encode($all, JSON_THROW_ON_ERROR);
        if (mt_rand(0, 30) === 0) {
            (fn() => $this->zombieTurn(['name' => 'decision'], $this->getActivePlayerId()))->call($game);
        } else {
            $game->actChoose(str_replace(':', '_', $pick));
        }
        if (++$steps > 60000) throw new Exception('too long');
    }
    $final = array_map(fn($p) => $p['score'], Table::$db['players']);
    echo "game $g: {$n}p, $steps decisions, final " . json_encode(array_values($final)) . ", progression " . $game->getGameProgression() . "\n";
}
echo "OK\n";
