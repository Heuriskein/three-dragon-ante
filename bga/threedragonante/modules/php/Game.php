<?php
/**
 *------
 * BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
 * Three Dragon Ante — Tournament Play implementation
 * -----
 *
 * All rules live in Engine.php. This class only stores the engine state, maps
 * BGA's state machine onto the engine's pending decision, and sends notifications.
 *
 * State machine: "next" (game state) runs the engine until someone must decide,
 * activates that player and moves to "decision". Their choice is fed back in and
 * we return to "next".
 */
declare(strict_types=1);

namespace Bga\Games\ThreeDragonAnte;

require_once(APP_GAMEMODULE_PATH . 'module/table/table.game.php');
require_once __DIR__ . '/Engine.php';

class Game extends \Table
{
    public function __construct()
    {
        parent::__construct();
        $this->initGameStateLabels([]);
    }

    protected function getGameName()
    {
        return 'threedragonante';
    }

    // ------------------------------------------------------------------
    // Setup
    // ------------------------------------------------------------------

    protected function setupNewGame($players, $options = [])
    {
        $gameinfos = $this->getGameinfos();
        $colors = $gameinfos['player_colors'];
        $values = [];
        foreach ($players as $pid => $player) {
            $color = array_shift($colors);
            $values[] = vsprintf("('%s','%s','%s','%s','%s')", [
                $pid, $color, $player['player_canal'],
                addslashes($player['player_name']), addslashes($player['player_avatar']),
            ]);
        }
        static::DbQuery('INSERT INTO player (player_id, player_color, player_canal, player_name, player_avatar) VALUES ' . implode(',', $values));
        $this->reattributeColorsBasedOnPreferences($players, $gameinfos['player_colors']);
        $this->reloadPlayersBasicInfos();

        // Seat order: player_no ascending; the next seat is the player to your left.
        $seats = array_map('intval', array_keys($this->getCollectionFromDb('SELECT player_id FROM player ORDER BY player_no')));
        $dealer = $seats[bga_rand(0, count($seats) - 1)];
        $state = Engine::newState($seats, $dealer);
        static::DbQuery("INSERT INTO tda_state (id, data) VALUES (1, '" . static::escapeStringForDB(json_encode($state)) . "')");
        static::DbQuery('UPDATE player SET player_score = ' . Engine::START_STACK . ', player_score_aux = 10000');

        $this->initStat('table', 'rounds_played', 0);
        foreach ($seats as $pid) {
            $this->initStat('player', 'pots_won', 0, $pid);
            $this->initStat('player', 'final_stack', 0, $pid);
            $this->initStat('player', 'round_out', 0, $pid);
        }
        $this->activeNextPlayer();
    }

    // ------------------------------------------------------------------
    // Engine persistence
    // ------------------------------------------------------------------

    private function engine(): Engine
    {
        $json = $this->getUniqueValueFromDB('SELECT data FROM tda_state WHERE id = 1');
        $names = [];
        foreach ($this->loadPlayersBasicInfos() as $pid => $p) $names[(int)$pid] = $p['player_name'];
        return new Engine(json_decode($json, true), fn(int $a, int $b) => bga_rand($a, $b), $names);
    }

    /** Save engine state, send log lines and fresh snapshots, update scores. */
    private function flush(Engine $e): void
    {
        foreach ($e->events as $ev) {
            if ($ev['to'] === null) $this->notifyAllPlayers('log', $ev['msg'], $ev['args']);
            else $this->notifyPlayer($ev['to'], 'log', $ev['msg'], $ev['args']);
        }
        $e->events = [];
        static::DbQuery("UPDATE tda_state SET data = '" . static::escapeStringForDB(json_encode($e->s)) . "' WHERE id = 1");

        // Spectators get the public view; each player gets their own (with their hand).
        $this->notifyAllPlayers('state', '', ['view' => $e->view(null)]);
        foreach (array_keys($e->s['players']) as $pid) {
            $this->notifyPlayer((int)$pid, 'privateState', '', ['view' => $e->view((int)$pid)]);
        }
        foreach ($e->scores() as $pid => [$score, $aux]) {
            static::DbQuery("UPDATE player SET player_score = $score, player_score_aux = $aux WHERE player_id = $pid");
        }
    }

    // ------------------------------------------------------------------
    // States
    // ------------------------------------------------------------------

    public function stNext(): void
    {
        $e = $this->engine();
        $e->run();
        $this->flush($e);
        if ($e->s['over']) {
            $this->setStat($e->s['round'], 'rounds_played');
            foreach ($e->s['players'] as $pid => $pl) {
                $this->setStat($pl['pots'], 'pots_won', (int)$pid);
                $this->setStat($pl['stack'], 'final_stack', (int)$pid);
                $this->setStat((int)($pl['outRound'] ?? 0), 'round_out', (int)$pid);
            }
            $this->gamestate->nextState('endGame');
            return;
        }
        $pid = $e->s['pending']['pid'];
        $this->giveExtraTime($pid);
        $this->gamestate->changeActivePlayer($pid);
        $this->gamestate->nextState('decide');
    }

    public function argDecision(): array
    {
        $p = $this->engine()->s['pending'];
        if ($p === null) return [];
        return [
            'desc' => ['log' => $p['prompt'], 'args' => $p['args']],
            '_private' => ['active' => ['options' => $p['options']]],
        ];
    }

    // ------------------------------------------------------------------
    // Player actions
    // ------------------------------------------------------------------

    /** $choice: an option id from the decision args, with ':' sent as '_'. */
    public function actChoose(string $choice): void
    {
        $pid = (int)$this->getActivePlayerId();
        $e = $this->engine();
        try {
            $e->answer($pid, str_replace('_', ':', $choice));
        } catch (EngineError $ex) {
            throw new \BgaUserException($ex->getMessage());
        }
        $this->flush($e);
        $this->gamestate->nextState('next');
    }

    // ------------------------------------------------------------------
    // Framework hooks
    // ------------------------------------------------------------------

    protected function getAllDatas(): array
    {
        $cur = (int)$this->getCurrentPlayerId();
        $e = $this->engine();
        $isPlayer = isset($e->s['players'][$cur]);
        return [
            'players' => $this->getCollectionFromDb('SELECT player_id id, player_score score FROM player'),
            'view' => $e->view($isPlayer ? $cur : null),
            'cards' => Cards::all(),
        ];
    }

    public function getGameProgression()
    {
        return $this->engine()->progression();
    }

    protected function zombieTurn(array $state, int $active_player): void
    {
        if ($state['name'] !== 'decision') {
            throw new \feException('Zombie mode not supported at this game state: ' . $state['name']);
        }
        $e = $this->engine();
        $choice = $e->defaultChoice();
        if ($choice !== null) $e->answer($active_player, $choice);
        $this->flush($e);
        $this->gamestate->nextState('next');
    }

    public function upgradeTableDb($from_version)
    {
    }
}
