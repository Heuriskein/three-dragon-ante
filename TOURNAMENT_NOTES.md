# Three Dragon Ante: Tournament Notes

*Strategy and commentary for tournament play. None of this is rules; see TOURNAMENT.md and RULES.md for those.*

---

## Roaring

In the base game, roaring is a terrible play (see NOTES.md): most players fold, and the roarer wins a pot holding only their own 13 dragons. In tournament play, folding also hands the roarer the hoard, so a roar becomes a **good play, but not a broken one**.

A simulation of 200,000 roars per row, giving the roarer's average net dragons per roar:

| Players | Base game | Tournament | Nobody calls | Roarer wins |
|---|---|---|---|---|
| 3 | +0.5 | +24 | 64% | 77% |
| 4 | +0.5 | +28 | 50% | 67% |
| 5 | +0.6 | +30 | 38% | 58% |

**Why it isn't a free hoard:**
- **The Assassin** is the biggest answer. It is played in the first lap, before the roarer has anything in their tableau, so no Queen, Mirror or Goddess can save them. The roarer gets their 13 back and folds.
- **The Hanged Man** and a **completed Lovers** (with another 7) are the other answers. More players means more chances someone holds one.

**For scale:** the hoard is worth about +10 a round to an average player, so a roar is worth about two and a half to three times that. It needs both The Dragon and the arrow, so it comes up only a few times a game. Treat it as one strong hand among many, not a game-decider.

**How the model works:** an opponent calls only if they hold The Assassin, The Hanged Man, The Prince, or The Lovers with another 7; everyone else folds. There is no betting after the ante, and the prestige applies only those powers. The model ignores drawing into an answer mid-round (The Star, The Witch, The Moon and so on) and loose or bluff calls, both of which would lower the roarer's average a little. The numbers are slightly generous to roaring.

**The lesson:** a rule that changes what folding is worth changes every play built on everyone folding. The hoard was added to stop turtling; it also revalued the roar. Check old verdicts like "roaring is terrible" against new economics before trusting them.

## Why the Hoard Sits Beside the Pot

An earlier version paid each player a 10-dragon stipend every round. Folding costs nothing before the ante, so a leader could fold every round and collect stipends until they reached 500. Paying the stipend into the pot instead meant dragons came only from winning pots.

That made The Miser far too strong: played in the first lap, it took half the hoard risk-free and folded. Keeping the hoard beside the pot, where no power can reach it, puts every pot-taking power (The Miser, The Tax Collector, The Usurer, The Beggar, The Bard, The King, The Pilgrim) back at its base-game strength.

## Stealing the Hoard

Because the hoard is already on the table, the cry works like a steal in poker: cry high, make the ante expensive, and hope everyone folds so you take the hoard. The other players have to decide whether to defend it. This is where tournament play rewards bluffing most.

## The Endgame

A leader close to 500 can't coast: they have to win a pot. If everyone folds to them, they take the hoard and probably win the tournament, so the other players have to contest every pot the leader enters. Expect the last few rounds to be expensive.
