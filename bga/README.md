# Three Dragon Ante: Tournament — Board Game Arena implementation

A BGA Studio project for the tournament rules in `TOURNAMENT.md` (on top of `RULES.md`) from
Heuriskein/three-dragon-ante, branch `tournament`, commit `fe5e1b9`.

## Layout

```
threedragonante/            ← upload this folder to your BGA Studio project
  modules/php/Cards.php     all 49 cards: rank, power kinds, card text
  modules/php/Engine.php    the complete rules engine (no BGA dependencies)
  modules/php/Game.php      BGA glue: persistence, state machine, notifications
  states.inc.php            two working states: "next" (engine runs) and "decision"
  dbmodel.sql               one table holding the engine state as JSON
  threedragonante.js/.css   client: renders snapshots, generic decision UI
  gameinfos.inc.php, stats.json, gameoptions.json, gamepreferences.json
tests/
  sim.php        random-bot stress test: php tests/sim.php [games] [seed] [stake]
  rulings.php    prestige scenarios (Lovers, Hanged Man, Champion, Prince, splits, Usurer, World)
  bga_run.php    plays full games through Game.php + states.inc.php with a stub BGA framework
  preview/       renders the client against a real snapshot (Playwright)
```

## Putting it into BGA Studio

1. In BGA Studio, create a project named `threedragonante` (if you use another name, rename
   the `.js`/`.css` files and change `getGameName()`, the JS `declare('bgagame.…')` and
   the PHP namespace `Bga\Games\ThreeDragonAnte`).
2. Copy the contents of `threedragonante/` over the generated project by SFTP. Delete the
   template's own `Game.php`/state files that these replace.
3. Reload the game in Studio (Manage game → reload game informations, then start a table).

The client builds its DOM in `setup()` via `getGameAreaElement()`, so no `.tpl`/view file is needed.
Player actions use the auto-wired `actChoose(string $choice)`; option ids travel with `_` in place of `:`
to stay within the default string-parameter filter.

## How it works

- **Engine:** a resumable task stack. Each round step (deal, arrow, ante, laps, betting, powers, prestige)
  is a task. A task that needs a choice puts itself back and sets a pending decision; the player's answer
  resumes it. Everything is plain arrays, saved as one JSON row after every action.
- **Decisions are generic:** the server sends the active player a list of options (in `_private` args, so
  hidden information stays hidden). The client turns them into clickable hand cards, tableau cards, player
  panels, a card tray (e.g. The Necromancer looking through the discard pile) or buttons.
- **Hidden information:** each player gets their own snapshot (`privateState`); spectators get the public one.
  Face-down cards are targeted by tableau position, so their identity never leaks.
- **Zombies** take the first, passive option (pass, fold, brood, "don't react").

## Calls I made where the text leaves room

- **The Lovers / The Prince** ("may count as") are applied automatically when they help, never under The Hanged Man.
- **The Champion** wins when its owner's top card ties another player's top card.
- **The Jailer** can only target a player whose turn this lap is still to come (otherwise "skip their turn this lap" can't happen).
- **The Necromancer:** "the rest back in any order" is simplified to choosing which card ends up on top.
- **The Star:** the card you put back takes the slot of the one you took (no reordering).
- **The Mirror** isn't offered against your own powers.
- **The Devil's holder** facing a pay-or-fold power must pay (it can't fold); if broke, it stays in for free.
- **Broke players at the ante** stay in automatically, since staying is free and can only help.
- Ties for most dragons at the end are shared wins (no extra rounds).

## What's verified, what isn't

Verified here: 1,200+ random-bot games at a 30-dragon stake (going broke and going out happen constantly)
and hundreds more at 250. Dragons are conserved every step, every card is in exactly one place, no player's hand
leaks into another's view, every on-play power plus both reactions resolve, and every game ends within the
clock from TOURNAMENT.md 4.3. Full games also run through `Game.php` and the real state machine on a stub
framework, with every log, prompt and button placeholder checked.

Not verified: it hasn't run on BGA's real servers. Expect small framework-level fixes on first load
(the stub only mimics the BGA calls this project uses). There's no card art; cards are drawn in CSS with
their full text, and you'll need box art and a game icon before BGA will publish it.

Publishing publicly on BGA also needs the rights holder's agreement, and "Three Dragon Ante" is a
Wizards of the Coast name. A private Studio project is fine for playtesting.
