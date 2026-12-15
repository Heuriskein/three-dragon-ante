<?php
/**
 * Three Dragon Ante (Tournament) — card material.
 * 49 cards, every power unique. Card id = position in this list (1..49).
 */
declare(strict_types=1);

namespace Bga\Games\ThreeDragonAnte;

if (!function_exists('clienttranslate')) {
    function clienttranslate(string $s): string { return $s; }
}

final class Cards
{
    public const ONPLAY = 'onplay';
    public const ONGOING = 'ongoing';
    public const REACTION = 'reaction';

    private static ?array $cards = null;

    /** @return array<int, array{key:string,name:string,rank:int,kinds:string[],text:string}> */
    public static function all(): array
    {
        if (self::$cards !== null) {
            return self::$cards;
        }
        $O = self::ONPLAY; $G = self::ONGOING; $R = self::REACTION;
        $list = [
            // key, name, rank, kinds, text
            ['goddess', clienttranslate('The Goddess'), 1, [$G], clienttranslate('Ongoing: During other players\' on-play powers, you and your cards in play other than The Goddess can\'t be targeted and are otherwise ignored.')],

            ['fool', clienttranslate('The Fool'), 2, [$O], clienttranslate('On play: Target a card in another player\'s tableau that has only an on-play power. Resolve that power now as if you had played it ("this card" means The Fool). The Fool stays rank 2.')],
            ['assassin', clienttranslate('The Assassin'), 2, [$O], clienttranslate('On play: Target another player. Pay them dragons equal to the cry. They fold.')],

            ['miser', clienttranslate('The Miser'), 3, [$O], clienttranslate('On play: Immediately take half the pot (rounded down) and fold.')],
            ['witch', clienttranslate('The Witch'), 3, [$O], clienttranslate('On play: Target another player. Look at their hand and discard one card from it. They draw a replacement from the deck.')],
            ['moneylender', clienttranslate('The Moneylender'), 3, [$O], clienttranslate('On play: Each other player pays you dragons equal to the cry or folds.')],

            ['wizard', clienttranslate('The Wizard'), 4, [$O], clienttranslate('On play: Target another player with the same number of cards in play as you, and swap tableaus with them. Cries don\'t count, and they stay where they are. The Wizard does count, and moves with your tableau.')],
            ['executioner', clienttranslate('The Executioner'), 4, [$O], clienttranslate('On play: Target another player with at least one face-up card outside the nest. Discard the highest-ranked face-up card in their tableau, not counting the nest. If cards tie for highest, its owner chooses which one goes.')],
            ['necromancer', clienttranslate('The Necromancer'), 4, [$O], clienttranslate('On play: Look through the discard pile and put any card from it into your tableau. Then put the rest back in any order.')],
            ['taxcollector', clienttranslate('The Tax Collector'), 4, [$O], clienttranslate('On play: Take dragons from the pot equal to the number of cards in all tableaus, cries and this card included. If the pot holds fewer, take nothing and fold.')],

            ['tower', clienttranslate('The Tower'), 5, [$O], clienttranslate('On play: Discard every card of rank 11 or higher from every tableau, your own included.')],
            ['magician', clienttranslate('The Magician'), 5, [$O], clienttranslate('On play: Target any two cards in play and swap them. They may be in any tableaus, including the same one.')],
            ['devil', clienttranslate('The Devil'), 5, [$O, $G], clienttranslate('On play: Target another player and put The Devil into their tableau. They may fold now. Ongoing: You can\'t fold or bet. Instead, at the start of each betting round, pay dragons equal to the cry into the pot.')],
            ['mercenary', clienttranslate('The Mercenary'), 5, [$O], clienttranslate('On play: Target a card in another player\'s tableau. Pay its owner 5 dragons and put the card into your tableau.')],
            ['hangedman', clienttranslate('The Hanged Man'), 5, [$G], clienttranslate('Ongoing: The prestige is turned upside down: the lowest cards win. Compare lowest first, then second-lowest, and so on.')],

            ['thief', clienttranslate('The Thief'), 6, [$O], clienttranslate('On play: Target a card in another player\'s tableau and swap this card with it.')],
            ['judge', clienttranslate('The Judge'), 6, [$O], clienttranslate('On play: Name a rank. Discard every card of that rank from every tableau, except The Judge.')],
            ['knight', clienttranslate('The Knight'), 6, [$O], clienttranslate('On play: Target another player with at least one face-up card outside the nest to challenge. Compare your highest face-up card in play with theirs, not counting the nest, and discard the lower one. If they tie, discard both.')],
            ['jailer', clienttranslate('The Jailer'), 6, [$O], clienttranslate('On play: Target another player who hasn\'t played yet this lap. They skip their turn this lap and play an additional card on their next turn this round. If they have no next turn, the extra card goes in face down at the prestige.')],
            ['mirror', clienttranslate('The Mirror'), 6, [$R], clienttranslate('Reaction: When a power targets you or a card in your tableau, you may discard The Mirror from your tableau to redirect it to a new legal target, other than you or your cards. It can be the player who used the power. That player still does everything else the power says.')],
            ['moon', clienttranslate('The Moon'), 6, [$O], clienttranslate('On play: Every player with cards in hand passes one card from their hand to the next player on their left who also has cards in hand.')],

            ['lovers', clienttranslate('The Lovers'), 7, [$G], clienttranslate('Ongoing: If another rank-7 card is in your tableau at the prestige, The Lovers may count as rank 14. Your cry and your revealed face-down cards count as that other 7.')],
            ['juggler', clienttranslate('The Juggler'), 7, [$O], clienttranslate('On play: If you have no cards in hand, no effect. Otherwise, immediately play another card from your hand. You skip your next turn this round.')],
            ['hermit', clienttranslate('The Hermit'), 7, [$G], clienttranslate('Ongoing: Every card you play is played face down. The Hermit itself is played face up.')],
            ['merchant', clienttranslate('The Merchant'), 7, [$O], clienttranslate('On play: If you have no cards in hand, no effect. Otherwise, target a card in your tableau and swap it with a card in your hand.')],
            ['star', clienttranslate('The Star'), 7, [$O], clienttranslate('On play: If you have no cards in hand, no effect. Otherwise, look at the top three cards of the deck. You may swap one card from your hand with one of them. Put the three back in any order.')],
            ['sorcerer', clienttranslate('The Sorcerer'), 7, [$O], clienttranslate('On play: Target another player. The next card they play this round doesn\'t activate its on-play power.')],
            ['wheel', clienttranslate('The Wheel of Fortune'), 7, [$O], clienttranslate('On play: Target two other players with the same number of cards in hand. They swap hands.')],

            ['blacksmith', clienttranslate('The Blacksmith'), 8, [$G], clienttranslate('Ongoing: During other players\' on-play powers, cards in your tableau are ignored by anything that would discard or move them.')],
            ['emperor', clienttranslate('The Emperor'), 8, [$O], clienttranslate('On play: Every player still in, you included, adds dragons equal to the cry to the pot. Other players may fold instead.')],
            ['spy', clienttranslate('The Spy'), 8, [$O], clienttranslate('On play: Target another player and look at their hand.')],
            ['usurer', clienttranslate('The Usurer'), 8, [$O, $G], clienttranslate('On play: Take dragons from the pot equal to the cry. Ongoing: If you don\'t win the prestige outright (a split counts as losing), pay twice the cry into the pot before it is awarded. If you fold before the prestige, you owe nothing.')],
            ['cleric', clienttranslate('The Cleric'), 8, [$O], clienttranslate('On play: If you have no cards in hand, or the discard pile is empty, no effect. Otherwise, swap a card in your hand with the top card of the discard pile.')],
            ['gravedigger', clienttranslate('The Gravedigger'), 8, [$O], clienttranslate('On play: If you have no cards in hand, no effect. Otherwise, discard a card from your hand and draw a replacement from the deck.')],

            ['burglar', clienttranslate('The Burglar'), 9, [$O], clienttranslate('On play: Target another player. Take a card from their hand without looking. Then give them a card from your hand. It may be the one you just took; if it was your only card, it has to be.')],
            ['highwayman', clienttranslate('The Highwayman'), 9, [$O], clienttranslate('On play: Each player who hasn\'t played a card yet this lap pays you 2 dragons or folds.')],
            ['world', clienttranslate('The World'), 9, [$G], clienttranslate('Ongoing: If you win the prestige outright (not a split), each other player still in pays you dragons equal to the cry.')],
            ['herald', clienttranslate('The Herald'), 9, [$G], clienttranslate('Ongoing: If Temperance is also in play, no effect. Otherwise, the value of the cry is 9 (the cry card\'s rank at the prestige is unaffected).')],
            ['beggar', clienttranslate('The Beggar'), 9, [$O], clienttranslate('On play: If your tableau holds the lowest face-up card in any tableau, cries included (ties count), take 5 dragons from the pot. Otherwise, take 1.')],

            ['champion', clienttranslate('The Champion'), 10, [$G], clienttranslate('Ongoing: You win every tie at the prestige that you are part of.')],
            ['bard', clienttranslate('The Bard'), 10, [$O], clienttranslate('On play: Take 1 dragon from the pot for each card in your tableau.')],
            ['inquisitor', clienttranslate('The Inquisitor'), 10, [$O], clienttranslate('On play: Target another player. They show their hand to the whole table.')],
            ['temperance', clienttranslate('Temperance'), 10, [$G], clienttranslate('Ongoing: If The Herald is also in play, no effect. Otherwise, the value of the cry is 1 (the cry card\'s rank at the prestige is unaffected).')],

            ['prince', clienttranslate('The Prince'), 11, [$G], clienttranslate('Ongoing: If The King is in another player\'s tableau at the prestige, The Prince may count as rank 13.')],
            ['sun', clienttranslate('The Sun'), 11, [$O], clienttranslate('On play: Every other player shows the table one card from their hand. Each player picks which card to show.')],
            ['pilgrim', clienttranslate('The Pilgrim'), 11, [$G], clienttranslate('Ongoing: If you fold while The Pilgrim is in your tableau, take dragons equal to the cry from the pot as you fold.')],

            ['king', clienttranslate('The King'), 12, [$O], clienttranslate('On play: Start another betting round immediately. When it ends, take 1 dragon from the pot for each player still in.')],
            ['queen', clienttranslate('The Queen'), 12, [$R], clienttranslate('Reaction: When another player plays a card, you may discard The Queen from your tableau to cancel its on-play power completely.')],

            ['dragon', clienttranslate('The Dragon'), 13, [], clienttranslate('No effect.')],
        ];
        $out = [];
        foreach ($list as $i => [$key, $name, $rank, $kinds, $text]) {
            $out[$i + 1] = ['key' => $key, 'name' => $name, 'rank' => $rank, 'kinds' => $kinds, 'text' => $text];
        }
        return self::$cards = $out;
    }

    public static function get(int $id): array { return self::all()[$id]; }
    public static function key(int $id): string { return self::all()[$id]['key']; }
    public static function rank(int $id): int { return self::all()[$id]['rank']; }
    public static function name(int $id): string { return self::all()[$id]['name']; }

    public static function idOf(string $key): int
    {
        foreach (self::all() as $id => $c) {
            if ($c['key'] === $key) return $id;
        }
        throw new \InvalidArgumentException("Unknown card $key");
    }

    public static function hasOnPlay(int $id): bool { return in_array(self::ONPLAY, self::all()[$id]['kinds'], true); }

    /** Cards with exactly one power, and it is on-play (The Fool's targets). */
    public static function onlyOnPlay(int $id): bool { return self::all()[$id]['kinds'] === [self::ONPLAY]; }
}
