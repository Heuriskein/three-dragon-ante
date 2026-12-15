<?php
/**
 * Three Dragon Ante — Tournament Play: state machine.
 *
 * The rules engine decides who acts and what they choose from, so there are only two
 * working states: "next" runs the engine, "decision" waits for the active player.
 */

$machinestates = [
    1 => [
        'name' => 'gameSetup',
        'description' => '',
        'type' => 'manager',
        'action' => 'stGameSetup',
        'transitions' => ['' => 2],
    ],

    2 => [
        'name' => 'next',
        'description' => '',
        'type' => 'game',
        'action' => 'stNext',
        'updateGameProgression' => true,
        'transitions' => ['decide' => 10, 'endGame' => 99],
    ],

    10 => [
        'name' => 'decision',
        'description' => clienttranslate('${actplayer} ${desc}'),
        'descriptionmyturn' => clienttranslate('${you} ${desc}'),
        'type' => 'activeplayer',
        'args' => 'argDecision',
        'possibleactions' => ['actChoose'],
        'transitions' => ['next' => 2],
    ],

    99 => [
        'name' => 'gameEnd',
        'description' => clienttranslate('End of game'),
        'type' => 'manager',
        'action' => 'stGameEnd',
        'args' => 'argGameEnd',
    ],
];
