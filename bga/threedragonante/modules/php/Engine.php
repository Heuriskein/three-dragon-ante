<?php
/**
 * Three Dragon Ante — Tournament play. Pure rules engine, no BGA dependencies.
 *
 * The engine is a resumable task machine. All state lives in $this->s (plain arrays,
 * JSON-serialisable). Tasks sit on a stack; a task that needs a player's decision puts
 * itself back on the stack and sets $s['pending']. answer() feeds the choice back in.
 *
 * Rules: RULES.md + TOURNAMENT.md (Heuriskein/three-dragon-ante, branch "tournament").
 */
declare(strict_types=1);

namespace Bga\Games\ThreeDragonAnte;

require_once __DIR__ . '/Cards.php';

class EngineError extends \Exception {}

final class Engine
{
    public const START_STACK = 250;
    public const WIN_STACK = 500;
    public const HOARD_PER_PLAYER = 10;
    public const ARROW_PAYMENT = 3;

    public array $s;
    /** @var callable(int,int):int */
    private $rand;
    /** @var array<int,string> */
    private array $names;
    /** Log events: ['to' => ?int, 'msg' => string, 'args' => array] */
    public array $events = [];

    /** Test hook: counts of powers / reactions resolved. */
    public static array $trace = [];

    private ?string $answer = null;
    private ?int $answerFor = null;

    public function __construct(array $state, callable $rand, array $names)
    {
        $this->s = $state;
        $this->rand = $rand;
        $this->names = $names;
    }

    // =====================================================================
    // Setup / public API
    // =====================================================================

    /** @param int[] $seats player ids in seat order (each next one sits to the left). */
    public static function newState(array $seats, int $firstDealer, int $stake = self::START_STACK): array
    {
        $players = [];
        foreach ($seats as $pid) {
            $players[$pid] = [
                'stack' => $stake, 'out' => false, 'outRound' => null,
                'in' => false, 'broke' => false, 'hand' => [], 'tab' => [],
                'jail' => false, 'skip' => false, 'extra' => 0, 'sorc' => false,
                'played' => false, 'done' => false, 'pots' => 0,
            ];
        }
        return [
            'seats' => array_values($seats), 'players' => $players, 'dealer' => $firstDealer,
            'round' => 0, 'lap' => 0, 'deck' => [], 'discard' => [], 'pot' => 0, 'hoard' => 0,
            'hoardAdded' => 0, 'cry' => null, 'crier' => null, 'bet' => null, 'shown' => [],
            'tasks' => [['type' => 'round_start', 'id' => 1]], 'seq' => 1, 'pending' => null,
            'sole' => null, 'winners' => [], 'over' => false, 'phase' => 'setup', 'stake' => $stake,
        ];
    }

    public function run(): void
    {
        $guard = 0;
        while ($this->s['pending'] === null && !$this->s['over']) {
            if (++$guard > 200000) throw new \RuntimeException('Engine: runaway loop');
            $t = array_pop($this->s['tasks']);
            if ($t === null) throw new \RuntimeException('Engine: empty task stack');
            $ans = null;
            if ($this->answer !== null && $t['id'] === $this->answerFor) $ans = $this->answer;
            $this->answer = null;
            $this->answerFor = null;
            $this->{'t_' . $t['type']}($t, $ans);
            if ($this->s['sole'] !== null) {
                // Everyone else folded: drop everything still queued this round.
                $this->s['pending'] = null;
                $this->s['tasks'] = [];
                $this->push(['type' => 'award_sole', 'pid' => $this->s['sole']]);
                $this->s['sole'] = null;
            }
        }
    }

    public function answer(int $pid, string $choice): void
    {
        $p = $this->s['pending'];
        if ($p === null || $p['pid'] !== $pid) throw new EngineError('It is not your decision.');
        if (!in_array($choice, array_column($p['options'], 'id'), true)) throw new EngineError('That choice is not allowed.');
        $top = end($this->s['tasks']);
        if ($top === false || $top['id'] !== $p['task']) throw new \RuntimeException('Engine: pending task mismatch');
        $this->s['pending'] = null;
        $this->answer = $choice;
        $this->answerFor = $p['task'];
        $this->run();
    }

    /** Option a zombie (or a timeout) should take: the first one, which is always the passive choice. */
    public function defaultChoice(): ?string
    {
        return $this->s['pending']['options'][0]['id'] ?? null;
    }

    // =====================================================================
    // Small helpers
    // =====================================================================

    private function push(array $t): int
    {
        if (!isset($t['id'])) $t['id'] = ++$this->s['seq'];
        $this->s['tasks'][] = $t;
        return $t['id'];
    }

    /** Push tasks so they run in the order given. */
    private function seq(array ...$ts): void
    {
        foreach (array_reverse($ts) as $t) $this->push($t);
    }

    private function ask(array $t, int $pid, string $prompt, array $pargs, array $options): void
    {
        $id = $this->push($t);
        $this->s['pending'] = ['pid' => $pid, 'task' => $id, 'prompt' => $prompt, 'args' => $this->i18n($pargs), 'options' => $options];
    }

    /**
     * Ask once and remember the answer under $key in the task. Returns the answer,
     * or null after suspending the task to wait for it. A single option is taken automatically.
     */
    private function q(array &$t, ?string &$ans, string $key, int $pid, string $prompt, array $pargs, array $options): ?string
    {
        if (isset($t['a']) && array_key_exists($key, $t['a'])) return $t['a'][$key];
        if ($ans !== null && ($t['await'] ?? null) === $key) {
            $t['a'][$key] = $ans;
            $ans = null;
            unset($t['await']);
            return $t['a'][$key];
        }
        if (count($options) === 1) {
            $t['a'][$key] = $options[0]['id'];
            return $t['a'][$key];
        }
        $t['await'] = $key;
        $this->ask($t, $pid, $prompt, $pargs, $options);
        return null;
    }

    private function opt(string $id, string $label, array $largs = [], array $extra = []): array
    {
        return ['id' => $id, 'label' => $label, 'largs' => $this->i18n($largs)] + $extra;
    }

    private function i18n(array $args): array
    {
        $keys = [];
        foreach ($args as $k => $_) if (str_starts_with((string)$k, 'card_name')) $keys[] = $k;
        if ($keys) $args['i18n'] = $keys;
        return $args;
    }

    private function log(string $msg, array $args = [], ?int $to = null): void
    {
        $this->events[] = ['to' => $to, 'msg' => $msg, 'args' => $this->i18n($args)];
    }

    private function pn(?int $pid): string { return $pid === null ? '' : ($this->names[$pid] ?? (string)$pid); }
    private function cn(int $c): string { return Cards::name($c); }

    private function rnd(int $min, int $max): int { return ($this->rand)($min, $max); }

    private function &P(int $pid): array { return $this->s['players'][$pid]; }

    /** Players still in the tournament, seat order. */
    private function active(): array
    {
        return array_values(array_filter($this->s['seats'], fn($p) => !$this->s['players'][$p]['out']));
    }

    /** Players still in this round, seat order. */
    private function inP(): array
    {
        return array_values(array_filter($this->s['seats'], fn($p) => !$this->s['players'][$p]['out'] && $this->s['players'][$p]['in']));
    }

    private function isIn(int $p): bool { return !$this->s['players'][$p]['out'] && $this->s['players'][$p]['in']; }

    /** $list reordered to start at $start (or the first member to its left) going left. */
    private function orderFrom(int $start, array $list): array
    {
        $seats = $this->s['seats'];
        $n = count($seats);
        $i0 = array_search($start, $seats, true);
        $out = [];
        for ($k = 0; $k < $n; $k++) {
            $p = $seats[($i0 + $k) % $n];
            if (in_array($p, $list, true)) $out[] = $p;
        }
        return $out;
    }

    /** First member of $list strictly to the left of $p. */
    private function leftOf(int $p, array $list): ?int
    {
        $seats = $this->s['seats'];
        $n = count($seats);
        $i0 = array_search($p, $seats, true);
        for ($k = 1; $k <= $n; $k++) {
            $q = $seats[($i0 + $k) % $n];
            if (in_array($q, $list, true)) return $q;
        }
        return null;
    }

    /** Other players still in, starting at $a's left. */
    private function others(int $a): array
    {
        return array_values(array_filter($this->orderFrom($a, $this->inP()), fn($p) => $p !== $a));
    }

    private function leader(): ?int
    {
        $c = $this->s['crier'];
        if ($c === null) return null;
        if ($this->isIn($c)) return $c;
        return $this->leftOf($c, $this->inP());
    }

    private function hasUp(int $p, string $key): bool
    {
        if (!$this->isIn($p)) return false;
        foreach ($this->s['players'][$p]['tab'] as $e) {
            if (!$e['fd'] && Cards::key($e['c']) === $key) return true;
        }
        return false;
    }

    private function anyUp(string $key): bool
    {
        foreach ($this->inP() as $p) if ($this->hasUp($p, $key)) return true;
        return false;
    }

    /** The value of the cry, after The Herald / Temperance. */
    private function cv(): int
    {
        if ($this->s['cry'] === null) return 0;
        $h = $this->anyUp('herald');
        $tm = $this->anyUp('temperance');
        if ($h && !$tm) return 9;
        if ($tm && !$h) return 1;
        return Cards::rank($this->s['cry']['c']);
    }

    /** The Goddess: is player $p ignored by $a's on-play power? */
    private function ign(int $p, int $a): bool { return $p !== $a && $this->hasUp($p, 'goddess'); }

    private function cardIgn(int $owner, int $c, int $a): bool
    {
        return $this->ign($owner, $a) && Cards::key($c) !== 'goddess';
    }

    /** The Blacksmith: are $owner's cards safe from being discarded or moved by $a's power? */
    private function prot(int $owner, int $a): bool { return $owner !== $a && $this->hasUp($owner, 'blacksmith'); }

    /** @return array{0:int,1:int}|null [owner, index] */
    private function findTab(int $c): ?array
    {
        foreach ($this->s['players'] as $pid => $pl) {
            foreach ($pl['tab'] as $i => $e) if ($e['c'] === $c) return [$pid, $i];
        }
        return null;
    }

    private function tabEntry(int $c): ?array
    {
        $f = $this->findTab($c);
        return $f ? $this->s['players'][$f[0]]['tab'][$f[1]] : null;
    }

    /** Remove a card from whatever tableau it is in and return its entry. */
    private function takeFromTab(int $c): ?array
    {
        $f = $this->findTab($c);
        if (!$f) return null;
        [$p, $i] = $f;
        $e = $this->s['players'][$p]['tab'][$i];
        array_splice($this->s['players'][$p]['tab'], $i, 1);
        return $e;
    }

    private function discardFromTab(int $c): void
    {
        $f = $this->findTab($c);
        if (!$f) return;
        $owner = $f[0];
        $this->takeFromTab($c);
        $this->s['discard'][] = $c;
        $this->log(clienttranslate('${card_name} is discarded from ${player_name}\'s tableau'), ['card_name' => $this->cn($c), 'player_name' => $this->pn($owner)]);
    }

    private function draw(int $p): ?int
    {
        $c = array_pop($this->s['deck']);
        if ($c === null) {
            $this->log(clienttranslate('The deck is empty: ${player_name} draws nothing'), ['player_name' => $this->pn($p)]);
            return null;
        }
        $this->s['players'][$p]['hand'][] = $c;
        $this->log(clienttranslate('${player_name} draws a card'), ['player_name' => $this->pn($p)]);
        $this->log(clienttranslate('You draw ${card_name}'), ['card_name' => $this->cn($c)], $p);
        return $c;
    }

    private function removeFromHand(int $p, int $c): void
    {
        $h = &$this->s['players'][$p]['hand'];
        $i = array_search($c, $h, true);
        if ($i !== false) array_splice($h, $i, 1);
    }

    private function handOpts(int $p, string $label = '${card_name}'): array
    {
        $o = [];
        foreach ($this->s['players'][$p]['hand'] as $c) $o[] = $this->opt("h:$c", $label, ['card_name' => $this->cn($c)], ['card' => $c]);
        return $o;
    }

    /** Options naming cards the asker can see but that aren't in their hand on screen. */
    private function cardListOpts(array $cards, string $prefix = 'x'): array
    {
        $o = [];
        foreach ($cards as $c) $o[] = $this->opt("$prefix:$c", '${card_name}', ['card_name' => $this->cn($c)], ['card' => $c]);
        return $o;
    }

    private function playerOpt(int $p): array
    {
        return $this->opt("p:$p", '${player_name}', ['player_name' => $this->pn($p)], ['player' => $p]);
    }

    /** Option for a card in a tableau, addressed by position so face-down identities don't leak. */
    private function tabOpt(int $c, int $viewer): array
    {
        [$owner, $i] = $this->findTab($c);
        $e = $this->s['players'][$owner]['tab'][$i];
        if ($e['fd'] && $owner !== $viewer) {
            return $this->opt("t:$owner:$i", clienttranslate('a face-down card of ${player_name}'), ['player_name' => $this->pn($owner)], ['pos' => [$owner, $i]]);
        }
        return $this->opt("t:$owner:$i", clienttranslate('${card_name} (${player_name})'), ['card_name' => $this->cn($c), 'player_name' => $this->pn($owner)], ['pos' => [$owner, $i]]);
    }

    private function parseTab(string $id): int
    {
        [, $owner, $i] = explode(':', $id);
        return $this->s['players'][(int)$owner]['tab'][(int)$i]['c'];
    }

    /** All cards in in-players' tableaus, as card ids. */
    private function tableauCards(): array
    {
        $out = [];
        foreach ($this->inP() as $p) foreach ($this->s['players'][$p]['tab'] as $e) $out[] = $e['c'];
        return $out;
    }

    // ---------------------------------------------------------------------
    // Money
    // ---------------------------------------------------------------------

    private function goBrokeIfEmpty(int $p): void
    {
        $pl = &$this->P($p);
        if ($pl['stack'] <= 0 && !$pl['broke']) {
            $pl['stack'] = 0;
            $pl['broke'] = true;
            $this->log(clienttranslate('${player_name} is broke for the rest of the round'), ['player_name' => $this->pn($p)]);
        }
    }

    /** Pay into the pot. A broke player pays nothing. Returns the amount paid. */
    private function payPot(int $p, int $amt, string $why = ''): int
    {
        $pl = &$this->P($p);
        if ($amt <= 0) return 0;
        if ($pl['broke']) {
            $this->log(clienttranslate('${player_name} is broke and pays nothing'), ['player_name' => $this->pn($p)]);
            return 0;
        }
        $paid = min($amt, $pl['stack']);
        $pl['stack'] -= $paid;
        $this->s['pot'] += $paid;
        $this->log(clienttranslate('${player_name} pays ${amount} into the pot'), ['player_name' => $this->pn($p), 'amount' => $paid]);
        $this->goBrokeIfEmpty($p);
        return $paid;
    }

    /** Player-to-player payment. Broke payers pay nothing; broke recipients receive nothing (payer keeps it). */
    private function payPlayer(int $from, int $to, int $amt): int
    {
        if ($amt <= 0 || $from === $to) return 0;
        $f = &$this->P($from);
        if ($f['broke']) {
            $this->log(clienttranslate('${player_name} is broke and pays nothing'), ['player_name' => $this->pn($from)]);
            return 0;
        }
        if ($this->s['players'][$to]['broke']) {
            $this->log(clienttranslate('${player_name2} is broke, so ${player_name} keeps the dragons'), ['player_name' => $this->pn($from), 'player_name2' => $this->pn($to)]);
            return 0;
        }
        $paid = min($amt, $f['stack']);
        $f['stack'] -= $paid;
        $this->s['players'][$to]['stack'] += $paid;
        $this->log(clienttranslate('${player_name} pays ${amount} to ${player_name2}'), ['player_name' => $this->pn($from), 'player_name2' => $this->pn($to), 'amount' => $paid]);
        $this->goBrokeIfEmpty($from);
        return $paid;
    }

    /** Take from the pot (never the hoard). Broke players take nothing. */
    private function takePot(int $p, int $amt): int
    {
        if ($amt <= 0) return 0;
        if ($this->s['players'][$p]['broke']) {
            $this->log(clienttranslate('${player_name} is broke and takes nothing'), ['player_name' => $this->pn($p)]);
            return 0;
        }
        $t = min($amt, $this->s['pot']);
        $this->s['pot'] -= $t;
        $this->s['players'][$p]['stack'] += $t;
        $this->log(clienttranslate('${player_name} takes ${amount} from the pot'), ['player_name' => $this->pn($p), 'amount' => $t]);
        return $t;
    }

    private function fold(int $p): void
    {
        if (!$this->isIn($p)) return;
        if ($this->hasUp($p, 'pilgrim')) {
            $this->log(clienttranslate('The Pilgrim: ${player_name} takes the cry from the pot while folding'), ['player_name' => $this->pn($p)]);
            $this->takePot($p, $this->cv());
        }
        $pl = &$this->P($p);
        $pl['in'] = false;
        foreach ($pl['tab'] as $e) $this->s['discard'][] = $e['c'];
        foreach ($pl['hand'] as $c) $this->s['discard'][] = $c;
        $cards = array_merge(array_column($pl['tab'], 'c'), $pl['hand']);
        $pl['tab'] = [];
        $pl['hand'] = [];
        if ($this->s['cry'] !== null && $this->s['cry']['owner'] === $p) $this->s['cry']['owner'] = null;
        $this->log(clienttranslate('${player_name} folds'), ['player_name' => $this->pn($p)]);
        if ($cards) {
            $this->log(clienttranslate('${player_name}\'s cards go face up to the discard pile: ${card_list}'), [
                'player_name' => $this->pn($p), 'card_list' => $this->cardList($cards)]);
        }
        $left = $this->inP();
        if (count($left) === 1) $this->s['sole'] = $left[0];
    }

    /** A loggable, translatable list of card names. */
    private function cardList(array $cards): array
    {
        $log = [];
        $args = ['i18n' => []];
        foreach (array_values($cards) as $i => $c) {
            $log[] = '${c' . $i . '}';
            $args['c' . $i] = $this->cn($c);
            $args['i18n'][] = 'c' . $i;
        }
        return ['log' => implode(', ', $log), 'args' => $args];
    }

    // =====================================================================
    // Round flow
    // =====================================================================

    private function t_round_start(array $t, ?string $ans): void
    {
        $redeal = !empty($t['redeal']);
        $active = $this->active();
        if (!$redeal) {
            $this->s['round']++;
            $add = self::HOARD_PER_PLAYER * count($active);
            $this->s['hoard'] += $add;
            $this->s['hoardAdded'] += $add;
            foreach ($active as $p) $this->s['players'][$p]['broke'] = false;
            $this->log(clienttranslate('Round ${round}: ${player_name} deals. The bank adds ${amount} to the hoard (now ${hoard})'), [
                'round' => $this->s['round'], 'player_name' => $this->pn($this->s['dealer']), 'amount' => $add, 'hoard' => $this->s['hoard']]);
        } else {
            $this->log(clienttranslate('Everyone passed the arrow: ${player_name} deals again'), ['player_name' => $this->pn($this->s['dealer'])]);
        }
        foreach ($active as $p) {
            $pl = &$this->P($p);
            $pl['in'] = true; $pl['hand'] = []; $pl['tab'] = [];
            $pl['jail'] = false; $pl['skip'] = false; $pl['extra'] = 0; $pl['sorc'] = false;
            $pl['played'] = false; $pl['done'] = false;
            unset($pl);
        }
        $this->s['cry'] = null; $this->s['crier'] = null; $this->s['lap'] = 0; $this->s['bet'] = null;
        $this->s['discard'] = []; $this->s['shown'] = []; $this->s['winners'] = [];
        $this->s['phase'] = 'cry';
        $deck = range(1, count(Cards::all()));
        for ($i = count($deck) - 1; $i > 0; $i--) {
            $j = $this->rnd(0, $i);
            [$deck[$i], $deck[$j]] = [$deck[$j], $deck[$i]];
        }
        $this->s['deck'] = $deck;
        $order = $this->orderFrom($this->leftOf($this->s['dealer'], $active), $active);
        for ($k = 0; $k < 3; $k++) foreach ($order as $p) $this->s['players'][$p]['hand'][] = array_pop($this->s['deck']);
        $first = $order[0];
        $this->push(['type' => 'arrow', 'pid' => $first, 'first' => $first]);
    }

    private function t_arrow(array $t, ?string $ans): void
    {
        $p = $t['pid'];
        $opts = [$this->opt('pass', clienttranslate('Pass the arrow (pay ${amount} to each other player)'), ['amount' => self::ARROW_PAYMENT])];
        $opts = array_merge($opts, $this->handOpts($p, clienttranslate('Cry with ${card_name}')));
        $v = $this->q($t, $ans, 'arrow', $p, clienttranslate('must cry (play a card into the nest) or pass the arrow'), [], $opts);
        if ($v === null) return;
        if ($v === 'pass') {
            $this->log(clienttranslate('${player_name} passes the arrow'), ['player_name' => $this->pn($p)]);
            foreach ($this->orderFrom($p, $this->active()) as $q) if ($q !== $p) $this->payPlayer($p, $q, self::ARROW_PAYMENT);
            $next = $this->leftOf($p, $this->active());
            if ($next === $t['first']) {
                $this->push(['type' => 'round_start', 'redeal' => true]);
            } else {
                $this->push(['type' => 'arrow', 'pid' => $next, 'first' => $t['first']]);
            }
            return;
        }
        $c = (int)substr($v, 2);
        $this->removeFromHand($p, $c);
        $this->s['cry'] = ['c' => $c, 'owner' => $p, 'seat' => $p];
        $this->s['crier'] = $p;
        $this->s['phase'] = 'ante';
        $this->log($c === Cards::idOf('dragon') ? clienttranslate('${player_name} ROARS: cries with ${card_name}! The ante is ${amount}')
            : clienttranslate('${player_name} cries with ${card_name}. The ante is ${amount}'),
            ['player_name' => $this->pn($p), 'card_name' => $this->cn($c), 'amount' => Cards::rank($c)]);
        $this->push(['type' => 'ante', 'i' => 0, 'order' => $this->orderFrom($p, $this->inP())]);
    }

    private function t_ante(array $t, ?string $ans): void
    {
        while ($t['i'] < count($t['order'])) {
            $p = $t['order'][$t['i']];
            if ($p === $this->s['crier']) {
                $this->payPot($p, $this->cv());
            } elseif ($this->isIn($p)) {
                if ($this->s['players'][$p]['broke']) {
                    $this->log(clienttranslate('${player_name} is broke: stays in without paying the ante'), ['player_name' => $this->pn($p)]);
                } else {
                    $v = $this->q($t, $ans, 'ante' . $t['i'], $p, clienttranslate('must pay the ante (${amount}) or fold'), ['amount' => $this->cv()], [
                        $this->opt('fold', clienttranslate('Fold')),
                        $this->opt('pay', clienttranslate('Pay the ante (${amount})'), ['amount' => $this->cv()]),
                    ]);
                    if ($v === null) return;
                    if ($v === 'pay') $this->payPot($p, $this->cv());
                    else { $this->fold($p); if ($this->s['sole'] !== null) return; }
                }
            }
            $t['i']++;
        }
        $this->push(['type' => 'lap', 'n' => 1]);
    }

    private function t_lap(array $t, ?string $ans): void
    {
        $n = $t['n'];
        $this->s['lap'] = $n;
        $this->s['phase'] = 'lap';
        foreach ($this->inP() as $p) { $this->s['players'][$p]['played'] = false; $this->s['players'][$p]['done'] = false; }
        $crier = $this->s['crier'];
        if ($n === 1 && $this->isIn($crier)) { $this->s['players'][$crier]['played'] = true; $this->s['players'][$crier]['done'] = true; }
        $this->log(clienttranslate('Lap ${n} begins'), ['n' => $n]);
        $tasks = [];
        foreach ($this->orderFrom($this->leader(), $this->inP()) as $p) {
            if ($n === 1 && $p === $crier) continue;
            $tasks[] = ['type' => 'turn', 'pid' => $p];
        }
        $tasks[] = ['type' => 'betting', 'kind' => 'lap'];
        $tasks[] = $n < 3 ? ['type' => 'lap', 'n' => $n + 1] : ['type' => 'prestige'];
        $this->seq(...$tasks);
    }

    private function t_turn(array $t, ?string $ans): void
    {
        $p = $t['pid'];
        if (!$this->isIn($p)) return;
        $pl = &$this->P($p);
        $pl['done'] = true;
        if ($pl['jail']) {
            $pl['jail'] = false;
            $pl['extra']++;
            $this->log(clienttranslate('${player_name} is jailed and skips this turn'), ['player_name' => $this->pn($p)]);
            return;
        }
        if ($pl['skip']) {
            $pl['skip'] = false;
            $this->log(clienttranslate('${player_name} skips this turn (The Juggler)'), ['player_name' => $this->pn($p)]);
            return;
        }
        $plays = 1 + $pl['extra'];
        $pl['extra'] = 0;
        if (!$pl['hand']) {
            $this->log(clienttranslate('${player_name} has no cards to play'), ['player_name' => $this->pn($p)]);
            return;
        }
        $this->seq(...array_fill(0, $plays, ['type' => 'play_card', 'pid' => $p]));
    }

    private function t_play_card(array $t, ?string $ans): void
    {
        $p = $t['pid'];
        if (!$this->isIn($p) || !$this->s['players'][$p]['hand']) return;
        $v = $this->q($t, $ans, 'card', $p, clienttranslate('must play a card'), [], $this->handOpts($p, clienttranslate('Play ${card_name}')));
        if ($v === null) return;
        $c = (int)substr($v, 2);
        $this->playFromHand($p, $c);
    }

    private function playFromHand(int $p, int $c): void
    {
        $this->removeFromHand($p, $c);
        $fd = $this->hasUp($p, 'hermit') && Cards::key($c) !== 'hermit';
        $pl = &$this->P($p);
        $pl['tab'][] = ['c' => $c, 'fd' => $fd];
        $pl['played'] = true;
        $suppressed = false;
        if ($pl['sorc']) { $pl['sorc'] = false; $suppressed = true; }
        unset($pl);
        if ($fd) {
            $this->log(clienttranslate('${player_name} plays a card face down (The Hermit)'), ['player_name' => $this->pn($p)]);
            $this->log(clienttranslate('You play ${card_name} face down'), ['card_name' => $this->cn($c)], $p);
            return;
        }
        $this->log(clienttranslate('${player_name} plays ${card_name}'), ['player_name' => $this->pn($p), 'card_name' => $this->cn($c)]);
        if (!Cards::hasOnPlay($c)) return;
        if ($suppressed) {
            $this->log(clienttranslate('The Sorcerer: ${card_name}\'s on-play power does not activate'), ['card_name' => $this->cn($c)]);
            return;
        }
        $this->push(['type' => 'queen_check', 'actor' => $p, 'card' => $c, 'i' => 0]);
    }

    private function t_queen_check(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $cands = array_values(array_filter($this->others($a), fn($q) => $this->hasUp($q, 'queen')));
        foreach ($cands as $q) {
            $v = $this->q($t, $ans, "queen$q", $q, clienttranslate('may discard The Queen to cancel ${card_name}'), ['card_name' => $this->cn($t['card'])], [
                $this->opt('no', clienttranslate('Let it resolve')),
                $this->opt('yes', clienttranslate('Discard The Queen to cancel it')),
            ]);
            if ($v === null) return;
            if ($v === 'yes') {
                self::$trace['QUEEN'] = (self::$trace['QUEEN'] ?? 0) + 1;
                $this->log(clienttranslate('${player_name} uses The Queen to cancel ${card_name}'), ['player_name' => $this->pn($q), 'card_name' => $this->cn($t['card'])]);
                $this->discardFromTab(Cards::idOf('queen'));
                return;
            }
        }
        $this->push(['type' => 'power', 'actor' => $a, 'key' => Cards::key($t['card']), 'src' => $t['card']]);
    }

    // ---------------------------------------------------------------------
    // Betting
    // ---------------------------------------------------------------------

    private function t_betting(array $t, ?string $ans): void
    {
        if (empty($t['init'])) {
            $t['init'] = 1;
            $this->s['phase'] = 'betting';
            $this->log($t['kind'] === 'king' ? clienttranslate('The King: an extra betting round begins') : clienttranslate('Betting round'), []);
            foreach ($this->orderFrom($this->leader(), $this->inP()) as $p) {
                if ($this->hasUp($p, 'devil')) {
                    $this->log(clienttranslate('The Devil: ${player_name} pays the cry instead of betting'), ['player_name' => $this->pn($p)]);
                    $this->payPot($p, $this->cv());
                }
            }
            $t['cur'] = 0;
            $t['contrib'] = [];
            $t['toAct'] = $this->bettors($this->leader());
            $t['n'] = 0;
            $this->s['bet'] = ['cur' => 0, 'contrib' => []];
        }
        while ($t['toAct']) {
            $p = $t['toAct'][0];
            if (!$this->isIn($p) || $this->hasUp($p, 'devil')) { array_shift($t['toAct']); continue; }
            $cv = $this->cv();
            $broke = $this->s['players'][$p]['broke'];
            $mine = $t['contrib'][$p] ?? 0;
            $need = $t['cur'] - $mine;
            $opts = [];
            if ($t['cur'] === 0) {
                $opts[] = $this->opt('brood', clienttranslate('Brood'));
                if (!$broke) for ($x = 1; $x <= $cv; $x++) $opts[] = $this->opt("bet:$x", clienttranslate('Bet ${amount}'), ['amount' => $x]);
                $prompt = clienttranslate('may brood or bet (up to ${amount})');
            } else {
                $opts[] = $this->opt('fold', clienttranslate('Fold'));
                $opts[] = $this->opt('call', $broke ? clienttranslate('Call (broke: free)') : clienttranslate('Call ${amount}'), ['amount' => $need]);
                if (!$broke) for ($x = 1; $x <= $cv; $x++) $opts[] = $this->opt("raise:$x", clienttranslate('Raise ${amount}'), ['amount' => $x]);
                $prompt = clienttranslate('must call ${amount}, raise or fold');
            }
            $v = $this->q($t, $ans, 'b' . $t['n'], $p, $prompt, ['amount' => $t['cur'] === 0 ? $cv : $need], $opts);
            if ($v === null) return;
            $t['n']++;
            array_shift($t['toAct']);
            if ($v === 'brood') {
                $this->log(clienttranslate('${player_name} broods'), ['player_name' => $this->pn($p)]);
            } elseif ($v === 'call') {
                $this->log(clienttranslate('${player_name} calls'), ['player_name' => $this->pn($p)]);
                $this->payPot($p, $need);
                $t['contrib'][$p] = $t['cur'];
            } elseif ($v === 'fold') {
                $this->fold($p);
                if ($this->s['sole'] !== null) return;
            } else {
                [$kind, $x] = explode(':', $v);
                $x = (int)$x;
                $t['cur'] += $x;
                $this->log($kind === 'bet' ? clienttranslate('${player_name} bets ${amount}') : clienttranslate('${player_name} raises by ${amount}'),
                    ['player_name' => $this->pn($p), 'amount' => $x]);
                $this->payPot($p, $t['cur'] - $mine);
                $t['contrib'][$p] = $t['cur'];
                $t['toAct'] = array_values(array_filter($this->bettors($p), fn($q) => $q !== $p));
            }
            $this->s['bet'] = ['cur' => $t['cur'], 'contrib' => $t['contrib']];
        }
        $this->s['bet'] = null;
        if ($t['kind'] === 'king' && $this->isIn($t['king'])) {
            $this->log(clienttranslate('The King: ${player_name} takes 1 dragon per player still in'), ['player_name' => $this->pn($t['king'])]);
            $this->takePot($t['king'], count($this->inP()));
        }
        $this->s['phase'] = 'lap';
    }

    /** Players who take part in betting, starting at $start going left. */
    private function bettors(?int $start): array
    {
        if ($start === null) return [];
        return array_values(array_filter($this->orderFrom($start, $this->inP()), fn($p) => !$this->hasUp($p, 'devil')));
    }

    // ---------------------------------------------------------------------
    // Prestige, awards, end of round
    // ---------------------------------------------------------------------

    private function t_prestige(array $t, ?string $ans): void
    {
        $this->s['phase'] = 'prestige';
        $this->log(clienttranslate('The prestige'), []);
        foreach ($this->inP() as $p) {
            $pl = &$this->P($p);
            foreach ($pl['hand'] as $c) $pl['tab'][] = ['c' => $c, 'fd' => true];
            $pl['hand'] = [];
            foreach ($pl['tab'] as &$e) {
                if ($e['fd'] && empty($e['rev'])) {
                    $e['rev'] = true;
                    $this->log(clienttranslate('${player_name} reveals a face-down ${card_name} (rank only)'), ['player_name' => $this->pn($p), 'card_name' => $this->cn($e['c'])]);
                }
            }
            unset($e, $pl);
        }
        $hanged = $this->anyUp('hangedman');
        if ($hanged) $this->log(clienttranslate('The Hanged Man: the lowest cards win'), []);
        $vals = [];
        foreach ($this->inP() as $p) $vals[$p] = $this->prestigeValues($p, $hanged);
        $winners = [];
        foreach ($vals as $p => $vp) {
            $beaten = false;
            foreach ($vals as $q => $vq) {
                if ($q !== $p && $this->cmp($vq, $vp, $hanged, $this->hasUp($q, 'champion'), $this->hasUp($p, 'champion')) > 0) { $beaten = true; break; }
            }
            if (!$beaten) $winners[] = $p;
        }
        foreach ($vals as $p => $vp) {
            $this->log(clienttranslate('${player_name} shows: ${ranks}'), ['player_name' => $this->pn($p), 'ranks' => implode(' ', $vp) ?: '-']);
        }
        $cv = $this->cv();
        $outright = count($winners) === 1 ? $winners[0] : null;
        foreach ($this->inP() as $p) {
            if ($this->hasUp($p, 'usurer') && $outright !== $p) {
                $this->log(clienttranslate('The Usurer: ${player_name} didn\'t win outright and pays twice the cry'), ['player_name' => $this->pn($p)]);
                $this->payPot($p, 2 * $cv);
            }
        }
        $this->award($winners);
        if ($outright !== null && $this->hasUp($outright, 'world')) {
            $this->log(clienttranslate('The World: each other player still in pays ${player_name} the cry'), ['player_name' => $this->pn($outright)]);
            foreach ($this->others($outright) as $q) $this->payPlayer($q, $outright, $cv);
        }
        $this->push(['type' => 'round_end']);
    }

    /** Sorted rank list for player $p at the prestige. */
    private function prestigeValues(int $p, bool $hanged): array
    {
        $entries = [];
        foreach ($this->s['players'][$p]['tab'] as $e) $entries[] = ['c' => $e['c'], 'up' => !$e['fd']];
        $cry = $this->s['cry'];
        if ($cry !== null && $cry['owner'] === $p) $entries[] = ['c' => $cry['c'], 'up' => false];
        $vals = [];
        foreach ($entries as $i => $e) {
            $r = Cards::rank($e['c']);
            $key = Cards::key($e['c']);
            if (!$hanged && $e['up'] && $key === 'lovers') {
                foreach ($entries as $j => $f) if ($j !== $i && Cards::rank($f['c']) === 7) { $r = 14; break; }
            }
            if (!$hanged && $e['up'] && $key === 'prince') {
                foreach ($this->inP() as $q) {
                    if ($q === $p) continue;
                    $has = in_array(Cards::idOf('king'), array_column($this->s['players'][$q]['tab'], 'c'), true)
                        || ($cry !== null && $cry['owner'] === $q && Cards::key($cry['c']) === 'king');
                    if ($has) { $r = 13; break; }
                }
            }
            $vals[] = $r;
        }
        $hanged ? sort($vals) : rsort($vals);
        return $vals;
    }

    /** >0 if A beats B. */
    private function cmp(array $a, array $b, bool $hanged, bool $champA, bool $champB): int
    {
        if ($a && $b && $a[0] === $b[0] && $champA !== $champB) return $champA ? 1 : -1;
        $n = max(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            if (!isset($a[$i])) return -1;
            if (!isset($b[$i])) return 1;
            if ($a[$i] !== $b[$i]) return ($hanged ? $a[$i] < $b[$i] : $a[$i] > $b[$i]) ? 1 : -1;
        }
        return 0;
    }

    private function award(array $winners): void
    {
        $total = $this->s['pot'] + $this->s['hoard'];
        $ordered = $this->orderFrom($this->leftOf($this->s['dealer'], $this->s['seats']), $winners);
        $share = intdiv($total, count($ordered));
        $odd = $total - $share * count($ordered);
        foreach ($ordered as $k => $p) {
            $amt = $share + ($k === 0 ? $odd : 0);
            $pl = &$this->P($p);
            $pl['broke'] = false;
            $pl['stack'] += $amt;
            $pl['pots']++;
            unset($pl);
            $this->log(count($ordered) === 1
                ? clienttranslate('${player_name} wins the pot and the hoard: ${amount} dragons')
                : clienttranslate('${player_name} shares the pot and hoard: ${amount} dragons'),
                ['player_name' => $this->pn($p), 'amount' => $amt]);
        }
        $this->s['pot'] = 0;
        $this->s['hoard'] = 0;
        $this->s['winners'] = $ordered;
    }

    private function t_award_sole(array $t, ?string $ans): void
    {
        $this->s['bet'] = null;
        $this->log(clienttranslate('Everyone else has folded'), []);
        $this->award([$t['pid']]);
        $this->push(['type' => 'round_end']);
    }

    private function t_round_end(array $t, ?string $ans): void
    {
        $this->s['phase'] = 'end';
        foreach ($this->active() as $p) {
            $pl = &$this->P($p);
            if ($pl['broke'] && !in_array($p, $this->s['winners'], true)) {
                $pl['out'] = true;
                $pl['in'] = false;
                $pl['hand'] = [];
                $pl['tab'] = [];
                $pl['outRound'] = $this->s['round'];
                $this->log(clienttranslate('${player_name} is broke and out of the tournament'), ['player_name' => $this->pn($p)]);
            }
            unset($pl);
        }
        $active = $this->active();
        $max = max(array_map(fn($p) => $this->s['players'][$p]['stack'], $active));
        if ($max >= self::WIN_STACK || count($active) === 1) {
            $this->s['over'] = true;
            $this->s['phase'] = 'over';
            $best = array_values(array_filter($active, fn($p) => $this->s['players'][$p]['stack'] === $max));
            foreach ($best as $p) $this->log(clienttranslate('${player_name} wins the tournament with ${amount} dragons!'), ['player_name' => $this->pn($p), 'amount' => $max]);
            return;
        }
        $this->s['dealer'] = $this->leftOf($this->s['dealer'], $active);
        $this->push(['type' => 'round_start']);
    }

    // ---------------------------------------------------------------------
    // Generic "pay or fold" (Moneylender, Emperor, Highwayman)
    // ---------------------------------------------------------------------

    private function t_pay_or_fold(array $t, ?string $ans): void
    {
        $p = $t['pid'];
        if (!$this->isIn($p)) return;
        $amt = $t['amt'] === 'cry' ? $this->cv() : (int)$t['amt'];
        $to = $t['to'];
        $devil = $this->hasUp($p, 'devil');
        $broke = $this->s['players'][$p]['broke'];
        $pay = function () use ($p, $to, $amt) {
            if ($to === 'pot') $this->payPot($p, $amt); else $this->payPlayer($p, (int)$to, $amt);
        };
        if ($broke && !$devil) {
            $this->log(clienttranslate('${player_name} is broke, can\'t pay to stay in, and must fold'), ['player_name' => $this->pn($p)]);
            $this->fold($p);
            return;
        }
        $free = $broke || ($to !== 'pot' && $this->s['players'][(int)$to]['broke']);
        if ($devil || $free) { $pay(); return; }
        $v = $this->q($t, $ans, 'pf', $p, clienttranslate('${card_name}: must pay ${amount} or fold'), ['card_name' => $this->cn($t['src']), 'amount' => $amt], [
            $this->opt('fold', clienttranslate('Fold')),
            $this->opt('pay', clienttranslate('Pay ${amount}'), ['amount' => $amt]),
        ]);
        if ($v === null) return;
        if ($v === 'pay') $pay(); else $this->fold($p);
    }

    // =====================================================================
    // Targeting (with The Mirror)
    // =====================================================================

    /**
     * Choose a player target. Returns the target, null if suspended, false if there is no valid target.
     * $valid($x) must not itself exclude the actor (The Mirror may send a power back to its user).
     */
    private function pickPlayer(array &$t, ?string &$ans, string $field, callable $valid, string $prompt, array $exclude = []): int|null|false
    {
        $a = $t['actor'];
        if (!empty($t['a'][$field . '!'])) return $t['a'][$field];
        if (!isset($t['a'][$field]) || !is_int($t['a'][$field])) {
            $cands = array_values(array_filter($this->others($a), fn($x) => !$this->ign($x, $a) && !in_array($x, $exclude, true) && $valid($x)));
            if (!$cands) return false;
            $v = $this->q($t, $ans, $field, $a, $prompt, ['card_name' => $this->cn($t['src'])], array_map(fn($x) => $this->playerOpt($x), $cands));
            if ($v === null) return null;
            $t['a'][$field] = (int)substr($v, 2);
        }
        $tg = $t['a'][$field];
        if ($tg !== $a && empty($t['a'][$field . '?']) && $this->hasUp($tg, 'mirror')) {
            $t['a'][$field . '?'] = 1;
            $alts = array_values(array_filter($this->orderFrom($tg, $this->inP()),
                fn($x) => $x !== $tg && !$this->ign($x, $a) && !in_array($x, $exclude, true) && $valid($x)));
            if ($alts) {
                $id = $this->push($t);
                $this->push(['type' => 'mirror', 'owner' => $tg, 'task' => $id, 'field' => $field, 'kind' => 'p', 'alts' => $alts, 'src' => $t['src']]);
                return null;
            }
        }
        $t['a'][$field . '!'] = 1;
        return $t['a'][$field];
    }

    /**
     * Choose a card in a tableau. $cands: valid card ids for the actor; $alts($m): valid ids if The Mirror's owner $m redirects.
     */
    private function pickCard(array &$t, ?string &$ans, string $field, array $cands, callable $alts, string $prompt): int|null|false
    {
        $a = $t['actor'];
        if (!empty($t['a'][$field . '!'])) return $t['a'][$field];
        if (!isset($t['a'][$field]) || !is_int($t['a'][$field])) {
            if (!$cands) return false;
            $v = $this->q($t, $ans, $field, $a, $prompt, ['card_name' => $this->cn($t['src'])], array_map(fn($c) => $this->tabOpt($c, $a), $cands));
            if ($v === null) return null;
            $t['a'][$field] = $this->parseTab($v);
        }
        $c = $t['a'][$field];
        $owner = $this->findTab($c)[0];
        if ($owner !== $a && empty($t['a'][$field . '?']) && $this->hasUp($owner, 'mirror')) {
            $t['a'][$field . '?'] = 1;
            $alt = array_values($alts($owner));
            if ($alt) {
                $id = $this->push($t);
                $this->push(['type' => 'mirror', 'owner' => $owner, 'task' => $id, 'field' => $field, 'kind' => 'c', 'alts' => $alt, 'src' => $t['src']]);
                return null;
            }
        }
        $t['a'][$field . '!'] = 1;
        return $t['a'][$field];
    }

    private function t_mirror(array $t, ?string $ans): void
    {
        $m = $t['owner'];
        $opts = [$this->opt('no', clienttranslate('Don\'t use The Mirror'))];
        foreach ($t['alts'] as $x) {
            if ($t['kind'] === 'p') $opts[] = $this->opt("p:$x", clienttranslate('Redirect to ${player_name}'), ['player_name' => $this->pn($x)], ['player' => $x]);
            else {
                $o = $this->tabOpt($x, $m);
                $o['label'] = clienttranslate('Redirect to ${card_name} (${player_name})');
                if (isset($o['largs']['card_name']) === false) $o['label'] = clienttranslate('Redirect to a face-down card of ${player_name}');
                $opts[] = $o;
            }
        }
        $v = $this->q($t, $ans, 'm', $m, clienttranslate('is targeted by ${card_name} and may discard The Mirror to redirect it'), ['card_name' => $this->cn($t['src'])], $opts);
        if ($v === null) return;
        if ($v === 'no') return;
        $new = $t['kind'] === 'p' ? (int)substr($v, 2) : $this->parseTab($v);
        self::$trace['MIRROR'] = (self::$trace['MIRROR'] ?? 0) + 1;
        $this->log(clienttranslate('${player_name} discards The Mirror to redirect ${card_name}'), ['player_name' => $this->pn($m), 'card_name' => $this->cn($t['src'])]);
        $this->discardFromTab(Cards::idOf('mirror'));
        foreach ($this->s['tasks'] as &$task) {
            if ($task['id'] === $t['task']) { $task['a'][$t['field']] = $new; break; }
        }
        unset($task);
    }

    // =====================================================================
    // Powers
    // =====================================================================

    private function t_power(array $t, ?string $ans): void
    {
        if (!$this->isIn($t['actor'])) return;
        if ($ans === null) self::$trace[$t['key']] = (self::$trace[$t['key']] ?? 0) + 1;
        $this->{'p_' . $t['key']}($t, $ans);
    }

    private function noTarget(array $t): void
    {
        $this->log(clienttranslate('${card_name} has no valid target: no effect'), ['card_name' => $this->cn($t['src'])]);
    }

    /** Face-up cards in a player's tableau (never the nest). */
    private function faceUp(int $p): array
    {
        return array_values(array_map(fn($e) => $e['c'], array_filter($this->s['players'][$p]['tab'], fn($e) => !$e['fd'])));
    }

    private function p_fool(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $filter = fn(int $m) => array_filter($this->tableauCards(), function ($c) use ($a, $m) {
            $owner = $this->findTab($c)[0];
            $e = $this->tabEntry($c);
            return $owner !== $m && !$e['fd'] && Cards::onlyOnPlay($c) && !$this->cardIgn($owner, $c, $a);
        });
        $c = $this->pickCard($t, $ans, 'c', array_values($filter($a)), $filter, clienttranslate('${card_name}: choose a card whose on-play power to copy'));
        if ($c === null) return;
        if ($c === false) { $this->noTarget($t); return; }
        $this->log(clienttranslate('The Fool copies ${card_name}'), ['card_name' => $this->cn($c)]);
        $this->push(['type' => 'power', 'actor' => $a, 'key' => Cards::key($c), 'src' => $t['src']]);
    }

    private function p_assassin(array $t, ?string $ans): void
    {
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => true, clienttranslate('${card_name}: choose a player to fold'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $this->log(clienttranslate('${card_name} targets ${player_name}'), ['card_name' => $this->cn($t['src']), 'player_name' => $this->pn($tg)]);
        $this->payPlayer($t['actor'], $tg, $this->cv());
        $this->fold($tg);
    }

    private function p_miser(array $t, ?string $ans): void
    {
        $this->takePot($t['actor'], intdiv($this->s['pot'], 2));
        $this->fold($t['actor']);
    }

    private function p_witch(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => (bool)$this->s['players'][$x]['hand'], clienttranslate('${card_name}: choose a player whose hand to look at'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $hand = $this->s['players'][$tg]['hand'];
        if (empty($t['a']['seen'])) {
            $t['a']['seen'] = 1;
            $this->log(clienttranslate('The Witch looks at ${player_name}\'s hand'), ['player_name' => $this->pn($tg)]);
            $this->log(clienttranslate('${player_name}\'s hand: ${card_list}'), ['player_name' => $this->pn($tg), 'card_list' => $this->cardList($hand)], $a);
        }
        $v = $this->q($t, $ans, 'd', $a, clienttranslate('${card_name}: choose a card to discard from ${player_name}\'s hand'),
            ['card_name' => $this->cn($t['src']), 'player_name' => $this->pn($tg)], $this->cardListOpts($hand));
        if ($v === null) return;
        $c = (int)substr($v, 2);
        $this->removeFromHand($tg, $c);
        $this->s['discard'][] = $c;
        $this->log(clienttranslate('${card_name} is discarded from ${player_name}\'s hand'), ['card_name' => $this->cn($c), 'player_name' => $this->pn($tg)]);
        $this->draw($tg);
    }

    private function p_moneylender(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $tasks = [];
        foreach ($this->others($a) as $p) if (!$this->ign($p, $a)) $tasks[] = ['type' => 'pay_or_fold', 'pid' => $p, 'amt' => 'cry', 'to' => $a, 'src' => $t['src']];
        if ($tasks) $this->seq(...$tasks);
    }

    private function p_wizard(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $n = count($this->s['players'][$a]['tab']);
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => count($this->s['players'][$x]['tab']) === $n && !$this->prot($x, $a),
            clienttranslate('${card_name}: choose a player to swap tableaus with'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        if ($tg === $a) return;
        $x = $this->s['players'][$a]['tab'];
        $this->s['players'][$a]['tab'] = $this->s['players'][$tg]['tab'];
        $this->s['players'][$tg]['tab'] = $x;
        $this->log(clienttranslate('${player_name} and ${player_name2} swap tableaus'), ['player_name' => $this->pn($a), 'player_name2' => $this->pn($tg)]);
    }

    private function p_executioner(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => $this->faceUp($x) && !$this->prot($x, $a),
            clienttranslate('${card_name}: choose a player whose highest card to discard'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $up = $this->faceUp($tg);
        if (!$up) return;
        $max = max(array_map(fn($c) => Cards::rank($c), $up));
        $top = array_values(array_filter($up, fn($c) => Cards::rank($c) === $max));
        $v = $this->q($t, $ans, 'w', $tg, clienttranslate('${card_name}: choose which of your highest cards is discarded'), ['card_name' => $this->cn($t['src'])],
            array_map(fn($c) => $this->tabOpt($c, $tg), $top));
        if ($v === null) return;
        $this->discardFromTab($this->parseTab($v));
    }

    private function p_necromancer(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        if (!$this->s['discard']) { $this->log(clienttranslate('The discard pile is empty: no effect'), []); return; }
        $v = $this->q($t, $ans, 'c', $a, clienttranslate('${card_name}: choose a card from the discard pile'), ['card_name' => $this->cn($t['src'])],
            $this->cardListOpts(array_reverse($this->s['discard'])));
        if ($v === null) return;
        $c = (int)substr($v, 2);
        if (empty($t['a']['moved'])) {
            $t['a']['moved'] = 1;
            $i = array_search($c, $this->s['discard'], true);
            array_splice($this->s['discard'], $i, 1);
            $this->s['players'][$a]['tab'][] = ['c' => $c, 'fd' => false];
            $this->log(clienttranslate('${player_name} takes ${card_name} from the discard pile into their tableau'), ['player_name' => $this->pn($a), 'card_name' => $this->cn($c)]);
        }
        if (count($this->s['discard']) >= 2) {
            $v2 = $this->q($t, $ans, 'top', $a, clienttranslate('${card_name}: choose which card to leave on top of the discard pile'), ['card_name' => $this->cn($t['src'])],
                $this->cardListOpts(array_reverse($this->s['discard'])));
            if ($v2 === null) return;
            $top = (int)substr($v2, 2);
            $i = array_search($top, $this->s['discard'], true);
            array_splice($this->s['discard'], $i, 1);
            $this->s['discard'][] = $top;
            $this->log(clienttranslate('${card_name} is now on top of the discard pile'), ['card_name' => $this->cn($top)]);
        }
    }

    private function p_taxcollector(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $n = $this->s['cry'] !== null ? 1 : 0;
        foreach ($this->inP() as $p) foreach ($this->s['players'][$p]['tab'] as $e) if (!$this->cardIgn($p, $e['c'], $a)) $n++;
        if ($this->s['pot'] >= $n) {
            $this->log(clienttranslate('The Tax Collector counts ${amount} cards'), ['amount' => $n]);
            $this->takePot($a, $n);
        } else {
            $this->log(clienttranslate('The Tax Collector counts ${amount} cards, but the pot holds fewer'), ['amount' => $n]);
            $this->fold($a);
        }
    }

    private function p_tower(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $hit = [];
        foreach ($this->inP() as $p) {
            if ($this->prot($p, $a)) continue;
            foreach ($this->s['players'][$p]['tab'] as $e) {
                if (!$e['fd'] && Cards::rank($e['c']) >= 11 && !$this->cardIgn($p, $e['c'], $a)) $hit[] = $e['c'];
            }
        }
        if (!$hit) $this->log(clienttranslate('The Tower finds nothing to discard'), []);
        foreach ($hit as $c) $this->discardFromTab($c);
    }

    private function p_magician(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $ok = fn(int $c) => (function () use ($c, $a) {
            $owner = $this->findTab($c)[0];
            return !$this->cardIgn($owner, $c, $a) && !$this->prot($owner, $a);
        })();
        $all = array_values(array_filter($this->tableauCards(), $ok));
        if (count($all) < 2 && !isset($t['a']['c1'])) { $this->noTarget($t); return; }
        $c1 = $this->pickCard($t, $ans, 'c1', $all,
            fn($m) => array_filter($all, fn($c) => $this->findTab($c)[0] !== $m), clienttranslate('${card_name}: choose the first card to swap'));
        if ($c1 === null) return;
        if ($c1 === false) { $this->noTarget($t); return; }
        $rest = array_values(array_filter($this->tableauCards(), fn($c) => $c !== $c1 && $ok($c)));
        $c2 = $this->pickCard($t, $ans, 'c2', $rest,
            fn($m) => array_filter($rest, fn($c) => $this->findTab($c)[0] !== $m), clienttranslate('${card_name}: choose the second card to swap'));
        if ($c2 === null) return;
        if ($c2 === false) { $this->noTarget($t); return; }
        $f1 = $this->findTab($c1);
        $f2 = $this->findTab($c2);
        if (!$f1 || !$f2 || $c1 === $c2) return;
        $e1 = $this->s['players'][$f1[0]]['tab'][$f1[1]];
        $e2 = $this->s['players'][$f2[0]]['tab'][$f2[1]];
        $this->s['players'][$f1[0]]['tab'][$f1[1]] = $e2;
        $this->s['players'][$f2[0]]['tab'][$f2[1]] = $e1;
        $this->log(clienttranslate('The Magician swaps a card of ${player_name} with a card of ${player_name2}'), ['player_name' => $this->pn($f1[0]), 'player_name2' => $this->pn($f2[0])]);
    }

    private function p_devil(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => true, clienttranslate('${card_name}: choose a player to receive The Devil'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        if (empty($t['a']['moved'])) {
            $t['a']['moved'] = 1;
            if ($tg !== $a && ($e = $this->takeFromTab($t['src'])) !== null) {
                $this->s['players'][$tg]['tab'][] = $e;
            }
            $this->log(clienttranslate('The Devil goes into ${player_name}\'s tableau'), ['player_name' => $this->pn($tg)]);
        }
        $v = $this->q($t, $ans, 'f', $tg, clienttranslate('has received The Devil and may fold now'), [], [
            $this->opt('stay', clienttranslate('Stay in')),
            $this->opt('fold', clienttranslate('Fold')),
        ]);
        if ($v === null) return;
        if ($v === 'fold') $this->fold($tg);
    }

    private function p_mercenary(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $filter = fn(int $m) => array_filter($this->tableauCards(), function ($c) use ($a, $m) {
            $owner = $this->findTab($c)[0];
            return $owner !== $m && !$this->cardIgn($owner, $c, $a) && !$this->prot($owner, $a);
        });
        $c = $this->pickCard($t, $ans, 'c', array_values($filter($a)), $filter, clienttranslate('${card_name}: choose a card to buy'));
        if ($c === null) return;
        if ($c === false) { $this->noTarget($t); return; }
        $owner = $this->findTab($c)[0];
        if ($owner === $a) return;
        $this->payPlayer($a, $owner, 5);
        $e = $this->takeFromTab($c);
        $this->s['players'][$a]['tab'][] = $e;
        $this->log($e['fd'] ? clienttranslate('${player_name} takes a face-down card from ${player_name2}')
            : clienttranslate('${player_name} takes ${card_name} from ${player_name2}'),
            ['player_name' => $this->pn($a), 'player_name2' => $this->pn($owner), 'card_name' => $this->cn($c)]);
    }

    private function p_thief(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $filter = fn(int $m) => array_filter($this->tableauCards(), function ($c) use ($a, $m) {
            $owner = $this->findTab($c)[0];
            return $owner !== $m && !$this->cardIgn($owner, $c, $a) && !$this->prot($owner, $a);
        });
        $c = $this->pickCard($t, $ans, 'c', array_values($filter($a)), $filter, clienttranslate('${card_name}: choose a card to swap with'));
        if ($c === null) return;
        if ($c === false) { $this->noTarget($t); return; }
        $f = $this->findTab($c);
        $s = $this->findTab($t['src']);
        if (!$f || !$s || $f[0] === $s[0]) return;
        $ec = $this->s['players'][$f[0]]['tab'][$f[1]];
        $es = $this->s['players'][$s[0]]['tab'][$s[1]];
        $this->s['players'][$f[0]]['tab'][$f[1]] = $es;
        $this->s['players'][$s[0]]['tab'][$s[1]] = $ec;
        $this->log($ec['fd'] ? clienttranslate('${player_name} swaps ${card_name} with a face-down card of ${player_name2}')
            : clienttranslate('${player_name} swaps ${card_name} with ${card_name2} of ${player_name2}'),
            ['player_name' => $this->pn($s[0]), 'player_name2' => $this->pn($f[0]), 'card_name' => $this->cn($t['src']), 'card_name2' => $this->cn($c)]);
    }

    private function p_judge(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $opts = [];
        for ($r = 1; $r <= 13; $r++) $opts[] = $this->opt("r:$r", clienttranslate('Rank ${n}'), ['n' => $r]);
        $v = $this->q($t, $ans, 'r', $a, clienttranslate('${card_name}: name a rank'), ['card_name' => $this->cn($t['src'])], $opts);
        if ($v === null) return;
        $r = (int)substr($v, 2);
        $this->log(clienttranslate('${player_name} names rank ${n}'), ['player_name' => $this->pn($a), 'n' => $r]);
        $hit = [];
        foreach ($this->inP() as $p) {
            if ($this->prot($p, $a)) continue;
            foreach ($this->s['players'][$p]['tab'] as $e) {
                if (!$e['fd'] && $e['c'] !== $t['src'] && Cards::rank($e['c']) === $r && !$this->cardIgn($p, $e['c'], $a)) $hit[] = $e['c'];
            }
        }
        foreach ($hit as $c) $this->discardFromTab($c);
    }

    private function highestUp(int $p): ?int
    {
        $up = $this->faceUp($p);
        if (!$up) return null;
        usort($up, fn($x, $y) => Cards::rank($y) <=> Cards::rank($x));
        return $up[0];
    }

    private function p_knight(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $valid = function ($x) use ($a) {
            $theirs = $this->highestUp($x);
            if ($theirs === null) return false;
            $mine = $this->highestUp($a);
            if ($mine === null || !$this->prot($x, $a)) return true;
            return Cards::rank($theirs) > Cards::rank($mine); // their card would survive
        };
        $tg = $this->pickPlayer($t, $ans, 'p', $valid, clienttranslate('${card_name}: choose a player to challenge'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $mine = $this->highestUp($a);
        $theirs = $this->highestUp($tg);
        if ($theirs === null) return;
        if ($mine === null) { $this->discardFromTab($theirs); return; }
        $this->log(clienttranslate('The Knight: ${card_name} challenges ${card_name2}'), ['card_name' => $this->cn($mine), 'card_name2' => $this->cn($theirs)]);
        $rm = Cards::rank($mine);
        $rt = Cards::rank($theirs);
        if ($rm < $rt) $this->discardFromTab($mine);
        elseif ($rt < $rm) $this->discardFromTab($theirs);
        else { $this->discardFromTab($mine); if ($theirs !== $mine) $this->discardFromTab($theirs); }
    }

    private function p_jailer(array $t, ?string $ans): void
    {
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => !$this->s['players'][$x]['played'] && !$this->s['players'][$x]['done'],
            clienttranslate('${card_name}: choose a player to jail'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $this->s['players'][$tg]['jail'] = true;
        $this->log(clienttranslate('${player_name} is jailed: they skip their turn this lap and play an extra card next turn'), ['player_name' => $this->pn($tg)]);
    }

    private function p_moon(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $parts = array_values(array_filter($this->orderFrom($a, $this->inP()), fn($p) => $this->s['players'][$p]['hand'] && !$this->ign($p, $a)));
        if (count($parts) < 2) { $this->log(clienttranslate('The Moon: too few players with cards in hand, no effect'), []); return; }
        foreach ($parts as $p) {
            $v = $this->q($t, $ans, "m$p", $p, clienttranslate('${card_name}: choose a card to pass left'), ['card_name' => $this->cn($t['src'])], $this->handOpts($p));
            if ($v === null) return;
        }
        $n = count($parts);
        foreach ($parts as $p) $this->removeFromHand($p, (int)substr($t['a']["m$p"], 2));
        foreach ($parts as $i => $p) {
            $to = $parts[($i + 1) % $n];
            $c = (int)substr($t['a']["m$p"], 2);
            $this->s['players'][$to]['hand'][] = $c;
            $this->log(clienttranslate('You receive ${card_name} from ${player_name}'), ['card_name' => $this->cn($c), 'player_name' => $this->pn($p)], $to);
        }
        $this->log(clienttranslate('The Moon: cards are passed to the left'), []);
    }

    private function p_juggler(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        if (!$this->s['players'][$a]['hand']) { $this->log(clienttranslate('${player_name} has no cards in hand: no effect'), ['player_name' => $this->pn($a)]); return; }
        $this->s['players'][$a]['skip'] = true;
        $this->log(clienttranslate('The Juggler: ${player_name} plays another card now and skips their next turn'), ['player_name' => $this->pn($a)]);
        $this->push(['type' => 'play_card', 'pid' => $a]);
    }

    private function p_merchant(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        if (!$this->s['players'][$a]['hand']) { $this->log(clienttranslate('${player_name} has no cards in hand: no effect'), ['player_name' => $this->pn($a)]); return; }
        $mine = array_column($this->s['players'][$a]['tab'], 'c');
        $c = $this->pickCard($t, $ans, 'c', $mine, fn($m) => [], clienttranslate('${card_name}: choose a card in your tableau to swap into your hand'));
        if ($c === null) return;
        if ($c === false) { $this->noTarget($t); return; }
        $v = $this->q($t, $ans, 'h', $a, clienttranslate('${card_name}: choose a card from your hand to put into your tableau'), ['card_name' => $this->cn($t['src'])], $this->handOpts($a));
        if ($v === null) return;
        $h = (int)substr($v, 2);
        $f = $this->findTab($c);
        $this->removeFromHand($a, $h);
        $this->s['players'][$a]['tab'][$f[1]] = ['c' => $h, 'fd' => false];
        $this->s['players'][$a]['hand'][] = $c;
        $this->log(clienttranslate('${player_name} swaps ${card_name} from their tableau with ${card_name2} from their hand'),
            ['player_name' => $this->pn($a), 'card_name' => $this->cn($c), 'card_name2' => $this->cn($h)]);
    }

    private function p_star(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        if (!$this->s['players'][$a]['hand']) { $this->log(clienttranslate('${player_name} has no cards in hand: no effect'), ['player_name' => $this->pn($a)]); return; }
        $n = min(3, count($this->s['deck']));
        if ($n === 0) { $this->log(clienttranslate('The deck is empty: no effect'), []); return; }
        $top = array_slice($this->s['deck'], -$n);
        if (empty($t['a']['seen'])) {
            $t['a']['seen'] = 1;
            $this->log(clienttranslate('${player_name} looks at the top cards of the deck'), ['player_name' => $this->pn($a)]);
            $this->log(clienttranslate('Top of the deck: ${card_list}'), ['card_list' => $this->cardList(array_reverse($top))], $a);
        }
        $v = $this->q($t, $ans, 'k', $a, clienttranslate('${card_name}: you may take one of these cards'), ['card_name' => $this->cn($t['src'])],
            array_merge([$this->opt('none', clienttranslate('Keep my hand'))], $this->cardListOpts(array_reverse($top), 'k')));
        if ($v === null) return;
        if ($v === 'none') return;
        $k = (int)substr($v, 2);
        $v2 = $this->q($t, $ans, 'h', $a, clienttranslate('${card_name}: choose a card from your hand to put back'), ['card_name' => $this->cn($t['src'])], $this->handOpts($a));
        if ($v2 === null) return;
        $h = (int)substr($v2, 2);
        $i = array_search($k, $this->s['deck'], true);
        $this->s['deck'][$i] = $h;
        $this->removeFromHand($a, $h);
        $this->s['players'][$a]['hand'][] = $k;
        $this->log(clienttranslate('${player_name} swaps a card with the deck'), ['player_name' => $this->pn($a)]);
        $this->log(clienttranslate('You take ${card_name} and put back ${card_name2}'), ['card_name' => $this->cn($k), 'card_name2' => $this->cn($h)], $a);
    }

    private function p_sorcerer(array $t, ?string $ans): void
    {
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => true, clienttranslate('${card_name}: choose a player to silence'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $this->s['players'][$tg]['sorc'] = true;
        $this->log(clienttranslate('The Sorcerer: the next card ${player_name} plays this round has no on-play power'), ['player_name' => $this->pn($tg)]);
    }

    private function p_wheel(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $hc = fn($x) => count($this->s['players'][$x]['hand']);
        $pool = fn($x) => !$this->ign($x, $a);
        $hasPartner = function ($x) use ($a, $hc, $pool) {
            foreach ($this->inP() as $y) if ($y !== $x && $y !== $a && $pool($y) && $hc($y) === $hc($x)) return true;
            return false;
        };
        $p1 = $this->pickPlayer($t, $ans, 'p1', $hasPartner, clienttranslate('${card_name}: choose the first player'));
        if ($p1 === null) return;
        if ($p1 === false) { $this->noTarget($t); return; }
        $p2 = $this->pickPlayer($t, $ans, 'p2', fn($x) => $hc($x) === $hc($p1), clienttranslate('${card_name}: choose the second player'), [$p1]);
        if ($p2 === null) return;
        if ($p2 === false || $p1 === $p2) { $this->noTarget($t); return; }
        $h = $this->s['players'][$p1]['hand'];
        $this->s['players'][$p1]['hand'] = $this->s['players'][$p2]['hand'];
        $this->s['players'][$p2]['hand'] = $h;
        $this->log(clienttranslate('${player_name} and ${player_name2} swap hands'), ['player_name' => $this->pn($p1), 'player_name2' => $this->pn($p2)]);
    }

    private function p_emperor(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $this->payPot($a, $this->cv());
        $tasks = [];
        foreach ($this->others($a) as $p) if (!$this->ign($p, $a)) $tasks[] = ['type' => 'pay_or_fold', 'pid' => $p, 'amt' => 'cry', 'to' => 'pot', 'src' => $t['src']];
        if ($tasks) $this->seq(...$tasks);
    }

    private function p_spy(array $t, ?string $ans): void
    {
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => (bool)$this->s['players'][$x]['hand'], clienttranslate('${card_name}: choose a player whose hand to look at'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $this->log(clienttranslate('${player_name} looks at ${player_name2}\'s hand'), ['player_name' => $this->pn($t['actor']), 'player_name2' => $this->pn($tg)]);
        $this->log(clienttranslate('${player_name}\'s hand: ${card_list}'), ['player_name' => $this->pn($tg), 'card_list' => $this->cardList($this->s['players'][$tg]['hand'])], $t['actor']);
    }

    private function p_usurer(array $t, ?string $ans): void
    {
        $this->takePot($t['actor'], $this->cv());
    }

    private function p_cleric(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        if (!$this->s['players'][$a]['hand'] || !$this->s['discard']) { $this->log(clienttranslate('${card_name}: no effect'), ['card_name' => $this->cn($t['src'])]); return; }
        $v = $this->q($t, $ans, 'h', $a, clienttranslate('${card_name}: choose a card from your hand to swap with the top of the discard pile'), ['card_name' => $this->cn($t['src'])], $this->handOpts($a));
        if ($v === null) return;
        $h = (int)substr($v, 2);
        $top = array_pop($this->s['discard']);
        $this->removeFromHand($a, $h);
        $this->s['discard'][] = $h;
        $this->s['players'][$a]['hand'][] = $top;
        $this->log(clienttranslate('${player_name} takes ${card_name} from the discard pile and discards ${card_name2}'),
            ['player_name' => $this->pn($a), 'card_name' => $this->cn($top), 'card_name2' => $this->cn($h)]);
    }

    private function p_gravedigger(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        if (!$this->s['players'][$a]['hand']) { $this->log(clienttranslate('${player_name} has no cards in hand: no effect'), ['player_name' => $this->pn($a)]); return; }
        $v = $this->q($t, $ans, 'h', $a, clienttranslate('${card_name}: choose a card from your hand to discard'), ['card_name' => $this->cn($t['src'])], $this->handOpts($a));
        if ($v === null) return;
        $h = (int)substr($v, 2);
        $this->removeFromHand($a, $h);
        $this->s['discard'][] = $h;
        $this->log(clienttranslate('${player_name} discards ${card_name} from their hand'), ['player_name' => $this->pn($a), 'card_name' => $this->cn($h)]);
        $this->draw($a);
    }

    private function p_burglar(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => (bool)$this->s['players'][$x]['hand'], clienttranslate('${card_name}: choose a player to rob'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        if ($tg === $a) return;
        if (empty($t['a']['took'])) {
            $hand = $this->s['players'][$tg]['hand'];
            $c = $hand[$this->rnd(0, count($hand) - 1)];
            $this->removeFromHand($tg, $c);
            $this->s['players'][$a]['hand'][] = $c;
            $t['a']['took'] = $c;
            $this->log(clienttranslate('${player_name} takes a card from ${player_name2}\'s hand'), ['player_name' => $this->pn($a), 'player_name2' => $this->pn($tg)]);
            $this->log(clienttranslate('You take ${card_name}'), ['card_name' => $this->cn($c)], $a);
            $this->log(clienttranslate('${player_name} takes your ${card_name}'), ['player_name' => $this->pn($a), 'card_name' => $this->cn($c)], $tg);
        }
        $v = $this->q($t, $ans, 'g', $a, clienttranslate('${card_name}: choose a card to give to ${player_name}'), ['card_name' => $this->cn($t['src']), 'player_name' => $this->pn($tg)], $this->handOpts($a));
        if ($v === null) return;
        $g = (int)substr($v, 2);
        $this->removeFromHand($a, $g);
        $this->s['players'][$tg]['hand'][] = $g;
        $this->log(clienttranslate('${player_name} gives ${player_name2} a card'), ['player_name' => $this->pn($a), 'player_name2' => $this->pn($tg)]);
        $this->log(clienttranslate('You receive ${card_name}'), ['card_name' => $this->cn($g)], $tg);
    }

    private function p_highwayman(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $tasks = [];
        foreach ($this->others($a) as $p) {
            if (!$this->s['players'][$p]['played'] && !$this->ign($p, $a)) $tasks[] = ['type' => 'pay_or_fold', 'pid' => $p, 'amt' => 2, 'to' => $a, 'src' => $t['src']];
        }
        if (!$tasks) { $this->log(clienttranslate('The Highwayman finds nobody to rob'), []); return; }
        $this->seq(...$tasks);
    }

    private function p_beggar(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $low = PHP_INT_MAX;
        $mineLow = PHP_INT_MAX;
        foreach ($this->inP() as $p) {
            foreach ($this->s['players'][$p]['tab'] as $e) {
                if ($e['fd'] || $this->cardIgn($p, $e['c'], $a)) continue;
                $r = Cards::rank($e['c']);
                $low = min($low, $r);
                if ($p === $a) $mineLow = min($mineLow, $r);
            }
        }
        if ($this->s['cry'] !== null) {
            $r = Cards::rank($this->s['cry']['c']);
            $low = min($low, $r);
            if ($this->s['cry']['owner'] === $a) $mineLow = min($mineLow, $r);
        }
        $this->takePot($a, $mineLow <= $low ? 5 : 1);
    }

    private function p_bard(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        $n = count($this->s['players'][$a]['tab']) + (($this->s['cry']['owner'] ?? null) === $a ? 1 : 0);
        $this->takePot($a, $n);
    }

    private function p_inquisitor(array $t, ?string $ans): void
    {
        $tg = $this->pickPlayer($t, $ans, 'p', fn($x) => (bool)$this->s['players'][$x]['hand'], clienttranslate('${card_name}: choose a player to show their hand'));
        if ($tg === null) return;
        if ($tg === false) { $this->noTarget($t); return; }
        $hand = $this->s['players'][$tg]['hand'];
        $this->s['shown'][$tg] = array_values(array_unique(array_merge($this->s['shown'][$tg] ?? [], $hand)));
        $this->log(clienttranslate('${player_name} shows their hand: ${card_list}'), ['player_name' => $this->pn($tg), 'card_list' => $this->cardList($hand)]);
    }

    private function p_sun(array $t, ?string $ans): void
    {
        $a = $t['actor'];
        foreach ($this->others($a) as $p) {
            if ($this->ign($p, $a) || !$this->s['players'][$p]['hand']) continue;
            $v = $this->q($t, $ans, "s$p", $p, clienttranslate('${card_name}: choose a card from your hand to show the table'), ['card_name' => $this->cn($t['src'])], $this->handOpts($p));
            if ($v === null) return;
            if (empty($t['a']["done$p"])) {
                $t['a']["done$p"] = 1;
                $c = (int)substr($v, 2);
                $this->s['shown'][$p] = array_values(array_unique(array_merge($this->s['shown'][$p] ?? [], [$c])));
                $this->log(clienttranslate('${player_name} shows ${card_name}'), ['player_name' => $this->pn($p), 'card_name' => $this->cn($c)]);
            }
        }
    }

    private function p_king(array $t, ?string $ans): void
    {
        $this->push(['type' => 'betting', 'kind' => 'king', 'king' => $t['actor']]);
    }

    // =====================================================================
    // Views
    // =====================================================================

    /** Everything a given viewer (null = spectator) may see. */
    public function view(?int $viewer): array
    {
        $s = $this->s;
        $players = [];
        foreach ($s['seats'] as $pid) {
            $pl = $s['players'][$pid];
            $tab = [];
            foreach ($pl['tab'] as $e) {
                $visible = !$e['fd'] || !empty($e['rev']) || $viewer === $pid;
                $tab[] = ['c' => $visible ? $e['c'] : null, 'fd' => $e['fd']];
            }
            $shown = array_values(array_intersect($s['shown'][$pid] ?? [], $pl['hand']));
            $players[$pid] = [
                'stack' => $pl['stack'], 'out' => $pl['out'], 'in' => $pl['in'] && !$pl['out'], 'broke' => $pl['broke'],
                'handCount' => count($pl['hand']), 'hand' => $viewer === $pid ? $pl['hand'] : null, 'shown' => $shown,
                'tab' => $tab, 'jail' => $pl['jail'], 'skip' => $pl['skip'], 'sorc' => $pl['sorc'],
                'devil' => $this->hasUp($pid, 'devil'), 'outRound' => $pl['outRound'], 'pots' => $pl['pots'],
            ];
        }
        return [
            'players' => $players, 'seats' => $s['seats'], 'dealer' => $s['dealer'], 'crier' => $s['crier'],
            'leader' => $this->leader(), 'round' => $s['round'], 'lap' => $s['lap'], 'phase' => $s['phase'],
            'pot' => $s['pot'], 'hoard' => $s['hoard'], 'cry' => $s['cry'], 'cryValue' => $this->cv(),
            'deckCount' => count($s['deck']), 'discardTop' => $s['discard'] ? end($s['discard']) : null,
            'discardCount' => count($s['discard']), 'bet' => $s['bet'], 'over' => $s['over'],
            'hanged' => $this->anyUp('hangedman'),
            'win' => self::WIN_STACK,
        ];
    }

    /** Final ranking: [pid => [score, aux]] (BGA ranks by score, then aux). */
    public function scores(): array
    {
        $out = [];
        foreach ($this->s['players'] as $pid => $pl) {
            $out[$pid] = $pl['out'] ? [0, (int)$pl['outRound']] : [$pl['stack'], 10000];
        }
        return $out;
    }

    public function progression(): int
    {
        $active = $this->active();
        if (!$active) return 100;
        $max = max(array_map(fn($p) => $this->s['players'][$p]['stack'], $active));
        $stake = $this->s['stake'] ?? self::START_STACK;
        $byStack = ($max - $stake) / max(1, self::WIN_STACK - $stake);
        $byClock = $this->s['round'] / 25;
        return (int)max(0, min(99, 100 * max($byStack, $byClock)));
    }
}
