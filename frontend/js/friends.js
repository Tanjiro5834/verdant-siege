/**
 * Verdant Siege — Friends & Direct 1v1 Challenge Module
 * ─────────────────────────────────────────────────────────────
 * Powers the right-hand Friends panel in lobby.html:
 *   - Live online / in-game / offline presence heartbeat
 *   - Add Friend modal with live username search + outgoing requests
 *   - One-click Accept / Decline for incoming friend requests
 *   - Direct 1v1 PvP Challenge flow (Mode + Side picker -> live invite -> board.html)
 */

'use strict';

const Friends = (() => {
  const API_URL        = '../backend/api/Friends.php';
  const POLL_NORMAL_MS = 3500;
  const POLL_FAST_MS   = 1200;   // faster polling while waiting on an outgoing duel
  const CHALLENGE_MAX  = 25;

  let st = {
    pollTimer:          null,
    searchTimer:        null,
    friends:            [],
    incomingReqs:       [],
    outgoingReqs:       [],
    challengeTarget:    null,    // { user_id, username, elo_rating }
    challengeMode:      'casual',
    challengeSide:      'random',
    activeOutId:        null,    // pending outgoing challenge_id
    activeInId:         null,    // currently displayed incoming challenge_id
    handledChallengeIds: new Set(),
    countdownTimer:     null,
    countdownLeft:      0,
    busyRespond:        false,
  };

  function getToken() {
    return sessionStorage.getItem('auth_token') || '';
  }

  function authHeaders() {
    const h = { 'Content-Type': 'application/json' };
    const tok = getToken();
    if (tok) h['Authorization'] = `Bearer ${tok}`;
    return h;
  }

  // ─────────────────────────────────────────────────────────────
  // INIT
  // ─────────────────────────────────────────────────────────────
  function init() {
    if (!getToken()) return;
    injectModals();
    refresh();
    schedulePoll(POLL_NORMAL_MS);
  }

  function schedulePoll(ms) {
    if (st.pollTimer) clearInterval(st.pollTimer);
    st.pollTimer = setInterval(refresh, ms);
  }

  // ─────────────────────────────────────────────────────────────
  // POLL PRESENCE, FRIENDS & CHALLENGES
  // ─────────────────────────────────────────────────────────────
  async function refresh() {
    if (!getToken()) return;
    try {
      const res  = await fetch(`${API_URL}?action=list`, { headers: authHeaders() });
      if (!res.ok) return;
      const data = await res.json();
      if (!data.success) return;

      st.friends      = data.friends || [];
      st.incomingReqs = data.incoming_requests || [];
      st.outgoingReqs = data.outgoing_requests || [];

      renderIncomingRequests(st.incomingReqs);
      renderFriendsList(st.friends);
      renderOutgoingRequestsInModal();

      // Update real online count in lobby chat header
      const onlineCountEl = document.getElementById('online-count');
      if (onlineCountEl && typeof data.online_total === 'number') {
        onlineCountEl.textContent = `${data.online_total} online`;
      }

      handleIncomingChallenge(data.incoming_challenge);
      handleOutgoingChallenge(data.outgoing_challenge);
    } catch (_) { /* transient network error */ }
  }

  // ─────────────────────────────────────────────────────────────
  // RENDER FRIENDS & REQUESTS
  // ─────────────────────────────────────────────────────────────
  function renderIncomingRequests(reqs) {
    const badge = document.getElementById('friends-req-badge');
    const wrap  = document.getElementById('friends-requests');
    if (!wrap) return;

    if (badge) {
      badge.style.display = reqs.length > 0 ? 'inline-block' : 'none';
      badge.textContent   = reqs.length;
    }

    if (reqs.length === 0) {
      wrap.style.display = 'none';
      wrap.innerHTML     = '';
      return;
    }

    wrap.style.display = 'block';
    wrap.innerHTML = `
      <p class="font-label text-xs font-bold mb-2" style="color:var(--yellow); letter-spacing:1px">
        REQUESTS — ${reqs.length}
      </p>
      ${reqs.map(r => `
        <div class="friend-req-card">
          <div class="friend-avatar" style="width:32px;height:32px;font-size:1rem">${esc(r.avatar_emoji || '🌻')}</div>
          <div style="flex:1; min-width:0">
            <p class="friend-name" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(r.username)}</p>
            <p class="friend-status">ELO ${Number(r.elo_rating).toLocaleString()}</p>
          </div>
          <button class="req-act-btn accept" title="Accept" onclick="Friends.respondRequest(${r.friendship_id}, 'accept')">✓</button>
          <button class="req-act-btn decline" title="Decline" onclick="Friends.respondRequest(${r.friendship_id}, 'decline')">✕</button>
        </div>
      `).join('')}
    `;
  }

  function renderFriendsList(friends) {
    const onlineEl  = document.getElementById('friends-online');
    const offlineEl = document.getElementById('friends-offline');
    const onCount   = document.getElementById('online-friends');
    const offCount  = document.getElementById('offline-friends');
    if (!onlineEl || !offlineEl) return;

    const onlineList  = friends.filter(f => f.status !== 'offline');
    const offlineList = friends.filter(f => f.status === 'offline');

    if (onCount)  onCount.textContent  = onlineList.length;
    if (offCount) offCount.textContent = offlineList.length;

    if (friends.length === 0) {
      onlineEl.innerHTML = `
        <p style="font-family:'Baloo 2',sans-serif; font-size:0.78rem; color:rgba(254,250,224,0.42); padding:10px 4px; text-align:center;">
          No friends yet — click <strong>+</strong> to add a gardener! 🌱
        </p>
      `;
      offlineEl.innerHTML = '';
      return;
    }

    onlineEl.innerHTML = onlineList.length > 0
      ? onlineList.map(f => friendRowHTML(f)).join('')
      : `<p style="font-family:'Baloo 2',sans-serif; font-size:0.74rem; color:rgba(254,250,224,0.32); padding:4px 2px;">No friends online</p>`;

    offlineEl.innerHTML = offlineList.map(f => friendRowHTML(f)).join('');
  }

  function friendRowHTML(f) {
    const avatarInner = f.avatar_url
      ? `<img src="${esc(f.avatar_url)}" style="width:100%;height:100%;border-radius:50%;object-fit:cover" onerror="this.parentElement.textContent='🌻'" />`
      : esc(f.avatar_emoji || '🌻');

    const canDuel = f.status === 'online';
    return `
      <div class="friend-row" title="${esc(f.username)} · ELO ${Number(f.elo_rating).toLocaleString()}">
        <div class="friend-avatar">
          ${avatarInner}
          <div class="status-dot ${esc(f.status)}"></div>
        </div>
        <div style="min-width:0; flex:1">
          <p class="friend-name" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(f.username)}</p>
          <p class="friend-status">${esc(f.status_text)} · ${Number(f.elo_rating)} ELO</p>
        </div>
        <div class="friend-actions">
          ${canDuel ? `<button class="invite-btn" onclick="Friends.openChallengeSetup(${f.user_id})">⚔️ Duel</button>` : ''}
          <button class="unfriend-btn" title="Remove ${esc(f.username)}" onclick="Friends.removeFriend(${f.user_id}, '${escJs(f.username)}')">✕</button>
        </div>
      </div>
    `;
  }

  // ─────────────────────────────────────────────────────────────
  // FRIEND REQUEST ACTIONS
  // ─────────────────────────────────────────────────────────────
  function openAddModal() {
    openModal('add-friend-modal');
    const inp = document.getElementById('af-username-input');
    if (inp) {
      inp.value = '';
      setTimeout(() => inp.focus(), 80);
    }
    const results = document.getElementById('af-search-results');
    if (results) results.innerHTML = '';
    renderOutgoingRequestsInModal();
  }

  function onSearchInput(val) {
    clearTimeout(st.searchTimer);
    const q       = val.trim();
    const results = document.getElementById('af-search-results');
    if (!results) return;

    if (q.length < 2) {
      results.innerHTML = '';
      return;
    }

    st.searchTimer = setTimeout(async () => {
      try {
        const res  = await fetch(`${API_URL}?action=search&q=${encodeURIComponent(q)}`, { headers: authHeaders() });
        const data = await res.json();
        if (!data.success) return;
        renderSearchResults(data.users || []);
      } catch (_) {}
    }, 260);
  }

  function renderSearchResults(users) {
    const cont = document.getElementById('af-search-results');
    if (!cont) return;

    if (users.length === 0) {
      cont.innerHTML = `<p style="font-family:'Baloo 2',sans-serif; font-size:0.78rem; color:var(--text-muted); text-align:center; padding:8px;">No matching players found</p>`;
      return;
    }

    cont.innerHTML = users.map(u => {
      let btnHTML = '';
      if (u.relation === 'friends') {
        btnHTML = `<span style="font-family:'Baloo 2',sans-serif;font-size:0.74rem;font-weight:800;color:var(--green-light)">✓ Friends</span>`;
      } else if (u.relation === 'outgoing_pending') {
        btnHTML = `<span style="font-family:'Baloo 2',sans-serif;font-size:0.74rem;font-weight:800;color:var(--yellow)">⏳ Sent</span>`;
      } else if (u.relation === 'incoming_pending' && u.friendship_id) {
        btnHTML = `<button class="invite-btn" onclick="Friends.respondRequest(${u.friendship_id}, 'accept')">✓ Accept</button>`;
      } else {
        btnHTML = `<button class="invite-btn" onclick="Friends.sendRequestById(${u.user_id})">➕ Add</button>`;
      }

      return `
        <div class="search-user-row">
          <div style="display:flex;align-items:center;gap:9px;min-width:0">
            <div class="friend-avatar" style="width:32px;height:32px;font-size:1rem">${esc(u.avatar_emoji || '🌻')}</div>
            <div style="min-width:0">
              <p class="friend-name" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(u.username)}</p>
              <p class="friend-status">ELO ${Number(u.elo_rating).toLocaleString()}</p>
            </div>
          </div>
          ${btnHTML}
        </div>
      `;
    }).join('');
  }

  function renderOutgoingRequestsInModal() {
    const wrap = document.getElementById('af-outgoing-wrap');
    if (!wrap) return;

    if (!st.outgoingReqs.length) {
      wrap.innerHTML = '';
      return;
    }

    wrap.innerHTML = `
      <div style="margin-top:14px; padding-top:12px; border-top:1px solid rgba(255,255,255,0.08)">
        <p class="font-label text-xs font-bold mb-2" style="color:var(--text-muted); letter-spacing:1px">PENDING SENT (${st.outgoingReqs.length})</p>
        ${st.outgoingReqs.map(r => `
          <div class="search-user-row">
            <span class="friend-name">${esc(r.username)} <span style="color:var(--text-muted);font-weight:600">· ${r.elo_rating} ELO</span></span>
            <button class="req-act-btn decline" style="width:auto;padding:0 10px;font-size:0.72rem" onclick="Friends.cancelOutgoing(${r.user_id})">Cancel</button>
          </div>
        `).join('')}
      </div>
    `;
  }

  async function sendRequestFromInput() {
    const inp = document.getElementById('af-username-input');
    const val = inp ? inp.value.trim() : '';
    if (!val) {
      notify('error', 'Enter a username first');
      return;
    }
    try {
      const data = await postAPI('request', { username: val });
      notify('success', data.message || 'Friend request sent!');
      if (inp) inp.value = '';
      const results = document.getElementById('af-search-results');
      if (results) results.innerHTML = '';
      await refresh();
    } catch (err) {
      notify('error', `❌ ${err.message}`);
    }
  }

  async function sendRequestById(targetId) {
    try {
      const data = await postAPI('request', { target_id: targetId });
      notify('success', data.message || 'Friend request sent!');
      const inp = document.getElementById('af-username-input');
      if (inp && inp.value.trim().length >= 2) onSearchInput(inp.value);
      await refresh();
    } catch (err) {
      notify('error', `❌ ${err.message}`);
    }
  }

  async function respondRequest(friendshipId, decision) {
    try {
      const data = await postAPI('respond', { friendship_id: friendshipId, decision });
      window.SFX?.play(decision === 'accept' ? 'sun' : 'click');
      notify(decision === 'accept' ? 'success' : 'info', data.message || 'Updated');
      const inp = document.getElementById('af-username-input');
      if (inp && inp.value.trim().length >= 2) onSearchInput(inp.value);
      await refresh();
    } catch (err) {
      notify('error', `❌ ${err.message}`);
    }
  }

  async function cancelOutgoing(userId) {
    try {
      await postAPI('remove', { friend_id: userId });
      notify('info', '🌿 Friend request cancelled');
      await refresh();
    } catch (err) {
      notify('error', `❌ ${err.message}`);
    }
  }

  async function removeFriend(friendId, username) {
    if (!confirm(`Remove ${username} from your friends list?`)) return;
    try {
      await postAPI('remove', { friend_id: friendId });
      notify('info', `Removed ${username}`);
      await refresh();
    } catch (err) {
      notify('error', `❌ ${err.message}`);
    }
  }

  // ─────────────────────────────────────────────────────────────
  // DIRECT 1V1 CHALLENGE — SENDER FLOW
  // ─────────────────────────────────────────────────────────────
  function openChallengeSetup(friendUserId) {
    const friend = st.friends.find(f => f.user_id === friendUserId);
    if (!friend) return;

    st.challengeTarget = friend;
    st.challengeMode   = 'casual';
    st.challengeSide   = 'random';

    const titleEl = document.getElementById('cs-opponent-name');
    if (titleEl) titleEl.textContent = `${friend.username} (${friend.elo_rating} ELO)`;

    syncChallengeOptionButtons();
    openModal('challenge-setup-modal');
  }

  function pickMode(mode) {
    st.challengeMode = mode;
    syncChallengeOptionButtons();
  }

  function pickSide(side) {
    st.challengeSide = side;
    syncChallengeOptionButtons();
  }

  function syncChallengeOptionButtons() {
    ['casual', 'ranked'].forEach(m => {
      const btn = document.getElementById(`cs-mode-${m}`);
      if (!btn) return;
      btn.className = 'challenge-opt-btn' + (st.challengeMode === m ? (m === 'ranked' ? ' selected-purple' : ' selected') : '');
    });
    ['random', 'plants', 'zombies'].forEach(s => {
      const btn = document.getElementById(`cs-side-${s}`);
      if (!btn) return;
      btn.className = 'challenge-opt-btn' + (st.challengeSide === s ? (s === 'zombies' ? ' selected-purple' : ' selected') : '');
    });
  }

  async function sendChallenge() {
    if (!st.challengeTarget) return;

    // Leave public matchmaking queue if searching
    if (window.MM) {
      try { await MM.cancel(true); } catch (_) {}
    }

    try {
      const data = await postAPI('challenge_send', {
        friend_id: st.challengeTarget.user_id,
        mode:      st.challengeMode,
        host_side: st.challengeSide,
      });

      closeModal('challenge-setup-modal');
      st.activeOutId = data.challenge_id;
      showOutgoingWaitModal(data.challenge);
      schedulePoll(POLL_FAST_MS);
      notify('success', data.message || '⚔️ Challenge sent!');
    } catch (err) {
      notify('error', `❌ ${err.message}`);
    }
  }

  function showOutgoingWaitModal(ch) {
    const oppEl  = document.getElementById('cw-target-name');
    const metaEl = document.getElementById('cw-meta');
    if (oppEl)  oppEl.textContent = ch.target?.username ?? 'Friend';
    if (metaEl) {
      const modeTxt = ch.mode === 'ranked' ? '🏆 Ranked Duel' : '🌱 Casual Duel';
      const sideTxt = ch.host_side === 'plants'
        ? 'You: 🌿 Plants'
        : ch.host_side === 'zombies'
          ? 'You: 🧟 Zombies'
          : '🎲 Random Sides';
      metaEl.textContent = `${modeTxt} · ${sideTxt}`;
    }

    openModal('challenge-wait-modal');
    startModalCountdown('cw-timer-fill', 'cw-timer-num', ch.time_left ?? CHALLENGE_MAX, () => {
      cancelChallenge(true);
    });
  }

  async function cancelChallenge(expired = false) {
    const cid = st.activeOutId;
    st.activeOutId = null;
    if (cid) st.handledChallengeIds.add(cid);
    stopModalCountdown();
    closeModal('challenge-wait-modal');
    schedulePoll(POLL_NORMAL_MS);

    if (cid && !expired) {
      try { await postAPI('challenge_cancel', { challenge_id: cid }); } catch (_) {}
      notify('info', '🌿 Challenge cancelled');
    } else if (expired) {
      notify('info', '⏰ Challenge expired');
    }
  }

  function handleOutgoingChallenge(ch) {
    if (!ch) return;
    if (st.handledChallengeIds.has(ch.challenge_id)) return;

    if (ch.status === 'accepted' && ch.match_id) {
      st.handledChallengeIds.add(ch.challenge_id);
      st.activeOutId = null;
      stopModalCountdown();
      closeModal('challenge-wait-modal');
      notify('success', '⚔️ Challenge accepted! Entering battle...');
      window.location.href = `./board.html?match_id=${encodeURIComponent(ch.match_id)}&side=${encodeURIComponent(ch.side || 'plants')}&mode=${encodeURIComponent(ch.mode || 'casual')}`;
      return;
    }

    if (ch.status === 'declined') {
      st.handledChallengeIds.add(ch.challenge_id);
      st.activeOutId = null;
      stopModalCountdown();
      closeModal('challenge-wait-modal');
      schedulePoll(POLL_NORMAL_MS);
      notify('info', `🌿 ${ch.target?.username ?? 'Friend'} declined the duel`);
      return;
    }

    if (ch.status === 'expired') {
      st.handledChallengeIds.add(ch.challenge_id);
      st.activeOutId = null;
      stopModalCountdown();
      closeModal('challenge-wait-modal');
      schedulePoll(POLL_NORMAL_MS);
      notify('info', '⏰ Duel invite expired');
    }
  }

  // ─────────────────────────────────────────────────────────────
  // DIRECT 1V1 CHALLENGE — RECEIVER FLOW
  // ─────────────────────────────────────────────────────────────
  function handleIncomingChallenge(ch) {
    if (!ch || ch.status !== 'pending') {
      if (st.activeInId) {
        st.activeInId = null;
        stopModalCountdown();
        closeModal('challenge-incoming-modal');
      }
      return;
    }

    if (st.handledChallengeIds.has(ch.challenge_id)) return;
    if (st.activeInId === ch.challenge_id) return;

    st.activeInId = ch.challenge_id;

    const modeEl = document.getElementById('ci-mode');
    const fromEl = document.getElementById('ci-challenger');
    const eloEl  = document.getElementById('ci-elo');
    const sideEl = document.getElementById('ci-your-side');

    if (modeEl) modeEl.textContent = ch.mode === 'ranked' ? '🏆 Ranked Friend Duel' : '🌱 Casual Friend Duel';
    if (fromEl) fromEl.textContent = ch.challenger?.username ?? 'Friend';
    if (eloEl)  eloEl.textContent  = `Challenger ELO: ${ch.challenger?.elo ?? 1200}`;
    if (sideEl) {
      sideEl.innerHTML = ch.target_side_hint === 'plants'
        ? '🌿 You play as <strong>Plants</strong> (Defend Left)'
        : ch.target_side_hint === 'zombies'
          ? '🧟 You play as <strong>Zombies</strong> (Attack Right)'
          : '🎲 <strong>Random Sides</strong> assigned on accept';
    }

    openModal('challenge-incoming-modal');
    window.SFX?.play('matchFound');
    notify('info', `⚔️ ${ch.challenger?.username ?? 'A friend'} challenged you to a 1v1 duel!`);

    startModalCountdown('ci-timer-fill', 'ci-timer-num', ch.time_left ?? CHALLENGE_MAX, () => {
      st.handledChallengeIds.add(ch.challenge_id);
      st.activeInId = null;
      closeModal('challenge-incoming-modal');
    });
  }

  async function respondChallenge(decision) {
    const cid = st.activeInId;
    if (!cid || st.busyRespond) return;
    st.busyRespond = true;

    try {
      if (decision === 'accept' && window.MM) {
        try { await MM.cancel(true); } catch (_) {}
      }

      const data = await postAPI('challenge_respond', { challenge_id: cid, decision });
      st.handledChallengeIds.add(cid);
      st.activeInId = null;
      stopModalCountdown();
      closeModal('challenge-incoming-modal');

      if (decision === 'accept' && data.match_id) {
        notify('success', '⚔️ Entering battle!');
        window.location.href = `./board.html?match_id=${encodeURIComponent(data.match_id)}&side=${encodeURIComponent(data.side)}&mode=${encodeURIComponent(data.mode)}`;
        return;
      }

      notify('info', '🌿 Duel declined');
    } catch (err) {
      st.activeInId = null;
      stopModalCountdown();
      closeModal('challenge-incoming-modal');
      notify('error', `❌ ${err.message}`);
    } finally {
      st.busyRespond = false;
    }
  }

  // ─────────────────────────────────────────────────────────────
  // MODAL COUNTDOWN & INJECTION
  // ─────────────────────────────────────────────────────────────
  function startModalCountdown(barId, numId, seconds, onExpire) {
    stopModalCountdown();
    st.countdownLeft = Math.max(1, seconds);
    paintCountdown(barId, numId);

    st.countdownTimer = setInterval(() => {
      st.countdownLeft--;
      paintCountdown(barId, numId);
      if (st.countdownLeft <= 0) {
        stopModalCountdown();
        onExpire?.();
      }
    }, 1000);
  }

  function paintCountdown(barId, numId) {
    const bar = document.getElementById(barId);
    const num = document.getElementById(numId);
    const s   = Math.max(0, st.countdownLeft);
    if (num) num.textContent = s;
    if (bar) {
      bar.style.width = Math.min(100, (s / CHALLENGE_MAX) * 100) + '%';
      bar.style.background = s <= 5
        ? 'var(--red)'
        : 'linear-gradient(90deg, var(--green-light), var(--yellow))';
    }
  }

  function stopModalCountdown() {
    if (st.countdownTimer) {
      clearInterval(st.countdownTimer);
      st.countdownTimer = null;
    }
  }

  function injectModals() {
    const wrapper = document.createElement('div');
    wrapper.innerHTML = `
      <!-- ADD FRIEND MODAL -->
      <div class="modal-overlay" id="add-friend-modal">
        <div class="modal-box" style="max-width:420px">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
            <h2 class="font-game text-xl" style="color:var(--green-light);letter-spacing:1.2px">🌿 Add Friend</h2>
            <button onclick="closeModal('add-friend-modal')" style="background:none;border:none;color:var(--text-muted);cursor:pointer;font-size:1.2rem">✕</button>
          </div>

          <p class="font-label text-xs font-bold mb-2" style="color:var(--text-muted)">SEARCH OR ENTER USERNAME</p>
          <div style="display:flex;gap:8px;margin-bottom:12px">
            <input type="text" id="af-username-input" class="chat-input" placeholder="Type username (e.g. SunGod99)…" maxlength="50"
                   oninput="Friends.onSearchInput(this.value)"
                   onkeydown="if(event.key==='Enter') Friends.sendRequestFromInput()" />
            <button id="af-send-btn" onclick="Friends.sendRequestFromInput()" style="padding:0 16px;border-radius:10px;background:linear-gradient(135deg,var(--green-deep),var(--green-mid));border:1.5px solid var(--green-light);color:#fff;font-family:'Londrina Solid',cursive;font-weight:900;font-size:0.95rem;letter-spacing:1px;cursor:pointer;white-space:nowrap">
              ➕ SEND
            </button>
          </div>

          <div id="af-search-results" style="max-height:210px;overflow-y:auto"></div>
          <div id="af-outgoing-wrap"></div>
        </div>
      </div>

      <!-- 1V1 CHALLENGE SETUP MODAL -->
      <div class="modal-overlay" id="challenge-setup-modal">
        <div class="modal-box" style="max-width:410px;text-align:center">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
            <h2 class="font-game text-xl" style="color:var(--yellow);letter-spacing:1.2px">⚔️ 1v1 Friend Duel</h2>
            <button onclick="closeModal('challenge-setup-modal')" style="background:none;border:none;color:var(--text-muted);cursor:pointer;font-size:1.2rem">✕</button>
          </div>

          <p class="font-label text-sm font-bold mb-4" style="color:var(--text-light)">
            Challenging <span id="cs-opponent-name" style="color:var(--green-light)">—</span>
          </p>

          <p class="font-label text-xs font-bold mb-2" style="color:var(--text-muted);text-align:left;letter-spacing:1px">MATCH MODE</p>
          <div style="display:flex;gap:8px;margin-bottom:14px">
            <button type="button" id="cs-mode-casual" class="challenge-opt-btn selected" onclick="Friends.pickMode('casual')">🌱 Casual</button>
            <button type="button" id="cs-mode-ranked" class="challenge-opt-btn" onclick="Friends.pickMode('ranked')">🏆 Ranked (ELO)</button>
          </div>

          <p class="font-label text-xs font-bold mb-2" style="color:var(--text-muted);text-align:left;letter-spacing:1px">YOUR SIDE</p>
          <div style="display:flex;gap:8px;margin-bottom:20px">
            <button type="button" id="cs-side-random" class="challenge-opt-btn selected" onclick="Friends.pickSide('random')">🎲 Random</button>
            <button type="button" id="cs-side-plants" class="challenge-opt-btn" onclick="Friends.pickSide('plants')">🌿 Plants</button>
            <button type="button" id="cs-side-zombies" class="challenge-opt-btn" onclick="Friends.pickSide('zombies')">🧟 Zombies</button>
          </div>

          <button id="cs-send-btn" onclick="Friends.sendChallenge()" style="width:100%;padding:12px;border-radius:14px;background:linear-gradient(135deg,#2d6a4f,#4a7c59);border:2px solid #52b788;color:#fff;font-family:'Londrina Solid',cursive;font-weight:900;font-size:1.1rem;letter-spacing:1.2px;cursor:pointer;box-shadow:0 4px 18px rgba(45,106,79,0.45)">
            ⚔️ SEND CHALLENGE
          </button>
        </div>
      </div>

      <!-- OUTGOING CHALLENGE WAITING MODAL -->
      <div class="modal-overlay" id="challenge-wait-modal">
        <div class="modal-box" style="max-width:390px;text-align:center">
          <div style="font-size:2.6rem;margin-bottom:8px">⚔️</div>
          <h2 class="font-game text-2xl" style="color:var(--yellow);letter-spacing:1.5px;margin-bottom:4px">DUEL SENT!</h2>
          <p class="font-label text-sm font-bold" style="color:var(--text-light);margin-bottom:4px">
            Waiting for <span id="cw-target-name" style="color:var(--green-light)">Friend</span>…
          </p>
          <p id="cw-meta" class="font-label text-xs font-bold" style="color:var(--text-muted);margin-bottom:16px"></p>

          <div style="height:6px;background:rgba(255,255,255,0.1);border-radius:999px;overflow:hidden;margin-bottom:6px">
            <div id="cw-timer-fill" style="height:100%;width:100%;border-radius:999px;transition:width 1s linear"></div>
          </div>
          <p class="font-game text-2xl" style="color:var(--yellow);margin-bottom:16px"><span id="cw-timer-num">25</span>s</p>

          <button id="cw-cancel-btn" onclick="Friends.cancelChallenge(false)" style="width:100%;padding:11px;border-radius:13px;background:rgba(230,57,70,0.16);border:2px solid rgba(230,57,70,0.4);color:#ff6b78;font-family:'Londrina Solid',cursive;font-weight:900;font-size:1rem;letter-spacing:1px;cursor:pointer">
            ✕ CANCEL CHALLENGE
          </button>
        </div>
      </div>

      <!-- INCOMING 1V1 CHALLENGE MODAL -->
      <div class="modal-overlay" id="challenge-incoming-modal">
        <div class="modal-box" style="max-width:410px;text-align:center;border-color:rgba(255,209,102,0.45)">
          <div style="font-size:2.8rem;margin-bottom:6px">⚔️</div>
          <p id="ci-mode" class="font-label text-xs font-bold" style="color:var(--text-muted);letter-spacing:2px;text-transform:uppercase;margin-bottom:4px"></p>
          <h2 class="font-game text-3xl" style="color:var(--yellow);letter-spacing:1.8px;margin-bottom:4px">1V1 CHALLENGE!</h2>
          <p class="font-label text-base font-bold" style="color:var(--text-light);margin-bottom:2px">
            <span id="ci-challenger" style="color:var(--green-light)">Friend</span> wants to battle!
          </p>
          <p id="ci-elo" class="font-label text-xs font-bold" style="color:var(--text-muted);margin-bottom:12px"></p>

          <div style="padding:10px 16px;border-radius:13px;background:rgba(82,183,136,0.12);border:1px solid rgba(82,183,136,0.28);font-family:'Baloo 2',sans-serif;font-size:0.88rem;font-weight:700;color:var(--text-light);margin-bottom:16px">
            <span id="ci-your-side"></span>
          </div>

          <div style="height:6px;background:rgba(255,255,255,0.1);border-radius:999px;overflow:hidden;margin-bottom:6px">
            <div id="ci-timer-fill" style="height:100%;width:100%;border-radius:999px;transition:width 1s linear"></div>
          </div>
          <p class="font-game text-2xl" style="color:var(--yellow);margin-bottom:16px"><span id="ci-timer-num">25</span>s</p>

          <div style="display:flex;gap:10px">
            <button id="ci-accept-btn" onclick="Friends.respondChallenge('accept')" style="flex:1;padding:12px;border-radius:14px;background:linear-gradient(135deg,#2d6a4f,#4a7c59);border:2px solid #52b788;color:#fff;font-family:'Londrina Solid',cursive;font-weight:900;font-size:1.05rem;letter-spacing:1px;cursor:pointer">
              ✅ ACCEPT DUEL
            </button>
            <button id="ci-decline-btn" onclick="Friends.respondChallenge('decline')" style="flex:1;padding:12px;border-radius:14px;background:rgba(230,57,70,0.16);border:2px solid rgba(230,57,70,0.4);color:#ff6b78;font-family:'Londrina Solid',cursive;font-weight:900;font-size:1.05rem;letter-spacing:1px;cursor:pointer">
              ✕ DECLINE
            </button>
          </div>
        </div>
      </div>
    `;
    document.body.appendChild(wrapper);

    wrapper.querySelectorAll('.modal-overlay').forEach(m => {
      m.addEventListener('click', (e) => {
        if (e.target === m && m.id !== 'challenge-wait-modal' && m.id !== 'challenge-incoming-modal') {
          closeModal(m.id);
        }
      });
    });
  }

  // ─────────────────────────────────────────────────────────────
  // HELPERS
  // ─────────────────────────────────────────────────────────────
  async function postAPI(action, body = {}) {
    body.action = action;
    const res = await fetch(API_URL, {
      method:  'POST',
      headers: authHeaders(),
      body:    JSON.stringify(body),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  }

  function notify(type, msg) {
    if (typeof toast === 'function') toast(type, msg);
  }

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function escJs(str) {
    return String(str ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
  }

  return {
    init,
    refresh,
    openAddModal,
    onSearchInput,
    sendRequestFromInput,
    sendRequestById,
    respondRequest,
    cancelOutgoing,
    removeFriend,
    openChallengeSetup,
    pickMode,
    pickSide,
    sendChallenge,
    cancelChallenge,
    respondChallenge,
  };
})();

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', Friends.init);
} else {
  Friends.init();
}
