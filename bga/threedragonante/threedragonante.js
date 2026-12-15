/**
 *------
 * BGA framework: Gregory Isabelli & Emmanuel Colin & BoardGameArena
 * Three Dragon Ante — Tournament Play: client
 * -----
 *
 * The server sends a full snapshot of what this viewer may see after every action
 * ("privateState" for players, "state" for spectators); render() redraws from it.
 * Decisions are generic: the server lists options, and we turn them into clickable
 * hand cards, tableau cards, player panels, a card tray or plain buttons.
 */

define([
    'dojo', 'dojo/_base/declare',
    'ebg/core/gamegui',
    'ebg/counter',
], function (dojo, declare) {
    const KIND_ICON = { onplay: '⚡', ongoing: '◆', reaction: '↺' };

    return declare('bgagame.threedragonante', ebg.core.gamegui, {
        constructor: function () {
            this.view = null;
            this.cards = {};
            this.options = null;
        },

        // ------------------------------------------------------------------
        // Setup
        // ------------------------------------------------------------------

        setup: function (gamedatas) {
            this.cards = gamedatas.cards;
            const root = this.getGameAreaElement ? this.getGameAreaElement() : document.getElementById('game_play_area');
            root.insertAdjacentHTML('beforeend', `
                <div id="tda">
                    <div id="tda-table">
                        <div class="tda-stat"><span class="tda-lbl">${_('Pot')}</span><span id="tda-pot" class="tda-coin">0</span></div>
                        <div class="tda-stat"><span class="tda-lbl">${_('Hoard')}</span><span id="tda-hoard" class="tda-coin">0</span></div>
                        <div class="tda-stat"><span class="tda-lbl">${_('Cry')}</span><span id="tda-cry">–</span></div>
                        <div class="tda-stat"><span class="tda-lbl">${_('Bet')}</span><span id="tda-bet">–</span></div>
                        <div class="tda-stat"><span class="tda-lbl">${_('Round')}</span><span id="tda-round">–</span></div>
                        <div class="tda-stat"><span class="tda-lbl">${_('Goal')}</span><span id="tda-goal">500</span></div>
                        <div class="tda-pile"><div class="tda-lbl">${_('Deck')}</div><div id="tda-deck" class="tda-card tda-back"></div></div>
                        <div class="tda-pile"><div class="tda-lbl">${_('Discard')}</div><div id="tda-discard"></div></div>
                    </div>
                    <div id="tda-tray" class="tda-hidden"><div class="tda-lbl" id="tda-tray-title"></div><div id="tda-tray-cards"></div></div>
                    <div id="tda-hand-wrap" class="tda-hidden">
                        <div class="tda-lbl">${_('Your hand')}</div>
                        <div id="tda-hand"></div>
                    </div>
                    <div id="tda-players"></div>
                </div>`);
            this.render(gamedatas.view);
            this.setupNotifications();
        },

        // ------------------------------------------------------------------
        // Rendering
        // ------------------------------------------------------------------

        cardHtml: function (c, domId, extraClass) {
            if (c === null || c === undefined) {
                return `<div class="tda-card tda-back ${extraClass || ''}" id="${domId}"><div class="tda-back-mark">?</div></div>`;
            }
            const card = this.cards[c];
            const icons = card.kinds.map(k => KIND_ICON[k]).join('');
            return `<div class="tda-card tda-r${card.rank} ${extraClass || ''}" id="${domId}" data-card="${c}">
                <div class="tda-rank">${card.rank}</div>
                <div class="tda-kinds">${icons}</div>
                <div class="tda-name">${_(card.name)}</div>
                <div class="tda-text">${_(card.text)}</div>
            </div>`;
        },

        fmt: function (s, args) {
            return s.replace(/\$\{(\w+)\}/g, (m, k) => (k in args ? args[k] : m));
        },

        cardTooltip: function (c, note) {
            const card = this.cards[c];
            return `<div class="tda-tip"><b>${_(card.name)}</b> (${_('rank')} ${card.rank})<br>${_(card.text)}${note ? '<br><i>' + note + '</i>' : ''}</div>`;
        },

        render: function (view) {
            this.view = view;
            const me = this.player_id;
            dojo.byId('tda-pot').textContent = view.pot;
            dojo.byId('tda-hoard').textContent = view.hoard;
            dojo.byId('tda-goal').textContent = view.win;
            dojo.byId('tda-cry').textContent = view.cry ? view.cryValue + (view.cryValue !== this.cards[view.cry.c].rank ? '*' : '') : '–';
            dojo.byId('tda-bet').textContent = view.bet && view.bet.cur ? view.bet.cur : '–';
            let roundTxt = view.round ? String(view.round) : '–';
            if (view.lap) roundTxt += ' · ' + this.fmt(_('lap ${n}'), { n: view.lap });
            if (view.hanged) roundTxt += ' · ' + _('upside down!');
            dojo.byId('tda-round').textContent = roundTxt;
            dojo.byId('tda-deck').textContent = view.deckCount;
            dojo.byId('tda-discard').innerHTML = view.discardTop
                ? this.cardHtml(view.discardTop, 'tda-discard-top', '') + `<div class="tda-count">${view.discardCount}</div>`
                : `<div class="tda-card tda-empty"></div>`;
            if (view.discardTop) this.addTooltipHtml('tda-discard-top', this.cardTooltip(view.discardTop));

            // Seats, starting with me.
            let seats = view.seats.slice();
            const i = seats.indexOf(Number(me));
            if (i > 0) seats = seats.slice(i).concat(seats.slice(0, i));
            let html = '';
            for (const pid of seats) html += this.playerHtml(pid, view.players[pid], view);
            dojo.byId('tda-players').innerHTML = html;
            for (const pid of seats) {
                const pv = view.players[pid];
                pv.tab.forEach((e, idx) => {
                    if (e.c !== null) this.addTooltipHtml(`tda-tab-${pid}-${idx}`, this.cardTooltip(e.c, e.fd ? _('Face down: no power') : ''));
                });
                if (view.cry && view.cry.seat == pid) this.addTooltipHtml(`tda-nest-${pid}`, this.cardTooltip(view.cry.c, _('The cry: in the nest, no power')));
                if (this.scoreCtrl && this.scoreCtrl[pid]) this.scoreCtrl[pid].toValue(pv.stack);
            }

            // My hand.
            const mine = view.players[me];
            const handWrap = dojo.byId('tda-hand-wrap');
            if (mine && mine.hand) {
                dojo.removeClass(handWrap, 'tda-hidden');
                dojo.byId('tda-hand').innerHTML = mine.hand.length
                    ? mine.hand.map(c => this.cardHtml(c, `tda-hand-${c}`, '')).join('')
                    : `<div class="tda-none">${_('No cards in hand')}</div>`;
                mine.hand.forEach(c => this.addTooltipHtml(`tda-hand-${c}`, this.cardTooltip(c)));
            } else {
                dojo.addClass(handWrap, 'tda-hidden');
            }
            this.applyOptions();
        },

        playerHtml: function (pid, pv, view) {
            const info = this.gamedatas.players[pid] || { name: String(pid), color: '000000' };
            const badges = [];
            if (view.dealer == pid) badges.push(`<span class="tda-badge">${_('Dealer')}</span>`);
            if (view.crier == pid) badges.push(`<span class="tda-badge tda-b-crier">${_('Crier')}</span>`);
            if (pv.out) badges.push(`<span class="tda-badge tda-b-out">${_('Out')}</span>`);
            else if (!pv.in && view.round) badges.push(`<span class="tda-badge tda-b-fold">${_('Folded')}</span>`);
            if (pv.broke) badges.push(`<span class="tda-badge tda-b-broke">${_('Broke')}</span>`);
            if (pv.devil) badges.push(`<span class="tda-badge tda-b-devil">${_('Devil')}</span>`);
            if (pv.jail) badges.push(`<span class="tda-badge">${_('Jailed')}</span>`);
            if (pv.skip) badges.push(`<span class="tda-badge">${_('Skips next turn')}</span>`);
            if (pv.sorc) badges.push(`<span class="tda-badge">${_('Silenced')}</span>`);
            if (view.bet && view.bet.cur && pv.in) {
                const put = (view.bet.contrib && view.bet.contrib[pid]) || 0;
                badges.push(`<span class="tda-badge tda-b-bet">${this.fmt(_('in: ${n}'), { n: put })}</span>`);
            }
            let nest = '';
            if (view.cry && view.cry.seat == pid) {
                nest = `<div class="tda-nest">${this.cardHtml(view.cry.c, `tda-nest-${pid}`, 'tda-in-nest')}</div>`;
            }
            const tab = pv.tab.map((e, idx) => this.cardHtml(e.c, `tda-tab-${pid}-${idx}`, e.fd ? 'tda-fd' : '')).join('');
            let hand = '';
            if (!pv.out && pv.in && Number(pid) !== Number(this.player_id)) {
                hand = `<div class="tda-handcount">${this.fmt(_('${n} in hand'), { n: pv.handCount })}`;
                if (pv.shown && pv.shown.length) {
                    hand += ' · ' + _('shown:') + ' ' + pv.shown.map(c => _(this.cards[c].name)).join(', ');
                }
                hand += '</div>';
            }
            return `<div class="tda-player ${pv.out ? 'tda-p-out' : ''} ${!pv.in ? 'tda-p-folded' : ''}" id="tda-player-${pid}">
                <div class="tda-phead">
                    <span class="tda-pname" style="color:#${info.color}">${info.name}</span>
                    <span class="tda-coin">${pv.stack}</span>
                    ${badges.join('')}
                </div>
                <div class="tda-prow">${nest}<div class="tda-tableau">${tab || (nest ? '' : '<div class="tda-none">–</div>')}</div></div>
                ${hand}
            </div>`;
        },

        // ------------------------------------------------------------------
        // Decisions
        // ------------------------------------------------------------------

        onEnteringState: function (stateName, args) {},

        onLeavingState: function (stateName) {
            this.options = null;
            this.applyOptions();
        },

        onUpdateActionButtons: function (stateName, args) {
            this.options = null;
            if (stateName === 'decision' && this.isCurrentPlayerActive() && args && args._private) {
                this.options = args._private.options;
            }
            this.applyOptions();
        },

        label: function (o) {
            return this.format_string_recursive(_(o.label), o.largs || {});
        },

        applyOptions: function () {
            dojo.query('.tda-selectable').forEach(n => {
                dojo.removeClass(n, 'tda-selectable');
                if (n._tdaHandler) { n.removeEventListener('click', n._tdaHandler); delete n._tdaHandler; }
            });
            const tray = dojo.byId('tda-tray');
            if (!tray) return;
            dojo.addClass(tray, 'tda-hidden');
            dojo.byId('tda-tray-cards').innerHTML = '';
            if (!this.options) return;
            this.removeActionButtons && this.removeActionButtons();

            const trayOpts = [];
            for (const o of this.options) {
                const [kind, a, b] = o.id.split(':');
                let el = null;
                if (kind === 'h') el = dojo.byId(`tda-hand-${a}`);
                else if (kind === 't') el = dojo.byId(`tda-tab-${a}-${b}`);
                else if (kind === 'x' || kind === 'k') { trayOpts.push(o); continue; }
                if (kind === 'p') el = dojo.byId(`tda-player-${a}`);
                if (el) this.makeSelectable(el, o.id, this.label(o));
                // Players and non-card choices also get a button; cards are clicked directly.
                if (!el || kind === 'p' || kind === 'h' && this.options.length <= 4 || kind === 't' && this.options.length <= 6) {
                    this.addActionButton(`tda-btn-${o.id.replace(/:/g, '_')}`, this.label(o), () => this.choose(o.id),
                        null, false, (o.id === 'fold' ? 'red' : (kind === 'p' || kind === 'h' || kind === 't') ? 'gray' : 'blue'));
                }
            }
            if (trayOpts.length) {
                dojo.removeClass(tray, 'tda-hidden');
                dojo.byId('tda-tray-title').textContent = _('Choose a card:');
                dojo.byId('tda-tray-cards').innerHTML = trayOpts.map(o => this.cardHtml(o.card, `tda-tray-${o.id.replace(/:/g, '_')}`, '')).join('');
                for (const o of trayOpts) {
                    const id = `tda-tray-${o.id.replace(/:/g, '_')}`;
                    this.addTooltipHtml(id, this.cardTooltip(o.card));
                    this.makeSelectable(dojo.byId(id), o.id, this.label(o));
                }
            }
        },

        makeSelectable: function (el, choice, title) {
            dojo.addClass(el, 'tda-selectable');
            el._tdaHandler = (evt) => { evt.stopPropagation(); this.choose(choice); };
            el.addEventListener('click', el._tdaHandler);
            el.setAttribute('title', title);
        },

        choose: function (choice) {
            if (!this.options) return;
            this.options = null; // don't redraw stale choices while the server answers
            this.bgaPerformAction('actChoose', { choice: choice.replace(/:/g, '_') });
        },

        // ------------------------------------------------------------------
        // Notifications
        // ------------------------------------------------------------------

        setupNotifications: function () {
            dojo.subscribe('log', this, () => {});
            dojo.subscribe('state', this, 'notif_state');
            dojo.subscribe('privateState', this, 'notif_privateState');
            this.notifqueue.setSynchronous('log', 1);
            this.notifqueue.setSynchronous('state', 1);
            this.notifqueue.setSynchronous('privateState', 1);
        },

        notif_state: function (notif) {
            // Players get their own richer snapshot right after this one.
            if (this.isSpectator) this.render(notif.args.view);
        },

        notif_privateState: function (notif) {
            this.render(notif.args.view);
        },
    });
});
