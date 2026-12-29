/**
 * Verdant Siege — Multiplayer Game Layer
 * ─────────────────────────────────────────────────────────────
 * Sits on top of board.js. Intercepts place_unit, end_turn and
 * surrender, sends them to Game.php, and renders the server's
 * authoritative state (units, sun/brain, wave, base HP, timer).
 *
 * Live updates: Server-Sent Events. If SSE keeps failing (e.g. shared
 * hosting limits) it falls back to polling the `state` action.
 *
 * Falls back to offline/mock mode if there is no match_id in the URL.
 */

'use strict';

const Game = (() => {

  // ── CONFIG ──────────────────────────────────────────────────
  const API = 'http://localhost/verdant-siege/backend/api/Game.php';
  const SSE_FAILS_BEFORE_POLLING = 3;
  const POLL_MS = 2000;

  // ── STATE ───────────────────────────────────────────────────
  let ctx = {
    matchId: null,
    gameId:  null,
    side:    null,    // 'plants' | 'zombies'
    mode:    null,
    myTurn:  false,
    token:   null,
    userId:  null,
    sse:     null,
    online:  false,
    baseHp:  30,
    lastTurn:   null,   // used to toast only on turn CHANGES
    lastTurnNo: -1,
    sseFails:   0,
    pollTimer:  null,
    over:       false,
  };

  // ── INIT ────────────────────────────────────────────────────
  async function init() {
    const params = new URLSearchParams(window.location.search);
    ctx.matchId = params.get('match_id');
    ctx.mode    = params.get('mode') ?? 'casual';
    ctx.token   = sessionStorage.getItem('auth_token');
    ctx.userId  = parseInt(sessionStorage.getItem('user_id') ?? '0', 10);

    if (!ctx.matchId || !ctx.token) {
      console.warn('[Game] No match_id or token — running in offline mock mode');
      ctx.online = false;
      return;
    }

    ctx.online = true;
    patchBoardJS();

    try {
      await initMatch();
      openSSE();
    } catch (err) {
      console.error('[Game] Init failed:', err);
      gToast('te', '⚠️ Could not connect to match server — playing offline');
      ctx.online = false;
    }
  }

  // ── INIT MATCH ──────────────────────────────────────────────
  async function initMatch() {
    const data = await gameAPI('init', { match_id: ctx.matchId });

    ctx.gameId = data.game_id;
    ctx.side   = data.side;

    syncCatalog(data.catalog);
    clearBoard();
    applyUnits(data.units);
    applyState(data, { announce: false });

    const opponent = ctx.side === 'plants' ? data.zombie_player : data.plant_player;
    gToast('ts', `⚔️ Match started! You are ${ctx.side}. Opponent: ${opponent?.username ?? '?'}`);
  }

  // Server catalog is the single source of truth for costs/stats.
  // board.js keeps only the visuals (emoji, colors, animations).
  function syncCatalog(catalog) {
    if (!catalog) return;
    for (const [key, s] of Object.entries(catalog)) {
      const def = (s.side === 'plants' ? PLANTS : ZOMBIES)[key];
      if (!def) continue;
      Object.assign(def, { cost: s.cost, hp: s.hp, atk: s.atk, range: s.range });
      if (s.speed !== undefined && s.side === 'zombies') def.speed = s.speed;
    }
    buildCards();   // re-render the tray with the server's costs
  }

  // ── LIVE UPDATES: SSE with polling fallback ─────────────────
  function openSSE() {
    if (ctx.over) return;
    if (ctx.sse) ctx.sse.close();

    const url = `${API}?action=stream&match_id=${encodeURIComponent(ctx.matchId)}&token=${encodeURIComponent(ctx.token)}`;
    ctx.sse = new EventSource(url);

    ctx.sse.addEventListener('state', (e) => {
      ctx.sseFails = 0;
      applyServerState(JSON.parse(e.data));
    });

    ctx.sse.addEventListener('ping', () => { ctx.sseFails = 0; });

    ctx.sse.addEventListener('reconnect', () => {
      ctx.sse.close();
      setTimeout(openSSE, 500);
    });

    ctx.sse.onerror = () => {
      ctx.sse.close();
      ctx.sseFails++;
      if (ctx.sseFails >= SSE_FAILS_BEFORE_POLLING) {
        console.warn('[Game] SSE unavailable — switching to polling');
        startPolling();
      } else {
        setTimeout(openSSE, 2000);
      }
    };
  }

  function startPolling() {
    if (ctx.pollTimer || ctx.over) return;
    ctx.pollTimer = setInterval(async () => {
      try {
        const res = await fetch(`${API}?action=state&match_id=${encodeURIComponent(ctx.matchId)}`, {
          headers: { 'Authorization': `Bearer ${ctx.token}` },
        });
        if (res.ok) applyServerState(await res.json());
      } catch (e) { /* retry on next tick */ }
    }, POLL_MS);
  }

  // ── APPLY SERVER STATE ───────────────────────────────────────
  function applyServerState(data) {
    if (!data.units || ctx.over) return;

    if (data.status === 'completed') {
      ctx.over = true;
      ctx.sse?.close();
      clearInterval(ctx.pollTimer);
      triggerGameOver(data.winner === ctx.side ? 'win' : 'lose');
      return;
    }

    clearBoard();
    applyUnits(data.units);
    applyState(data, { announce: true });
  }

  // HUD + turn bookkeeping shared by init, SSE, polling and action responses
  function applyState(data, { announce }) {
    const turnChanged = data.turn_number !== undefined && data.turn_number !== ctx.lastTurnNo;
    ctx.myTurn = data.current_turn === ctx.side;
    updateHUD(data);

    if (announce && turnChanged && ctx.lastTurnNo !== -1) {
      if (ctx.myTurn) {
        showTurnBanner(ctx.side === 'plants' ? 'plant' : 'zombie');
        gToast('ts', '⚡ Your turn!');
      } else {
        showTurnBanner(ctx.side === 'plants' ? 'zombie' : 'plant');
        gToast('ti', "⏳ Opponent's turn...");
      }
    }
    if (data.turn_number !== undefined) ctx.lastTurnNo = data.turn_number;
  }

  // ── UNIT SYNC ────────────────────────────────────────────────
  function clearBoard() {
    state.board = Array.from({ length: 5 }, () => Array(9).fill(null));
    for (let r = 0; r < 5; r++)
      for (let c = 0; c < 9; c++)
        renderCell(r, c);
  }

  function applyUnits(units) {
    if (!units) return;
    units.forEach(u => {
      const side = u.side === 'plants' ? 'plant' : 'zombie';
      const defs = side === 'plant' ? PLANTS : ZOMBIES;
      const def  = defs[u.unit_key];
      if (!def) return;

      state.board[u.row_pos][u.col_pos] = {
        type:  side,
        def,
        hp:    u.hp,
        maxHp: u.max_hp,
        id:    u.unit_key + '_' + u.row_pos + '_' + u.col_pos,
      };
      renderCell(u.row_pos, u.col_pos);
    });
  }

  function updateHUD(data) {
    if (data.wave) {
      document.getElementById('wave-num').textContent = data.wave;
      state.wave = data.wave;
    }

    if (data.base_hp !== undefined) {
      ctx.baseHp = data.base_hp;
      const pct = (data.base_hp / 30) * 100;
      document.getElementById('base-hp-fill').style.width = pct + '%';
      document.getElementById('base-hp-val').textContent  = data.base_hp;
      state.baseHp = data.base_hp;
    }

    // Resources are authoritative from the server (own side only)
    if (typeof data.sun   === 'number') state.sun   = data.sun;
    if (typeof data.brain === 'number') state.brain = data.brain;
    updateCounters();

    const isMyTurn = data.current_turn === ctx.side;
    const lbl = document.getElementById('turn-label');
    if (lbl && data.current_turn) {
      let text = isMyTurn ? '⚡ YOUR TURN' : "⏳ OPPONENT'S TURN";
      if (isMyTurn && ctx.side === 'zombies' && data.wave_quota) {
        text += ` · ${Math.max(0, data.wave_quota - data.wave_deployed)} zombies left to deploy`;
      }
      lbl.textContent = text;
      lbl.style.color = isMyTurn ? 'var(--g-light)' : 'var(--t-muted)';
    }

    if (typeof data.time_left === 'number') syncTimer(data.time_left, data.turn_number === 1 ? 60 : 30);

    updateCardStates();
  }

  // Align board.js's countdown with the server clock
  function syncTimer(timeLeft, limit) {
    state.timerLeft = timeLeft;
    const num  = document.getElementById('timer-num');
    const fill = document.getElementById('timer-fill');
    if (num) {
      num.textContent = timeLeft;
      num.style.color = timeLeft <= 5 ? 'var(--red)' : 'var(--yellow)';
    }
    if (fill) {
      fill.style.transition = 'none';
      fill.style.transform  = `scaleX(${Math.min(1, timeLeft / limit)})`;
      setTimeout(() => {
        fill.style.transition = `transform ${timeLeft}s linear`;
        fill.style.transform  = 'scaleX(0)';
      }, 50);
    }
  }

  // ── PATCH BOARD.JS ──────────────────────────────────────────
  function patchBoardJS() {

    // ── Place unit ──
    const origOnCellClick = window.onCellClick ?? function () {};
    window.onCellClick = async function (r, c) {
      if (!ctx.online) { origOnCellClick(r, c); return; }
      if (ctx.over)    return;
      if (!ctx.myTurn) { gToast('te', '⏳ Not your turn!'); return; }
      if (!state.selectedCard) return;

      const { side, id } = state.selectedCard;
      const mySide = ctx.side === 'plants' ? 'plant' : 'zombie';
      if (side !== mySide) { gToast('te', `You are playing as ${ctx.side}!`); return; }

      const before = { sun: state.sun, brain: state.brain };

      origOnCellClick(r, c);   // optimistic render

      try {
        const data = await gameAPI('place_unit', {
          match_id: ctx.matchId, unit_key: id, row: r, col: c,
        });
        clearBoard();
        applyUnits(data.units);
        applyState(data, { announce: false });
      } catch (err) {
        gToast('te', `❌ ${err.message}`);
        // Roll back the optimistic placement AND the optimistic cost
        state.board[r][c] = null;
        renderCell(r, c);
        state.sun   = before.sun;
        state.brain = before.brain;
        updateCounters();
      }
    };

    // ── End turn ──
    window.endTurn = async function () {
      if (!ctx.online || ctx.over) return;
      // board.js calls endTurn() when its clock hits 0. The server owns timeouts
      // (and counts missed turns), so don't turn that into a manual end turn.
      if (state.timerLeft <= 0) return;
      if (!ctx.myTurn) { gToast('te', '⏳ Not your turn!'); return; }

      const btn = document.getElementById('end-turn-btn');
      btn.disabled    = true;
      btn.textContent = '⏳ Processing...';

      try {
        const data = await gameAPI('end_turn', { match_id: ctx.matchId });

        if (data.combat_log?.length) animateCombatLog(data.combat_log);

        if (data.game_over) {
          ctx.over = true;
          ctx.sse?.close();
          clearInterval(ctx.pollTimer);
          setTimeout(() => triggerGameOver(data.winner === ctx.side ? 'win' : 'lose'),
                     (data.combat_log?.length ?? 0) * 200 + 400);
          return;
        }

        clearBoard();
        applyUnits(data.units);
        applyState(data, { announce: false });
      } catch (err) {
        gToast('te', `❌ ${err.message}`);
      } finally {
        btn.disabled    = false;
        btn.textContent = '⚡ END TURN';
      }
    };

    // ── Surrender ──
    window.confirmSurrender = async function () {
      if (!ctx.online) {
        if (confirm('Surrender? 🧟')) triggerGameOver('lose');
        return;
      }
      if (!confirm('Surrender? Your opponent wins! 🧟')) return;

      try {
        await gameAPI('surrender', { match_id: ctx.matchId });
        ctx.over = true;
        ctx.sse?.close();
        clearInterval(ctx.pollTimer);
        triggerGameOver('lose');
      } catch (err) {
        gToast('te', `❌ ${err.message}`);
      }
    };

    overrideCardTurnCheck();
  }

  function overrideCardTurnCheck() {
    const orig = window.updateCardStates;
    window.updateCardStates = function () {
      if (!ctx.online) { orig?.(); return; }

      const mySide = ctx.side === 'plants' ? 'plant' : 'zombie';

      Object.values(PLANTS).forEach(p => {
        const el = document.getElementById(`pcard-${p.id}`);
        if (!el) return;
        el.classList.toggle('card-disabled', !ctx.myTurn || mySide !== 'plant' || state.sun < p.cost);
      });

      Object.values(ZOMBIES).forEach(z => {
        const el = document.getElementById(`zcard-${z.id}`);
        if (!el) return;
        el.classList.toggle('card-disabled', !ctx.myTurn || mySide !== 'zombie' || state.brain < z.cost);
      });
    };
  }

  // ── COMBAT LOG ANIMATION ─────────────────────────────────────
  function animateCombatLog(log) {
    log.forEach((entry, i) => {
      setTimeout(() => {
        if (entry.type === 'attack' || entry.type === 'zombie_attack') {
          const to = entry.to;
          const toCell = document.getElementById(`cell-${to.row}-${to.col}`);
          if (toCell) {
            toCell.classList.add('flash-damage');
            setTimeout(() => toCell.classList.remove('flash-damage'), 350);
            floatDamageAt(to.row, to.col, entry.damage, entry.type === 'attack' ? '#52b788' : '#ff6b78');
          }
        }
        if (entry.type === 'base_damage') floatDamageBase(entry.damage);
        if (entry.type === 'sun_income')  gToast('ts', `🌻 +${entry.amount} ☀️`);
        if (entry.type === 'wave_cleared') gToast('ts', `🌊 Wave ${entry.wave} cleared!`);
      }, i * 200);
    });
  }

  function floatDamageAt(r, c, dmg, color) {
    const cell = document.getElementById(`cell-${r}-${c}`);
    if (!cell) return;
    const rect = cell.getBoundingClientRect();
    const el   = document.createElement('div');
    el.className   = 'dmg-float';
    el.textContent = `-${dmg}`;
    el.style.color = color;
    el.style.left  = (rect.left + rect.width / 2 - 12) + 'px';
    el.style.top   = (rect.top + 10) + 'px';
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 900);
  }

  function floatDamageBase(dmg) {
    const el = document.createElement('div');
    el.className   = 'dmg-float';
    el.textContent = `BASE -${dmg}`;
    el.style.color = 'var(--red)';
    el.style.left  = '80px';
    el.style.top   = '80px';
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 900);
  }

  // ── HTTP HELPER ──────────────────────────────────────────────
  async function gameAPI(action, body = {}) {
    body.action = action;
    const res = await fetch(API, {
      method:  'POST',
      headers: {
        'Content-Type':  'application/json',
        'Authorization': `Bearer ${ctx.token}`,
      },
      body: JSON.stringify(body),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error ?? `HTTP ${res.status}`);
    return data;
  }

  return { init, ctx };

})();

// ── BOOT ────────────────────────────────────────────────────────
// Wait for board.js DOMContentLoaded to finish, then layer on top
window.addEventListener('load', () => {
  Game.init();

  document.querySelectorAll('#gameover-overlay button').forEach(btn => {
    if (btn.textContent.includes('LOBBY')) {
      btn.onclick = () => { window.location.href = './lobby.html'; };
    }
  });
});
