/**
 * Verdant Siege — Multiplayer Game Layer
 * ─────────────────────────────────────────────────────────────
 * Sits on top of board.js. Owns unit placement, plant shoveling,
 * end_turn, surrender, server-synced turn timer, combat animations,
 * and post-match ELO/coin summary.
 *
 * Live updates: Server-Sent Events with automatic polling fallback.
 * Falls back to offline/AI mode when there is no match_id in the URL.
 */

'use strict';

const Game = (() => {

  // ── CONFIG ──────────────────────────────────────────────────
  const API      = '../backend/api/Game.php';
  const CHAT_API = '../backend/api/Chat.php';
  const SSE_FAILS_BEFORE_POLLING = 3;
  const POLL_MS = 2000;

  // ── STATE ───────────────────────────────────────────────────
  let ctx = {
    matchId:         null,
    gameId:          null,
    side:            null,    // 'plants' | 'zombies'
    mode:            'casual',
    myTurn:          false,
    token:           null,
    userId:          null,
    sse:             null,
    online:          false,
    baseHp:          30,
    wave:            1,
    maxWaves:        5,
    waveQuota:       3,
    waveDeployed:    0,
    cooldowns:       {},    // { [unitKey]: { turns_left, total_turns } }
    timeLeft:        30,
    turnLimit:       30,
    uiTimer:         null,
    timeoutProbe:    null,
    lastTurnNo:      -1,
    lastEventId:     0,
    sseFails:        0,
    pollTimer:       null,
    shovelMode:      false,
    busy:            false,
    animating:       false,
    pendingState:    null,
    chatOpen:        false,
    unreadChat:      0,
    chatBusy:        false,
    renderedChatIds: new Set(),
    over:            false,
  };

  // ── INIT ────────────────────────────────────────────────────
  async function init() {
    const params = new URLSearchParams(window.location.search);
    ctx.matchId = params.get('match_id');
    ctx.mode    = params.get('mode') ?? 'casual';
    ctx.token   = sessionStorage.getItem('auth_token');
    ctx.userId  = parseInt(sessionStorage.getItem('user_id') ?? '0', 10);

    if (!ctx.matchId) {
      ctx.online = false;
      return;
    }

    if (!ctx.token) {
      window.location.href = './login.html';
      return;
    }

    // Stop any offline intervals from board.js just in case
    if (window.state) {
      clearInterval(state.timerInterval);
      clearInterval(state.sunDropInterval);
    }
    document.querySelectorAll('.sun-drop-anim').forEach(el => el.remove());

    ctx.online = true;
    patchBoardJS();

    try {
      await initMatch();
      openSSE();
    } catch (err) {
      console.error('[Game] Init failed:', err);
      gToast('te', `⚠️ ${err.message || 'Could not connect to match server'}`);
      ctx.online = false;
    }
  }

  // ── INIT MATCH ──────────────────────────────────────────────
  async function initMatch() {
    const data = await gameAPI('init', { match_id: ctx.matchId });

    ctx.gameId      = data.game_id;
    ctx.side        = data.side;
    ctx.mode        = data.mode || ctx.mode;
    ctx.lastEventId = data.last_event?.id ?? 0;

    configurePvPLayout();
    if (data.my_cosmetics && typeof applyCachedBoardCosmetics === 'function') {
      sessionStorage.setItem('equipped_cosmetics', JSON.stringify(data.my_cosmetics));
      applyCachedBoardCosmetics(data.my_cosmetics);
    }
    syncCatalog(data.catalog);
    syncMatchChat(data.chat, { initial: true });

    if (data.status === 'completed') {
      clearBoard();
      applyUnits(data.units);
      finishPvPMatch(data);
      return;
    }

    clearBoard();
    applyUnits(data.units);
    applyState(data, { announce: false });

    const opponent = ctx.side === 'plants' ? data.zombie_player : data.plant_player;
    const roleIcon = ctx.side === 'plants' ? '🌿 Plants' : '🧟 Zombies';
    gToast('ts', `⚔️ You are ${roleIcon}! VS ${opponent?.username ?? 'Opponent'}`);
  }

  // Configure side-specific HUD chips, player tags, shovel button, and card tray
  function configurePvPLayout() {
    const isPlants = ctx.side === 'plants';

    // Show only own resource (fog of war) + zombie wave quota chip
    const sunChip   = document.getElementById('hud-sun-chip');
    const brainChip = document.getElementById('hud-brain-chip');
    const quotaChip = document.getElementById('hud-quota-chip');
    if (sunChip)   sunChip.style.display   = isPlants ? 'flex' : 'none';
    if (brainChip) brainChip.style.display = isPlants ? 'none' : 'flex';
    if (quotaChip) quotaChip.style.display = isPlants ? 'none' : 'flex';

    // Show PvP player bar
    const playersBar = document.getElementById('pvp-players-bar');
    if (playersBar) playersBar.style.display = 'flex';

    // Show only your side's seed packets inside the top Seed Bank
    const plantTray  = document.getElementById('plant-cards');
    const zombieTray = document.getElementById('zombie-cards');
    const seedBank   = document.getElementById('seed-bank');

    if (plantTray)  plantTray.style.display  = isPlants ? 'flex' : 'none';
    if (zombieTray) zombieTray.style.display = isPlants ? 'none' : 'flex';
    if (seedBank && !isPlants) {
      seedBank.style.borderColor = 'rgba(199, 125, 255, 0.36)';
    }

    // Shovel slot attached to right end of Plant Seed Bank
    const shovelBtn = document.getElementById('shovel-btn');
    if (shovelBtn) {
      shovelBtn.style.display = isPlants ? 'flex' : 'none';
      shovelBtn.onclick = () => toggleShovelMode();
    }

    // Wire game-over primary button to re-queue in the same PvP mode
    const playAgainBtn = document.getElementById('go-play-again-btn');
    if (playAgainBtn) {
      playAgainBtn.textContent = '⚔️ FIND NEW MATCH';
      playAgainBtn.onclick = () => {
        window.location.href = `./lobby.html?requeue=${encodeURIComponent(ctx.mode)}`;
      };
    }

    // Show PvP in-game chat dock & keyboard shortcut (Enter to open chat)
    const chatDock = document.getElementById('pvp-chat-dock');
    if (chatDock) chatDock.style.display = 'flex';

    document.addEventListener('keydown', (e) => {
      if (!ctx.online || ctx.over) return;
      if (e.target && ['INPUT', 'TEXTAREA'].includes(e.target.tagName)) return;
      if (e.key === 'Enter' && !ctx.chatOpen) {
        e.preventDefault();
        toggleChat(true);
      } else if (e.key === 'Escape' && ctx.chatOpen) {
        toggleChat(false);
      }
    });
  }

  // Server catalog is the single source of truth for costs/stats.
  function syncCatalog(catalog) {
    if (!catalog) return;
    for (const [key, s] of Object.entries(catalog)) {
      const def = (s.side === 'plants' ? PLANTS : ZOMBIES)[key];
      if (!def) continue;
      Object.assign(def, { cost: s.cost, hp: s.hp, atk: s.atk, range: s.range });
      if (s.speed  !== undefined && s.side === 'zombies') def.speed = s.speed;
      if (s.cdSec  !== undefined) def.cdSec  = s.cdSec;
      if (s.pvpCd  !== undefined) def.pvpCd  = s.pvpCd;
      if (s.cdTier !== undefined) def.cdTier = s.cdTier;
      if (s.sunGen !== undefined) def.sunGen = s.sunGen;
      if (s.slow   !== undefined) def.slow   = s.slow;
      if (s.splash !== undefined) def.splash = s.splash;
    }
    buildCards();
    decorateCardTooltips();
  }

  function decorateCardTooltips() {
    const tierTxt = (d) => {
      if (!d.pvpCd) return 'Instant recharge';
      if (d.pvpCd === 1) return 'Fast (1/turn)';
      if (d.pvpCd === 2) return 'Moderate (2 turns)';
      return `Slow (${d.pvpCd} turns)`;
    };
    Object.values(PLANTS).forEach(p => {
      const el = document.getElementById(`pcard-${p.id}`);
      if (!el) return;
      const traits = [];
      if (p.sunGen) traits.push(`+${p.sunGen}☀️/turn`);
      if (p.slow)   traits.push('Chills zombies ❄️');
      if (p.splash) traits.push('3×3 Splash 💥');
      el.title = `${p.name} · Cost ${p.cost}☀️ · HP ${p.hp} · ATK ${p.atk}${p.range ? ` · RNG ${p.range}` : ''} · ${tierTxt(p)}${traits.length ? ` · ${traits.join(', ')}` : ''}`;
    });
    Object.values(ZOMBIES).forEach(z => {
      const el = document.getElementById(`zcard-${z.id}`);
      if (!el) return;
      el.title = `${z.name} · Cost ${z.cost}💀 · HP ${z.hp} · ATK ${z.atk} · SPD ${z.speed} · ${tierTxt(z)}`;
    });
  }

  // ── LIVE UPDATES: SSE with polling fallback ─────────────────
  function openSSE() {
    if (ctx.over) return;
    if (ctx.sse) ctx.sse.close();

    const url = `${API}?action=stream&match_id=${encodeURIComponent(ctx.matchId)}&token=${encodeURIComponent(ctx.token)}`;
    ctx.sse = new EventSource(url);

    ctx.sse.addEventListener('state', (e) => {
      ctx.sseFails = 0;
      handleIncomingSnapshot(JSON.parse(e.data));
    });

    ctx.sse.addEventListener('ping', () => { ctx.sseFails = 0; });

    ctx.sse.addEventListener('reconnect', () => {
      ctx.sse.close();
      setTimeout(openSSE, 400);
    });

    ctx.sse.onerror = () => {
      ctx.sse.close();
      if (ctx.over) return;
      ctx.sseFails++;
      if (ctx.sseFails >= SSE_FAILS_BEFORE_POLLING) {
        console.warn('[Game] SSE unavailable — switching to polling');
        startPolling();
      } else {
        setTimeout(openSSE, 1800);
      }
    };
  }

  function startPolling() {
    if (ctx.pollTimer || ctx.over) return;
    ctx.pollTimer = setInterval(pollOnce, POLL_MS);
  }

  async function pollOnce() {
    if (ctx.over) return;
    try {
      const res = await fetch(`${API}?action=state&match_id=${encodeURIComponent(ctx.matchId)}`, {
        headers: { 'Authorization': `Bearer ${ctx.token}` },
      });
      if (res.ok) handleIncomingSnapshot(await res.json());
    } catch (_) { /* retry on next tick */ }
  }

  // ── APPLY SERVER SNAPSHOT & REPLAY COMBAT EVENTS ────────────
  function handleIncomingSnapshot(data) {
    if (!data || ctx.over) return;

    // If a combat replay animation is currently flying, queue the latest snapshot
    if (ctx.animating) {
      ctx.pendingState = data;
      return;
    }

    const ev = data.last_event;
    const isNewEvent = ev && ev.id > ctx.lastEventId;
    if (isNewEvent) {
      ctx.lastEventId = ev.id;

      if (ev.auto) {
        const who = ev.actor_side === ctx.side ? 'Your' : "Opponent's";
        gToast('ti', `⏰ ${who} turn timed out (${ev.missed}/3)`);
      }

      if (Array.isArray(ev.combat_log) && ev.combat_log.length > 0) {
        // Ensure newly placed attacker is visible on the opponent's tab before its projectile flies!
        if (ev.action_type === 'place_unit' && Array.isArray(data.units)) {
          ev.combat_log.forEach(entry => {
            if (entry.from && !state.board[entry.from.row]?.[entry.from.col]) {
              const def = PLANTS[entry.from.unit];
              if (def) placeUnit(entry.from.row, entry.from.col, 'plant', def);
            }
          });
        }
        const durMs = animateCombatLog(ev.combat_log);
        if (durMs > 0) {
          ctx.animating = true;
          setTimeout(() => {
            ctx.animating = false;
            const finalData = ctx.pendingState || data;
            ctx.pendingState = null;
            commitSnapshot(finalData);
          }, durMs);
          return;
        }
      }
    }

    commitSnapshot(data);
  }

  function commitSnapshot(data) {
    if (ctx.over) return;

    if (Array.isArray(data.chat)) {
      syncMatchChat(data.chat, { initial: false });
    }

    if (data.units) {
      clearBoard();
      applyUnits(data.units);
    }

    if (data.status === 'completed') {
      finishPvPMatch(data);
      return;
    }

    applyState(data, { announce: true });
  }

  function finishPvPMatch(data) {
    if (ctx.over) return;
    ctx.over = true;
    setShovelMode(false);
    ctx.sse?.close();
    clearInterval(ctx.pollTimer);
    clearInterval(ctx.uiTimer);
    clearTimeout(ctx.timeoutProbe);

    const won = data.winner === ctx.side;
    triggerGameOver(won ? 'win' : 'lose');
    renderPvPGameOverSummary(data, won);
  }

  function renderPvPGameOverSummary(data, won) {
    const sub     = document.getElementById('go-sub');
    const statsEl = document.getElementById('go-pvp-stats');
    const summary = data.result_summary;

    if (sub) {
      const reason = summary?.reason;
      if (reason === 'surrender') {
        sub.textContent = won
          ? 'Your opponent raised the white flag! Victory is yours.'
          : 'You surrendered the siege. Regroup for the next battle!';
      } else if (reason === 'timeouts') {
        sub.textContent = won
          ? 'Opponent forfeited after missing 3 consecutive turns.'
          : 'You forfeited after missing 3 consecutive turns.';
      } else if (reason === 'base_destroyed') {
        sub.textContent = won
          ? 'Your undead horde smashed through the plant base! 🧟'
          : 'The zombies broke into your garden base!';
      } else {
        sub.textContent = won
          ? `All ${data.max_waves ?? 5} zombie waves repelled! Masterful defense! 🌻`
          : `The plant defense held through all ${data.max_waves ?? 5} waves!`;
      }
    }

    if (statsEl && summary) {
      const eloDelta = summary.elo_change ?? 0;
      const eloSign  = eloDelta >= 0 ? '+' : '';
      const eloColor = eloDelta >= 0 ? '#52b788' : '#ff6b78';
      const modeName = (data.mode || ctx.mode) === 'ranked' ? '🏆 Ranked' : '🌱 Casual';

      statsEl.style.display = 'flex';
      statsEl.innerHTML = `
        <div class="go-stat-pill" style="border-color:${eloColor}66; color:${eloColor}">
          ⚔️ ${eloSign}${eloDelta} ELO${summary.elo_after ? ` (${summary.elo_after})` : ''}
        </div>
        <div class="go-stat-pill" style="border-color:rgba(255,209,102,0.45); color:var(--yellow)">
          🪙 +${summary.coins_earned ?? 0} Coins
        </div>
        ${summary.gems_earned ? `
        <div class="go-stat-pill" style="border-color:rgba(199,125,255,0.48); color:#e0aaff">
          💎 +${summary.gems_earned} Gems
        </div>` : ''}
        <div class="go-stat-pill">
          ${modeName} · Wave ${data.wave ?? ctx.wave}/${data.max_waves ?? 5}
        </div>
      `;
    }
  }

  // HUD + turn bookkeeping shared by init, SSE, polling and action responses
  function applyState(data, { announce }) {
    const turnChanged = data.turn_number !== undefined && data.turn_number !== ctx.lastTurnNo;
    ctx.myTurn       = data.current_turn === ctx.side;
    ctx.wave         = data.wave ?? ctx.wave;
    ctx.maxWaves     = data.max_waves ?? ctx.maxWaves;
    ctx.waveQuota    = data.wave_quota ?? ctx.waveQuota;
    ctx.waveDeployed = data.wave_deployed ?? ctx.waveDeployed;
    if (data.cooldowns && typeof data.cooldowns === 'object') {
      ctx.cooldowns = data.cooldowns;
    }

    // Keep board.js state.turn strictly synchronized so card/cell helpers agree!
    state.turn = data.current_turn === 'plants' ? 'plant' : 'zombie';

    if (!ctx.myTurn) {
      setShovelMode(false);
      state.selectedCard = null;
      clearCardHighlight();
    }

    updateHUD(data);

    if (announce && turnChanged && ctx.lastTurnNo !== -1) {
      if (ctx.myTurn) {
        window.SFX?.play('turnYour');
        showTurnBanner(ctx.side === 'plants' ? 'plant' : 'zombie');
        gToast('ts', '⚡ Your turn!');
      } else {
        window.SFX?.play('click');
        showTurnBanner(ctx.side === 'plants' ? 'zombie' : 'plant');
        gToast('ti', "⏳ Opponent's turn...");
      }
    }
    if (data.turn_number !== undefined) ctx.lastTurnNo = data.turn_number;
  }

  // ── UNIT SYNC ────────────────────────────────────────────────
  function clearBoard() {
    state.board = Array.from({ length: ROWS }, () => Array(COLS).fill(null));
    for (let r = 0; r < ROWS; r++)
      for (let c = 0; c < COLS; c++)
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
        type:   side,
        def,
        hp:     u.hp,
        maxHp:  u.max_hp,
        slowed: Boolean(u.slowed),
        id:     `${u.unit_key}_${u.row_pos}_${u.col_pos}`,
      };
      renderCell(u.row_pos, u.col_pos);
    });

    if (ctx.shovelMode) highlightShovelTargets();
    else if (state.selectedCard && ctx.myTurn) highlightValidCells(state.selectedCard.side);
  }

  function updateHUD(data) {
    if (data.wave) {
      document.getElementById('wave-num').textContent = data.wave;
      state.wave = data.wave;
    }
    if (data.max_waves) {
      const maxEl = document.getElementById('wave-max');
      if (maxEl) maxEl.textContent = data.max_waves;
    }

    if (data.base_hp !== undefined) {
      ctx.baseHp = data.base_hp;
      const pct  = Math.max(0, (data.base_hp / 30) * 100);
      document.getElementById('base-hp-fill').style.width = pct + '%';
      document.getElementById('base-hp-val').textContent  = data.base_hp;
      state.baseHp = data.base_hp;
    }

    if (typeof data.sun   === 'number') state.sun   = data.sun;
    if (typeof data.brain === 'number') state.brain = data.brain;
    updateCounters();

    // Update Zombie wave quota chip
    const quotaEl = document.getElementById('quota-count');
    if (quotaEl && data.wave_quota !== undefined) {
      const left = Math.max(0, data.wave_quota - (data.wave_deployed ?? 0));
      quotaEl.textContent = left > 0 ? `${left}/${data.wave_quota} deploys` : `0/${data.wave_quota} full`;
    }

    // Update PvP Players Pill Bar (including opponent-visible equipped frames!)
    const pillFrameMap = {
      skin_plant_sprout:   'pill-frame-sprout',
      skin_zombie_cone:    'pill-frame-cone',
      skin_zombie_classic: 'pill-frame-zombie',
      skin_plant_gold:     'pill-frame-gold',
    };
    const allPillFrames = Object.values(pillFrameMap);

    const plantTag  = document.getElementById('pvp-plant-tag');
    const zombieTag = document.getElementById('pvp-zombie-tag');
    if (plantTag && data.plant_player) {
      const pMe   = ctx.side === 'plants' ? ' (YOU)' : '';
      const pVip  = data.plant_player.battle_pass ? ' 👑' : '';
      const pWarn = data.plant_player.timeouts > 0 ? ` ⚠️${data.plant_player.timeouts}/3` : '';
      plantTag.textContent = `🌿 ${data.plant_player.username}${pVip}${pMe}${pWarn}`;
      plantTag.title       = `${data.plant_player.username} (ELO ${data.plant_player.elo})`;
      plantTag.classList.remove(...allPillFrames);
      if (pillFrameMap[data.plant_player.frame_skin]) {
        plantTag.classList.add(pillFrameMap[data.plant_player.frame_skin]);
      }
      plantTag.classList.toggle('active-turn', data.current_turn === 'plants');
    }
    if (zombieTag && data.zombie_player) {
      const zMe   = ctx.side === 'zombies' ? ' (YOU)' : '';
      const zVip  = data.zombie_player.battle_pass ? ' 👑' : '';
      const zWarn = data.zombie_player.timeouts > 0 ? ` ⚠️${data.zombie_player.timeouts}/3` : '';
      zombieTag.textContent = `🧟 ${data.zombie_player.username}${zVip}${zMe}${zWarn}`;
      zombieTag.title       = `${data.zombie_player.username} (ELO ${data.zombie_player.elo})`;
      zombieTag.classList.remove(...allPillFrames);
      if (pillFrameMap[data.zombie_player.frame_skin]) {
        zombieTag.classList.add(pillFrameMap[data.zombie_player.frame_skin]);
      }
      zombieTag.classList.toggle('active-turn', data.current_turn === 'zombies');
    }

    const isMyTurn = data.current_turn === ctx.side;
    const lbl      = document.getElementById('turn-label');
    if (lbl && data.current_turn) {
      lbl.textContent = isMyTurn ? '⚡ YOUR TURN' : '⏳ ENEMY TURN';
      lbl.style.color = isMyTurn
        ? (ctx.side === 'plants' ? 'var(--g-light)' : '#e0aaff')
        : 'var(--t-muted)';
    }

    // Update End Turn & Shovel button interactivity
    const endBtn = document.getElementById('end-turn-btn');
    if (endBtn && !ctx.busy) {
      endBtn.disabled    = !isMyTurn;
      endBtn.textContent = isMyTurn ? '⚡ END TURN' : '⏳ WAITING';
    }
    const shovelBtn = document.getElementById('shovel-btn');
    if (shovelBtn) {
      shovelBtn.disabled = !isMyTurn || ctx.busy;
    }

    if (typeof data.time_left === 'number') {
      const limit = data.turn_limit || (data.turn_number === 1 ? 60 : 30);
      syncTimer(data.time_left, limit);
    }

    updateCardStates();
  }

  // Server-synced 1s local countdown that never goes negative
  function syncTimer(timeLeft, limit) {
    clearInterval(ctx.uiTimer);
    clearTimeout(ctx.timeoutProbe);

    ctx.timeLeft    = Math.max(0, Math.round(timeLeft));
    ctx.turnLimit   = Math.max(1, limit);
    state.timerLeft = ctx.timeLeft;

    renderTimerValue();

    const fill = document.getElementById('timer-fill');
    if (fill) {
      fill.style.transition = 'none';
      fill.style.transform  = `scaleX(${Math.min(1, ctx.timeLeft / ctx.turnLimit)})`;
      requestAnimationFrame(() => {
        requestAnimationFrame(() => {
          fill.style.transition = `transform ${ctx.timeLeft}s linear`;
          fill.style.transform  = 'scaleX(0)';
        });
      });
    }

    ctx.uiTimer = setInterval(() => {
      if (ctx.over) { clearInterval(ctx.uiTimer); return; }
      ctx.timeLeft    = Math.max(0, ctx.timeLeft - 1);
      state.timerLeft = ctx.timeLeft;
      renderTimerValue();

      if (ctx.myTurn && ctx.timeLeft > 0 && ctx.timeLeft <= 5) {
        window.SFX?.play('turnTick');
      }

      if (ctx.timeLeft <= 0) {
        clearInterval(ctx.uiTimer);
        // Probe state right after server grace window so stalled turns advance promptly
        ctx.timeoutProbe = setTimeout(pollOnce, 3400);
      }
    }, 1000);
  }

  function renderTimerValue() {
    const num = document.getElementById('timer-num');
    if (!num) return;
    num.textContent = ctx.timeLeft;
    num.style.color = ctx.timeLeft <= 5 ? 'var(--red)' : 'var(--yellow)';
  }

  // ── SHOVEL MODE (PLANTS) ─────────────────────────────────────
  function toggleShovelMode() {
    if (!ctx.online || ctx.over || ctx.side !== 'plants') return;
    if (!ctx.myTurn) { window.SFX?.play('invalid'); gToast('te', '⏳ You can only shovel on your turn!'); return; }
    window.SFX?.play('click');
    setShovelMode(!ctx.shovelMode);
    if (ctx.shovelMode) {
      gToast('ti', '🪏 Click a plant to shovel (50% ☀️ refund)');
    }
  }

  function setShovelMode(on) {
    ctx.shovelMode = Boolean(on);
    document.querySelectorAll('.cell.shovel-target').forEach(el => el.classList.remove('shovel-target'));

    if (ctx.shovelMode) {
      state.selectedCard = null;
      clearCardHighlight();
      highlightShovelTargets();
    }

    const btn = document.getElementById('shovel-btn');
    if (btn) btn.classList.toggle('active-shovel', ctx.shovelMode);
  }

  function highlightShovelTargets() {
    for (let r = 0; r < ROWS; r++) {
      for (let c = 0; c < COLS; c++) {
        if (state.board[r][c]?.type === 'plant') {
          getCell(r, c)?.classList.add('shovel-target');
        }
      }
    }
  }

  async function shovelPlantAt(r, c) {
    if (ctx.over || ctx.busy) return;
    if (ctx.side !== 'plants') return;
    if (!ctx.myTurn) { gToast('te', '⏳ You can only shovel on your turn!'); return; }

    const unit = state.board[r][c];
    if (!unit || unit.type !== 'plant') {
      gToast('ti', '🪏 Click one of your plants to shovel it');
      return;
    }

    const backup = unit;
    const beforeSun = state.sun;
    const estRefund = Math.floor((unit.def.cost || 0) / 2);

    // Optimistic removal
    state.board[r][c] = null;
    renderCell(r, c);
    window.SFX?.play('shovel');
    state.sun += estRefund;
    updateCounters();
    setShovelMode(false);

    try {
      const data = await gameAPI('remove_unit', { match_id: ctx.matchId, row: r, col: c });
      clearBoard();
      applyUnits(data.units);
      applyState(data, { announce: false });
      floatTextAt(r, c, `+${data.refund ?? estRefund} ☀️`, 'var(--yellow)');
    } catch (err) {
      gToast('te', `❌ ${err.message}`);
      state.board[r][c] = backup;
      renderCell(r, c);
      state.sun = beforeSun;
      updateCounters();
    }
  }

  // ── PATCH BOARD.JS ──────────────────────────────────────────
  function patchBoardJS() {

    // ── Card selection (fixes zombie-side selection & enforces wave quota) ──
    const origSelectCard = window.selectCard;
    window.selectCard = function (side, id) {
      if (!ctx.online) { origSelectCard?.(side, id); return; }
      if (ctx.over || ctx.busy) return;

      const mySide = ctx.side === 'plants' ? 'plant' : 'zombie';
      if (side !== mySide) {
        window.SFX?.play('invalid');
        gToast('te', `You are playing as ${ctx.side}!`);
        return;
      }
      if (!ctx.myTurn) {
        window.SFX?.play('invalid');
        gToast('te', '⏳ Wait for your turn!');
        return;
      }

      setShovelMode(false);

      // Toggle off if clicking already selected card
      if (state.selectedCard && state.selectedCard.side === side && state.selectedCard.id === id) {
        window.SFX?.play('click');
        state.selectedCard = null;
        clearCardHighlight();
        return;
      }

      if (side === 'zombie' && ctx.waveDeployed >= ctx.waveQuota) {
        window.SFX?.play('invalid');
        gToast('ti', `🌊 Wave ${ctx.wave} deploy allowance full (${ctx.waveQuota}/${ctx.waveQuota})!`);
        return;
      }

      const def      = side === 'plant' ? PLANTS[id] : ZOMBIES[id];
      const resource = side === 'plant' ? state.sun : state.brain;
      if (!def) return;

      const cdInfo = ctx.cooldowns?.[id];
      if (cdInfo && cdInfo.turns_left > 0) {
        window.SFX?.play('invalid');
        gToast('ti', `⏳ ${def.name} recharging (${cdInfo.turns_left} turn${cdInfo.turns_left === 1 ? '' : 's'} left)!`);
        return;
      }

      if (resource < def.cost) {
        window.SFX?.play('invalid');
        gToast('te', `Not enough ${side === 'plant' ? '☀️ Sun' : '💀 Brains'}!`);
        return;
      }

      clearCardHighlight();
      state.selectedCard = { side, id };
      window.SFX?.play('cardSelect');
      const el = document.getElementById(`${side === 'plant' ? 'p' : 'z'}card-${id}`);
      if (el) el.classList.add('active-card');
      highlightValidCells(side);
    };

    // ── Place unit or Shovel (server-authoritative, no offline cherrySplash) ──
    const origOnCellClick = window.onCellClick ?? function () {};
    window.onCellClick = async function (r, c) {
      if (!ctx.online) { origOnCellClick(r, c); return; }
      if (ctx.over || ctx.busy) return;

      if (ctx.shovelMode) {
        await shovelPlantAt(r, c);
        return;
      }

      if (!ctx.myTurn) { gToast('te', '⏳ Not your turn!'); return; }
      if (!state.selectedCard) return;

      const { side, id } = state.selectedCard;
      const mySide = ctx.side === 'plants' ? 'plant' : 'zombie';
      if (side !== mySide) { gToast('te', `You are playing as ${ctx.side}!`); return; }

      const def      = side === 'plant' ? PLANTS[id] : ZOMBIES[id];
      const occupied = state.board[r][c];
      const validCol = (side === 'plant' && c <= 3) || (side === 'zombie' && c >= 5);

      if (!validCol) {
        flashInvalid(r, c);
        gToast('te', side === 'plant' ? '🌿 Plants deploy in columns 1–4!' : '🧟 Zombies deploy in columns 6–9!');
        return;
      }
      if (occupied) {
        flashInvalid(r, c);
        gToast('te', '⚠️ Cell already occupied!');
        return;
      }
      if (side === 'zombie' && ctx.waveDeployed >= ctx.waveQuota) {
        flashInvalid(r, c);
        gToast('ti', `🌊 Wave ${ctx.wave} allowance used (${ctx.waveQuota}/${ctx.waveQuota})`);
        return;
      }

      const before = {
        sun:       state.sun,
        brain:     state.brain,
        deployed:  ctx.waveDeployed,
        cooldowns: { ...ctx.cooldowns },
      };

      // Optimistic render (without triggering board.js offline cherrySplash!)
      placeUnit(r, c, side, def);
      window.SFX?.play(side === 'plant' ? 'placePlant' : 'placeZombie');
      if ((def.pvpCd ?? 0) > 0) {
        ctx.cooldowns[id] = { turns_left: def.pvpCd, total_turns: def.pvpCd };
      }
      if (side === 'plant') state.sun -= def.cost;
      else {
        state.brain -= def.cost;
        ctx.waveDeployed++;
      }
      updateCounters();
      clearCardHighlight();
      state.selectedCard = null;
      updateCardStates();

      try {
        const data = await gameAPI('place_unit', {
          match_id: ctx.matchId, unit_key: id, row: r, col: c,
        });
        handleIncomingSnapshot(data);
      } catch (err) {
        gToast('te', `❌ ${err.message}`);
        state.board[r][c] = null;
        renderCell(r, c);
        state.sun        = before.sun;
        state.brain      = before.brain;
        ctx.waveDeployed = before.deployed;
        ctx.cooldowns    = before.cooldowns;
        updateCounters();
        updateCardStates();
      }
    };

    // ── Right-click plant shovel (server-authoritative) ──
    const origRightClick = window.onCellRightClick;
    window.onCellRightClick = async function (r, c) {
      if (!ctx.online) { origRightClick?.(r, c); return; }
      if (ctx.side !== 'plants') return;
      if (state.board[r][c]?.type === 'plant') {
        await shovelPlantAt(r, c);
      }
    };

    // ── End turn ──
    window.endTurn = async function () {
      if (!ctx.online || ctx.over || ctx.busy) return;
      if (ctx.timeLeft <= 0) return;
      if (!ctx.myTurn) { gToast('te', '⏳ Not your turn!'); return; }

      setShovelMode(false);
      state.selectedCard = null;
      clearCardHighlight();

      const btn = document.getElementById('end-turn-btn');
      ctx.busy        = true;
      btn.disabled    = true;
      btn.textContent = '⏳ RESOLVING...';

      try {
        const data = await gameAPI('end_turn', { match_id: ctx.matchId });
        ctx.busy = false;
        handleIncomingSnapshot(data);
      } catch (err) {
        ctx.busy = false;
        gToast('te', `❌ ${err.message}`);
        btn.disabled    = !ctx.myTurn;
        btn.textContent = ctx.myTurn ? '⚡ END TURN' : '⏳ WAITING';
      }
    };

    // ── Surrender ──
    window.confirmSurrender = async function () {
      if (!ctx.online) {
        if (confirm('Surrender? 🧟')) triggerGameOver('lose');
        return;
      }
      if (ctx.over) return;
      if (!confirm('Surrender this match? Your opponent will win! 🏳')) return;

      try {
        const data = await gameAPI('surrender', { match_id: ctx.matchId });
        finishPvPMatch(data);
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

      const mySide    = ctx.side === 'plants' ? 'plant' : 'zombie';
      const quotaFull = ctx.waveDeployed >= ctx.waveQuota;

      Object.values(PLANTS).forEach(p => {
        const el = document.getElementById(`pcard-${p.id}`);
        if (!el) return;
        const cd   = mySide === 'plant' ? ctx.cooldowns?.[p.id] : null;
        const onCd = Boolean(cd && cd.turns_left > 0);
        if (typeof paintCardCooldown === 'function') {
          paintCardCooldown(`pcard-${p.id}`, {
            active: onCd,
            pct:    onCd ? (cd.turns_left / Math.max(1, cd.total_turns || p.pvpCd || 1)) * 100 : 0,
            label:  onCd ? `${cd.turns_left}T` : '',
          });
        }
        el.classList.toggle('card-disabled', !ctx.myTurn || mySide !== 'plant' || onCd || state.sun < p.cost);
      });

      Object.values(ZOMBIES).forEach(z => {
        const el = document.getElementById(`zcard-${z.id}`);
        if (!el) return;
        const cd   = mySide === 'zombie' ? ctx.cooldowns?.[z.id] : null;
        const onCd = Boolean(cd && cd.turns_left > 0);
        if (typeof paintCardCooldown === 'function') {
          paintCardCooldown(`zcard-${z.id}`, {
            active: onCd,
            pct:    onCd ? (cd.turns_left / Math.max(1, cd.total_turns || z.pvpCd || 1)) * 100 : 0,
            label:  onCd ? `${cd.turns_left}T` : '',
          });
        }
        el.classList.toggle('card-disabled', !ctx.myTurn || mySide !== 'zombie' || quotaFull || onCd || state.brain < z.cost);
      });
    };
  }

  // ── COMBAT LOG ANIMATION (replayed on BOTH clients) ──────────
  function animateCombatLog(log) {
    let step = 0;
    log.forEach((entry) => {
      if (entry.type === 'attack') {
        const delay = step * 180;
        step++;
        setTimeout(() => {
          const plantDef = PLANTS[entry.from?.unit];
          const proj     = plantDef?.proj;
          window.SFX?.play(plantDef?.slow ? 'shootSnow' : 'shootPea');
          if (entry.from && typeof triggerUnitAnim === 'function') {
            triggerUnitAnim(entry.from.row, entry.from.col, 'attack');
          }
          if (proj && entry.from && entry.to) {
            spawnProjectileBetween(entry.from.row, entry.from.col, entry.to.row, entry.to.col, proj);
          }
          setTimeout(() => {
            window.SFX?.play('hit');
            if (entry.to && typeof triggerUnitAnim === 'function') {
              triggerUnitAnim(entry.to.row, entry.to.col, 'hurt');
            }
            flashCellAndFloat(entry.to.row, entry.to.col, `-${entry.damage}`, '#52b788');
          }, proj ? 220 : 0);
        }, delay);
      } else if (entry.type === 'explode') {
        const delay = step * 180;
        step++;
        setTimeout(() => {
          window.SFX?.play('explode');
          floatTextAt(entry.row, entry.col, '🍒💥', '#fb8500');
        }, delay);
      } else if (entry.type === 'zombie_attack') {
        const delay = step * 180;
        step++;
        setTimeout(() => {
          window.SFX?.play('zombieBite');
          if (entry.from && typeof triggerUnitAnim === 'function') {
            triggerUnitAnim(entry.from.row, entry.from.col, 'attack');
          }
          if (entry.to && typeof triggerUnitAnim === 'function') {
            triggerUnitAnim(entry.to.row, entry.to.col, 'hurt');
          }
          flashCellAndFloat(entry.to.row, entry.to.col, `-${entry.damage}`, '#ff6b78');
        }, delay);
      } else if (entry.type === 'base_damage') {
        const delay = step * 180;
        step++;
        setTimeout(() => {
          window.SFX?.play('baseHit');
          floatDamageBase(entry.damage);
          gToast('te', `🏰 Base hit for -${entry.damage} HP!`);
        }, delay);
      } else if (entry.type === 'sun_income') {
        if (ctx.side === 'plants' && entry.amount > 0) {
          setTimeout(() => {
            window.SFX?.play('sun');
            const detail = entry.sunflower_sun > 0
              ? ` (+${entry.passive_sun}☀️ + ${entry.sunflower_sun}🌻)`
              : '';
            gToast('ts', `☀️ +${entry.amount} Sun${detail}`);
          }, step * 180);
        }
      } else if (entry.type === 'wave_cleared') {
        setTimeout(() => {
          const next = entry.next_wave || (entry.wave + 1);
          if (typeof showWaveAnnounce === 'function') showWaveAnnounce(next);
          const bonusTxt = ctx.side === 'plants' && entry.sun_bonus ? ` (+${entry.sun_bonus} ☀️)` : '';
          gToast('ts', `🌊 Wave ${entry.wave} cleared! Wave ${next} begins${bonusTxt}`);
        }, step * 180);
      }
    });

    return step > 0 ? step * 180 + 320 : 0;
  }

  function spawnProjectileBetween(r1, c1, r2, c2, proj) {
    const fromCell = getCell(r1, c1);
    const toCell   = getCell(r2, c2);
    if (!fromCell || !toCell) return;

    const fr = fromCell.getBoundingClientRect();
    const tr = toCell.getBoundingClientRect();
    const dx = tr.left - fr.left;
    const dur = Math.max(0.2, Math.min(0.42, Math.abs(dx) / 900));

    const el = document.createElement('div');
    el.className   = 'projectile';
    el.textContent = proj;
    el.style.left  = (fr.left + fr.width / 2 - 10) + 'px';
    el.style.top   = (fr.top  + fr.height / 2 - 10) + 'px';
    el.style.setProperty('--proj-dx',   dx + 'px');
    el.style.setProperty('--proj-dx50', (dx * 0.5) + 'px');
    el.style.setProperty('--proj-arc',  '-16px');
    el.style.setProperty('--proj-dur',  dur + 's');
    document.body.appendChild(el);
    setTimeout(() => el.remove(), dur * 1000 + 40);
  }

  function flashCellAndFloat(r, c, text, color) {
    const cell = getCell(r, c);
    if (cell) {
      cell.classList.add('flash-damage');
      setTimeout(() => cell.classList.remove('flash-damage'), 350);
    }
    floatTextAt(r, c, text, color);
  }

  function floatTextAt(r, c, text, color) {
    const cell = getCell(r, c);
    if (!cell) return;
    const rect = cell.getBoundingClientRect();
    const el   = document.createElement('div');
    el.className   = 'dmg-float';
    el.textContent = text;
    el.style.color = color;
    el.style.left  = (rect.left + rect.width / 2 - 14) + 'px';
    el.style.top   = (rect.top + 10) + 'px';
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 900);
  }

  function floatDamageBase(dmg) {
    const el = document.createElement('div');
    el.className   = 'dmg-float';
    el.textContent = `🏰 BASE -${dmg}`;
    el.style.color = 'var(--red)';
    el.style.left  = '70px';
    el.style.top   = '64px';
    document.body.appendChild(el);
    setTimeout(() => el.remove(), 950);
  }

  // ── IN-GAME PVP CHAT & QUICK EMOTES ──────────────────────────
  function toggleChat(forceState = null) {
    if (!ctx.online) return;
    ctx.chatOpen = forceState !== null ? Boolean(forceState) : !ctx.chatOpen;
    const panel  = document.getElementById('pvp-chat-panel');
    if (panel) panel.classList.toggle('open', ctx.chatOpen);

    if (ctx.chatOpen) {
      ctx.unreadChat = 0;
      paintUnreadBadge();
      const list = document.getElementById('pvp-chat-list');
      if (list) list.scrollTop = list.scrollHeight;
      setTimeout(() => document.getElementById('pvp-chat-input')?.focus(), 40);
    }
  }

  function paintUnreadBadge() {
    const badge = document.getElementById('pvp-chat-unread');
    if (!badge) return;
    badge.style.display = ctx.unreadChat > 0 ? 'inline-block' : 'none';
    badge.textContent   = ctx.unreadChat;
  }

  function syncMatchChat(messages, { initial = false } = {}) {
    if (!Array.isArray(messages)) return;
    const list = document.getElementById('pvp-chat-list');
    if (!list) return;

    messages.forEach((m) => {
      if (!m || ctx.renderedChatIds.has(m.id)) return;
      ctx.renderedChatIds.add(m.id);

      const empty = document.getElementById('pvp-chat-empty');
      if (empty) empty.remove();

      const isMe     = Number(m.user_id) === ctx.userId;
      const sideCls  = m.side === 'zombies' ? 'zombies' : 'plants';
      const sideIcon = sideCls === 'zombies' ? '🧟' : '🌿';

      const row = document.createElement('div');
      row.className = `pvp-chat-item${m.kind === 'emote' ? ' is-emote' : ''}`;
      row.innerHTML = `<span class="sender ${sideCls}">${sideIcon} ${escHtml(m.username)}${isMe ? ' (You)' : ''}:</span> <span class="msg-body">${escHtml(m.text)}</span>`;
      list.appendChild(row);
      while (list.children.length > 50) list.removeChild(list.firstChild);
      list.scrollTop = list.scrollHeight;

      if (!initial) {
        window.SFX?.play('chat');
        if (m.kind === 'emote' || (!isMe && !ctx.chatOpen)) {
          showSpeechBubble(sideCls, `${sideIcon} ${m.username}: ${m.text}`);
        }
        if (!isMe && !ctx.chatOpen) {
          ctx.unreadChat++;
          paintUnreadBadge();
        }
      }
    });
  }

  function showSpeechBubble(sideCls, label) {
    const layer = document.getElementById('pvp-emote-layer');
    if (!layer) return;
    const el = document.createElement('div');
    el.className   = `pvp-speech-bubble ${sideCls}`;
    el.textContent = label;
    layer.appendChild(el);
    while (layer.children.length > 3) layer.removeChild(layer.firstChild);
    setTimeout(() => el.remove(), 2850);
  }

  async function sendChatMessage(text, kind = 'text') {
    if (!ctx.online || !ctx.matchId || ctx.chatBusy) return;
    const clean = String(text ?? '').trim();
    if (!clean) return;

    ctx.chatBusy = true;
    try {
      const res = await fetch(CHAT_API, {
        method:  'POST',
        headers: {
          'Content-Type':  'application/json',
          'Authorization': `Bearer ${ctx.token}`,
        },
        body: JSON.stringify({
          action:   'send',
          channel:  'match',
          match_id: ctx.matchId,
          kind,
          text:     clean,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        gToast('ti', data.error || 'Slow down on chat!');
        return;
      }
      if (data.message) {
        syncMatchChat([data.message], { initial: false });
      }
      if (kind === 'text') {
        const inp = document.getElementById('pvp-chat-input');
        if (inp) inp.value = '';
      }
    } catch (_) {
      gToast('te', '⚠️ Could not send chat message');
    } finally {
      ctx.chatBusy = false;
    }
  }

  function sendChat() {
    const inp = document.getElementById('pvp-chat-input');
    if (!inp) return;
    sendChatMessage(inp.value, 'text');
  }

  function sendEmote(emoteText) {
    sendChatMessage(emoteText, 'emote');
  }

  function escHtml(s) {
    return String(s ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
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

  return { init, ctx, toggleShovelMode, toggleChat, sendChat, sendEmote };

})();

// ── BOOT ────────────────────────────────────────────────────────
window.addEventListener('load', () => {
  Game.init();
});
