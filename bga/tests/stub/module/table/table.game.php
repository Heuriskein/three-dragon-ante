<?php
// Minimal stand-in for BGA's Table, enough to drive Game.php through its state machine.
function bga_rand(int $a, int $b): int { return mt_rand($a, $b); }
function clienttranslate(string $s): string { return $s; }
function totranslate(string $s): string { return $s; }
class BgaUserException extends Exception {}
class feException extends Exception {}

class FakeGamestate {
    public array $states; public int $cur = 1; public ?int $active = null; public Table $game;
    public function changeActivePlayer($p) { $this->active = (int)$p; }
    public function state(): array { return $this->states[$this->cur]; }
    public function nextState(string $tr) {
        $st = $this->states[$this->cur];
        $this->cur = $st['transitions'][$tr] ?? throw new Exception("bad transition $tr from {$st['name']}");
        $this->enter();
    }
    public function enter() {
        $st = $this->states[$this->cur];
        if ($st['type'] === 'game') { $this->game->{$st['action']}(); }
    }
}

abstract class Table {
    public static array $db = ['state' => null, 'players' => []];
    public static array $notifs = [];
    public FakeGamestate $gamestate;
    public function __construct() { $this->gamestate = new FakeGamestate(); $this->gamestate->game = $this; }
    public function initGameStateLabels($x) {}
    public static function escapeStringForDB($s) { return addslashes($s); }
    public static function DbQuery(string $sql) {
        if (preg_match("/^INSERT INTO tda_state \(id, data\) VALUES \(1, '(.*)'\)$/s", $sql, $m)) { self::$db['state'] = stripslashes($m[1]); return; }
        if (preg_match("/^UPDATE tda_state SET data = '(.*)' WHERE id = 1$/s", $sql, $m)) { self::$db['state'] = stripslashes($m[1]); return; }
        if (str_starts_with($sql, 'INSERT INTO player')) {
            preg_match_all("/\('(\d+)','(\w+)','[^']*','([^']*)','[^']*'\)/", $sql, $mm, PREG_SET_ORDER);
            $no = 1; foreach ($mm as $m) self::$db['players'][(int)$m[1]] = ['player_name' => $m[3], 'player_no' => $no++, 'score' => 0, 'aux' => 0];
            return;
        }
        if (preg_match('/^UPDATE player SET player_score = (\d+), player_score_aux = (\d+)( WHERE player_id = (\d+))?$/', $sql, $m)) {
            foreach (self::$db['players'] as $pid => &$p) if (!isset($m[4]) || $pid == $m[4]) { $p['score'] = (int)$m[1]; $p['aux'] = (int)$m[2]; }
            return;
        }
        throw new Exception("Unhandled SQL: " . substr($sql, 0, 80));
    }
    public function getUniqueValueFromDB($sql) { return self::$db['state']; }
    public function getCollectionFromDb($sql) {
        $out = [];
        $ps = self::$db['players']; uasort($ps, fn($a, $b) => $a['player_no'] <=> $b['player_no']);
        foreach ($ps as $pid => $p) $out[$pid] = ['id' => $pid, 'player_id' => $pid, 'score' => $p['score']];
        return $out;
    }
    public function getGameinfos() { include __DIR__ . '/../../../../threedragonante/gameinfos.inc.php'; return $gameinfos; }
    public function reattributeColorsBasedOnPreferences($a, $b) {}
    public function reloadPlayersBasicInfos() {}
    public function loadPlayersBasicInfos() { return self::$db['players']; }
    public array $stats = [];
    public function initStat($t, $n, $v, $p = null) { $this->stats[$t][$n][$p ?? 0] = $v; }
    public function setStat($v, $n, $p = null) { $this->stats['x'][$n][$p ?? 0] = $v; }
    public function activeNextPlayer() {}
    public function notifyAllPlayers($type, $msg, $args) { self::$notifs[] = [null, $type, $msg, $args]; json_encode($args, JSON_THROW_ON_ERROR); }
    public function notifyPlayer($p, $type, $msg, $args) { self::$notifs[] = [$p, $type, $msg, $args]; json_encode($args, JSON_THROW_ON_ERROR); }
    public function giveExtraTime($p) {}
    public function getActivePlayerId() { return $this->gamestate->active; }
    public int $currentPlayer = 0;
    public function getCurrentPlayerId() { return $this->currentPlayer; }
}
