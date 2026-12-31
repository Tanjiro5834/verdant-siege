/**
 * Verdant Siege — Garden Shop & Cosmetics Locker Module
 * ─────────────────────────────────────────────────────────────
 * Connects #shop-modal in lobby.html to backend/api/Shop.php:
 *   - Real coin & gem purchases persisted in user_inventory
 *   - Exclusive slot equipping (Board Theme, Avatar/Card Frame, Boost, VIP Pass)
 *   - Live sync with navbar wallet & Lobby avatar ring cosmetics
 */

'use strict';

const Shop = (() => {
  const API_URL = '../backend/api/Shop.php';

  let st = {
    tab:      'all',     // 'all' | 'cosmetics' | 'boosts' | 'locker'
    wallet:   { coins: 0, gems: 0 },
    items:    [],
    equipped: {},
    busyKey:  null,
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

  async function init() {
    if (!getToken()) return;
    await refresh();
  }

  async function refresh() {
    if (!getToken()) return;
    try {
      const res  = await fetch(`${API_URL}?action=catalog`, { headers: authHeaders() });
      if (!res.ok) return;
      const data = await res.json();
      if (!data.success) return;
      applyPayload(data);
    } catch (_) {}
  }

  function applyPayload(data) {
    st.wallet   = data.wallet || st.wallet;
    st.items    = data.items || [];
    st.equipped = data.equipped || {};

    // Sync navbar & shop modal wallet counters
    setText('coin-count', Number(st.wallet.coins).toLocaleString());
    setText('gem-count',  Number(st.wallet.gems).toLocaleString());
    setText('shop-coins', Number(st.wallet.coins).toLocaleString());
    setText('shop-gems',  Number(st.wallet.gems).toLocaleString());

    sessionStorage.setItem('coins', st.wallet.coins);
    sessionStorage.setItem('gems',  st.wallet.gems);

    if (typeof applyLobbyCosmetics === 'function') {
      applyLobbyCosmetics(st.equipped);
    } else {
      sessionStorage.setItem('equipped_cosmetics', JSON.stringify(st.equipped));
    }

    renderGrid();
  }

  function setTab(tab) {
    st.tab = tab;
    document.querySelectorAll('#shop-tabs .shop-tab').forEach(btn => {
      btn.classList.toggle('active', btn.dataset.tab === tab);
    });
    renderGrid();
  }

  function slotLabel(slot) {
    switch (slot) {
      case 'board_theme': return '🎨 Board Theme';
      case 'frame_skin':  return '🖼️ Avatar & Card Frame';
      case 'boost':       return '🚀 Coin Boost';
      case 'battle_pass': return '🌿 Season Pass';
      case 'consumable':  return '☀️ AI Consumable';
      default:            return '🎁 Item';
    }
  }

  function filteredItems() {
    return st.items.filter(it => {
      if (st.tab === 'locker')    return it.owned;
      if (st.tab === 'cosmetics') return it.slot === 'board_theme' || it.slot === 'frame_skin';
      if (st.tab === 'boosts')    return it.slot === 'boost' || it.slot === 'battle_pass' || it.slot === 'consumable';
      return true;
    });
  }

  function renderGrid() {
    const grid = document.getElementById('shop-grid');
    if (!grid) return;

    const list = filteredItems();
    if (list.length === 0) {
      grid.innerHTML = `
        <div style="grid-column:1/-1;text-align:center;padding:30px 14px;">
          <div style="font-size:2.4rem;margin-bottom:8px">🎒</div>
          <p style="font-family:'Baloo 2',sans-serif;font-size:0.88rem;color:var(--text-muted);font-weight:700">
            ${st.tab === 'locker' ? 'Your locker is empty — grab a Board Theme or Frame Skin!' : 'No items in this category.'}
          </p>
        </div>
      `;
      return;
    }

    grid.innerHTML = list.map(it => {
      const isBusy = st.busyKey === it.item_key;
      const usesGems = it.gem_price > 0 && it.coin_price === 0;
      const canAfford = usesGems
        ? st.wallet.gems >= it.gem_price
        : st.wallet.coins >= it.coin_price;
      const priceLabel = usesGems
        ? `💎 ${Number(it.gem_price).toLocaleString()}`
        : `🪙 ${Number(it.coin_price).toLocaleString()}`;

      let actionHTML = '';
      if (it.owned && !it.stackable) {
        if (it.equipped) {
          actionHTML = `
            <button type="button" class="shop-act-btn equipped" ${isBusy ? 'disabled' : ''}
                    onclick="Shop.toggleEquip('${escJs(it.item_key)}', false)">
              ✨ EQUIPPED (Unequip)
            </button>
          `;
        } else {
          actionHTML = `
            <button type="button" class="shop-act-btn equip" ${isBusy ? 'disabled' : ''}
                    onclick="Shop.toggleEquip('${escJs(it.item_key)}', true)">
              🎨 EQUIP
            </button>
          `;
        }
      } else {
        const btnCls = usesGems ? 'buy-gem' : 'buy-coin';
        const buyTxt = it.stackable && it.owned
          ? `BUY MORE (${priceLabel}) · ×${it.quantity}`
          : `BUY · ${priceLabel}`;
        actionHTML = `
          <button type="button" class="shop-act-btn ${btnCls}" ${(!canAfford || isBusy) ? 'disabled' : ''}
                  onclick="Shop.buy('${escJs(it.item_key)}')">
            ${buyTxt}
          </button>
        `;
      }

      return `
        <div class="shop-card${it.equipped ? ' is-equipped' : ''}" data-item-key="${esc(it.item_key)}">
          <div>
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
              <span class="shop-slot-tag">${slotLabel(it.slot)}</span>
              ${it.owned ? `<span style="font-family:'Baloo 2',sans-serif;font-size:0.68rem;font-weight:800;color:var(--green-light)">${it.stackable ? `×${it.quantity} Owned` : '✓ Owned'}</span>` : ''}
            </div>
            <div style="display:flex;align-items:center;gap:11px;margin-bottom:6px">
              <div style="font-size:2.1rem;line-height:1">${esc(it.emoji)}</div>
              <div style="min-width:0">
                <p style="font-family:'Baloo 2',sans-serif;font-size:0.92rem;font-weight:800;color:var(--text-light);line-height:1.2">${esc(it.name)}</p>
                <p style="font-family:'Fredoka',sans-serif;font-size:0.74rem;color:var(--text-muted);margin-top:2px;line-height:1.3">${esc(it.description || '')}</p>
              </div>
            </div>
          </div>
          ${actionHTML}
        </div>
      `;
    }).join('');
  }

  async function buy(itemKey) {
    if (st.busyKey) return;
    st.busyKey = itemKey;
    renderGrid();

    try {
      const res = await fetch(API_URL, {
        method:  'POST',
        headers: authHeaders(),
        body:    JSON.stringify({ action: 'buy', item_key: itemKey }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Purchase failed');

      st.busyKey = null;
      applyPayload(data);
      window.SFX?.play('coins');
      notify('success', data.message || 'Item purchased!');
    } catch (err) {
      st.busyKey = null;
      renderGrid();
      notify('error', `❌ ${err.message}`);
    }
  }

  async function toggleEquip(itemKey, equip) {
    if (st.busyKey) return;
    st.busyKey = itemKey;
    renderGrid();

    try {
      const res = await fetch(API_URL, {
        method:  'POST',
        headers: authHeaders(),
        body:    JSON.stringify({ action: 'equip', item_key: itemKey, equip }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Could not update equipment');

      st.busyKey = null;
      applyPayload(data);
      window.SFX?.play('cardSelect');
      notify(equip ? 'success' : 'info', data.message || 'Updated locker');
    } catch (err) {
      st.busyKey = null;
      renderGrid();
      notify('error', `❌ ${err.message}`);
    }
  }

  function setText(id, txt) {
    const el = document.getElementById(id);
    if (el) el.textContent = txt;
  }

  function notify(type, msg) {
    if (typeof toast === 'function') toast(type, msg);
  }

  function esc(s) {
    return String(s ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function escJs(s) {
    return String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
  }

  return { init, refresh, setTab, buy, toggleEquip };
})();

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', Shop.init);
} else {
  Shop.init();
}
