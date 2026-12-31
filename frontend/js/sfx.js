/**
 * Verdant Siege — Web Audio PvZ-Style Sound & Music Engine
 * ─────────────────────────────────────────────────────────────
 * Zero external audio files required: synthesizes tactile PopCap/PvZ-inspired
 * sound effects and a quirky plucked garden/siege ambient loop via Web Audio API.
 *
 * Persists preferences locally (localStorage 'vs_audio_settings') and syncs
 * sound_enabled / music_enabled / effects_enabled with backend/api/Settings.php.
 */

'use strict';

const SFX = (() => {
  const STORAGE_KEY  = 'vs_audio_settings';
  const SETTINGS_API = '../backend/api/Settings.php';

  let prefs = {
    soundEnabled:   true,
    musicEnabled:   true,
    effectsEnabled: true,
    musicVolume:    0.35,   // 0..1
    sfxVolume:      0.80,   // 0..1
  };

  let ac           = null;
  let unlocked     = false;
  let musicTimer   = null;
  let musicStep    = 0;
  let musicTheme   = 'lobby';   // 'lobby' | 'battle'
  let saveDebounce = null;

  // ─────────────────────────────────────────────────────────────
  // LOAD / SAVE PREFERENCES
  // ─────────────────────────────────────────────────────────────
  function loadLocalPrefs() {
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (raw) {
        const parsed = JSON.parse(raw);
        if (typeof parsed === 'object' && parsed) {
          prefs = { ...prefs, ...parsed };
        }
      }
    } catch (_) {}
  }

  function persistLocalPrefs() {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(prefs));
    } catch (_) {}
    syncMuteButtons();
  }

  async function pullServerSettings() {
    const token = sessionStorage.getItem('auth_token');
    if (!token) return;
    try {
      const res  = await fetch(`${SETTINGS_API}?action=get`, {
        headers: { 'Authorization': `Bearer ${token}` },
      });
      if (!res.ok) return;
      const data = await res.json();
      if (!data.success || !data.settings) return;

      prefs.soundEnabled   = Boolean(data.settings.sound_enabled);
      prefs.musicEnabled   = Boolean(data.settings.music_enabled);
      prefs.effectsEnabled = Boolean(data.settings.effects_enabled);
      persistLocalPrefs();
      syncSettingsModalControls();
      refreshMusicLoop();
    } catch (_) {}
  }

  function pushServerSettings() {
    clearTimeout(saveDebounce);
    saveDebounce = setTimeout(async () => {
      const token = sessionStorage.getItem('auth_token');
      if (!token) return;
      try {
        await fetch(SETTINGS_API, {
          method:  'POST',
          headers: {
            'Content-Type':  'application/json',
            'Authorization': `Bearer ${token}`,
          },
          body: JSON.stringify({
            action:          'save',
            sound_enabled:   prefs.soundEnabled,
            music_enabled:   prefs.musicEnabled,
            effects_enabled: prefs.effectsEnabled,
          }),
        });
      } catch (_) {}
    }, 320);
  }

  // ─────────────────────────────────────────────────────────────
  // WEB AUDIO CONTEXT & AUTOPLAY UNLOCK
  // ─────────────────────────────────────────────────────────────
  function ensureContext() {
    if (!ac) {
      const Ctx = window.AudioContext || window.webkitAudioContext;
      if (!Ctx) return null;
      ac = new Ctx();
    }
    if (ac.state === 'suspended') {
      ac.resume().catch(() => {});
    }
    return ac;
  }

  function unlockOnGesture() {
    if (unlocked) return;
    const ctx = ensureContext();
    if (!ctx) return;
    unlocked = true;
    refreshMusicLoop();
  }

  function canPlaySfx() {
    return prefs.soundEnabled && prefs.effectsEnabled && prefs.sfxVolume > 0.01;
  }

  function canPlayMusic() {
    return unlocked && prefs.soundEnabled && prefs.musicEnabled && prefs.musicVolume > 0.01;
  }

  function sfxGain() {
    return Math.max(0.001, Math.min(1, prefs.sfxVolume));
  }

  // ─────────────────────────────────────────────────────────────
  // SYNTHESIS PRIMITIVES
  // ─────────────────────────────────────────────────────────────
  function tone({
    type = 'sine',
    freq = 440,
    endFreq = null,
    midFreq = null,
    start = 0,
    dur = 0.12,
    vol = 0.25,
    attack = 0.008,
    filterFreq = null,
  }) {
    if (!canPlaySfx()) return;
    const ctx = ensureContext();
    if (!ctx) return;

    const t0  = ctx.currentTime + start;
    const osc = ctx.createOscillator();
    const g   = ctx.createGain();

    osc.type = type;
    osc.frequency.setValueAtTime(Math.max(20, freq), t0);
    if (midFreq !== null) {
      osc.frequency.exponentialRampToValueAtTime(Math.max(20, midFreq), t0 + dur * 0.42);
    }
    if (endFreq !== null) {
      osc.frequency.exponentialRampToValueAtTime(Math.max(20, endFreq), t0 + dur);
    }

    const peak = Math.max(0.0002, vol * sfxGain());
    g.gain.setValueAtTime(0.0001, t0);
    g.gain.linearRampToValueAtTime(peak, t0 + Math.min(attack, dur * 0.45));
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);

    if (filterFreq) {
      const biq = ctx.createBiquadFilter();
      biq.type = 'lowpass';
      biq.frequency.setValueAtTime(filterFreq, t0);
      osc.connect(biq);
      biq.connect(g);
    } else {
      osc.connect(g);
    }

    g.connect(ctx.destination);
    osc.start(t0);
    osc.stop(t0 + dur + 0.02);
  }

  function noiseBurst({
    start = 0,
    dur = 0.1,
    vol = 0.2,
    filterType = 'bandpass',
    filterFreq = 900,
    q = 1.2,
  }) {
    if (!canPlaySfx()) return;
    const ctx = ensureContext();
    if (!ctx) return;

    const t0     = ctx.currentTime + start;
    const frames = Math.max(1, Math.floor(ctx.sampleRate * dur));
    const buf    = ctx.createBuffer(1, frames, ctx.sampleRate);
    const data   = buf.getChannelData(0);
    for (let i = 0; i < frames; i++) {
      data[i] = (Math.random() * 2 - 1) * (1 - i / frames);
    }

    const src = ctx.createBufferSource();
    src.buffer = buf;

    const flt = ctx.createBiquadFilter();
    flt.type = filterType;
    flt.frequency.setValueAtTime(filterFreq, t0);
    flt.Q.setValueAtTime(q, t0);

    const g = ctx.createGain();
    const peak = Math.max(0.0002, vol * sfxGain());
    g.gain.setValueAtTime(peak, t0);
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);

    src.connect(flt);
    flt.connect(g);
    g.connect(ctx.destination);
    src.start(t0);
    src.stop(t0 + dur + 0.02);
  }

  // ─────────────────────────────────────────────────────────────
  // SOUND EFFECTS CATALOG
  // ─────────────────────────────────────────────────────────────
  const effects = {
    click() {
      tone({ type: 'triangle', freq: 520, endFreq: 740, dur: 0.055, vol: 0.16 });
    },

    cardSelect() {
      tone({ type: 'triangle', freq: 440, endFreq: 660, dur: 0.07, vol: 0.20 });
      tone({ type: 'sine',     freq: 880, start: 0.03, dur: 0.06, vol: 0.11 });
    },

    invalid() {
      tone({ type: 'sawtooth', freq: 190, endFreq: 135, dur: 0.13, vol: 0.18, filterFreq: 650 });
      tone({ type: 'sawtooth', freq: 155, endFreq: 110, start: 0.09, dur: 0.14, vol: 0.18, filterFreq: 600 });
    },

    placePlant() {
      // Soil thud + leafy rustle + sprout ping
      tone({ type: 'sine', freq: 155, endFreq: 68, dur: 0.11, vol: 0.28 });
      noiseBurst({ dur: 0.08, vol: 0.14, filterType: 'bandpass', filterFreq: 1400, q: 1.4 });
      tone({ type: 'triangle', freq: 587, endFreq: 784, start: 0.045, dur: 0.11, vol: 0.18 });
    },

    placeZombie() {
      // Low graveyard thump + spooky minor groan
      tone({ type: 'sine', freq: 120, endFreq: 52, dur: 0.15, vol: 0.30 });
      tone({ type: 'sawtooth', freq: 175, midFreq: 145, endFreq: 108, start: 0.02, dur: 0.24, vol: 0.17, filterFreq: 520 });
    },

    shovel() {
      // Metallic spade dig + dirt pop
      noiseBurst({ dur: 0.09, vol: 0.22, filterType: 'highpass', filterFreq: 1700, q: 1.8 });
      tone({ type: 'triangle', freq: 340, endFreq: 180, start: 0.04, dur: 0.1, vol: 0.22 });
    },

    shootPea() {
      // Classic PopCap hollow cheek-pop
      tone({ type: 'sine', freq: 380, midFreq: 760, endFreq: 290, dur: 0.085, vol: 0.22 });
    },

    shootSnow() {
      // Pea pop + crystalline frost chime
      effects.shootPea();
      tone({ type: 'triangle', freq: 1318, endFreq: 1760, start: 0.02, dur: 0.12, vol: 0.12 });
    },

    hit() {
      // Organic splat/thwack
      noiseBurst({ dur: 0.075, vol: 0.22, filterType: 'lowpass', filterFreq: 950, q: 1.0 });
      tone({ type: 'triangle', freq: 210, endFreq: 82, dur: 0.085, vol: 0.22 });
    },

    zombieBite() {
      noiseBurst({ dur: 0.09, vol: 0.24, filterType: 'bandpass', filterFreq: 750, q: 1.3 });
      tone({ type: 'sawtooth', freq: 165, endFreq: 92, dur: 0.10, vol: 0.18, filterFreq: 680 });
    },

    explode() {
      // Cherry Bomb: sub-bass drop + warm blast
      tone({ type: 'sine', freq: 115, endFreq: 28, dur: 0.42, vol: 0.42 });
      tone({ type: 'sawtooth', freq: 90, endFreq: 32, dur: 0.34, vol: 0.25, filterFreq: 320 });
      noiseBurst({ dur: 0.38, vol: 0.36, filterType: 'lowpass', filterFreq: 620, q: 0.8 });
    },

    sun() {
      // Sunny harp/marimba sparkle
      [523.25, 659.25, 783.99, 1046.5].forEach((f, i) => {
        tone({ type: 'sine', freq: f, start: i * 0.045, dur: 0.16, vol: 0.16 });
      });
    },

    coins() {
      // Crisp shop coin clink
      tone({ type: 'sine', freq: 987.77, dur: 0.09, vol: 0.22 });
      tone({ type: 'sine', freq: 1318.51, start: 0.065, dur: 0.22, vol: 0.24 });
    },

    baseHit() {
      noiseBurst({ dur: 0.18, vol: 0.28, filterType: 'lowpass', filterFreq: 550 });
      tone({ type: 'sawtooth', freq: 130.81, endFreq: 87.31, dur: 0.26, vol: 0.26, filterFreq: 540 });
    },

    turnYour() {
      tone({ type: 'triangle', freq: 392.00, dur: 0.11, vol: 0.20 });
      tone({ type: 'triangle', freq: 587.33, start: 0.09, dur: 0.18, vol: 0.23 });
    },

    turnTick() {
      tone({ type: 'triangle', freq: 820, endFreq: 640, dur: 0.038, vol: 0.13 });
    },

    chat() {
      tone({ type: 'sine', freq: 660, endFreq: 880, dur: 0.075, vol: 0.15 });
    },

    matchFound() {
      // Battle horn call (D4 - F#4 - A4 - D5)
      [293.66, 369.99, 440.00, 587.33].forEach((f, i) => {
        tone({
          type: 'sawtooth',
          freq: f,
          start: i * 0.09,
          dur: i === 3 ? 0.34 : 0.13,
          vol: 0.20,
          filterFreq: 1350,
        });
      });
    },

    wave() {
      // Spooky PvZ wave-approaching minor chord swell (D3 + F3 + A3)
      [146.83, 174.61, 220.00].forEach((f) => {
        tone({
          type: 'sawtooth',
          freq: f * 0.98,
          midFreq: f * 1.02,
          endFreq: f,
          dur: 0.65,
          vol: 0.14,
          attack: 0.18,
          filterFreq: 780,
        });
      });
      tone({ type: 'triangle', freq: 293.66, start: 0.22, dur: 0.45, vol: 0.16 });
    },

    victory() {
      // Joyful garden victory fanfare
      const notes = [
        [523.25, 0.00, 0.13],
        [659.25, 0.12, 0.13],
        [783.99, 0.24, 0.13],
        [1046.5, 0.37, 0.42],
      ];
      notes.forEach(([f, st, d]) => {
        tone({ type: 'triangle', freq: f, start: st, dur: d, vol: 0.24 });
        tone({ type: 'sine',     freq: f * 0.5, start: st, dur: d, vol: 0.14 });
      });
    },

    defeat() {
      // Classic descending wah-wah loss cadence
      const notes = [
        [293.66, 0.00, 0.22],
        [277.18, 0.23, 0.22],
        [261.63, 0.46, 0.22],
        [246.94, 0.70, 0.52],
      ];
      notes.forEach(([f, st, d]) => {
        tone({ type: 'sawtooth', freq: f, endFreq: f * 0.96, start: st, dur: d, vol: 0.20, filterFreq: 720 });
      });
    },
  };

  function play(name) {
    unlockOnGesture();
    const fn = effects[name];
    if (fn) fn();
  }

  // ─────────────────────────────────────────────────────────────
  // PROCEDURAL QUIRKY GARDEN PIZZICATO / MARIMBA AMBIENT MUSIC
  // ─────────────────────────────────────────────────────────────
  // Original D-minor quirky garden waltz-march ostinato (PvZ vibe, light & subtle)
  const LOBBY_PATTERN  = [293.66, 0, 349.23, 440.00, 0, 349.23, 329.63, 0, 261.63, 329.63, 0, 293.66, 220.00, 0, 261.63, 0];
  const BATTLE_PATTERN = [146.83, 293.66, 0, 349.23, 220.00, 440.00, 0, 392.00, 174.61, 349.23, 0, 329.63, 164.81, 277.18, 0, 293.66];

  function playMusicNote(freq, durSec) {
    if (!canPlayMusic() || !ac || ac.state !== 'running') return;
    const t0  = ac.currentTime;
    const osc = ac.createOscillator();
    const flt = ac.createBiquadFilter();
    const g   = ac.createGain();

    osc.type = musicTheme === 'battle' ? 'triangle' : 'sine';
    osc.frequency.setValueAtTime(freq, t0);

    flt.type = 'lowpass';
    flt.frequency.setValueAtTime(1100, t0);

    const peak = Math.max(0.0002, prefs.musicVolume * 0.11);
    g.gain.setValueAtTime(0.0001, t0);
    g.gain.linearRampToValueAtTime(peak, t0 + 0.015);
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + durSec);

    osc.connect(flt);
    flt.connect(g);
    g.connect(ac.destination);
    osc.start(t0);
    osc.stop(t0 + durSec + 0.02);
  }

  function refreshMusicLoop() {
    if (musicTimer) {
      clearInterval(musicTimer);
      musicTimer = null;
    }
    if (!canPlayMusic()) return;

    const stepMs = musicTheme === 'battle' ? 280 : 340;
    musicTimer = setInterval(() => {
      if (!canPlayMusic()) return;
      const seq  = musicTheme === 'battle' ? BATTLE_PATTERN : LOBBY_PATTERN;
      const note = seq[musicStep % seq.length];
      musicStep++;
      if (note > 0) playMusicNote(note, musicTheme === 'battle' ? 0.22 : 0.26);
    }, stepMs);
  }

  function setMusicTheme(theme) {
    musicTheme = theme === 'battle' ? 'battle' : 'lobby';
    refreshMusicLoop();
  }

  // ─────────────────────────────────────────────────────────────
  // SETTINGS UI BINDINGS (Lobby Settings Modal + Battle HUD Mute)
  // ─────────────────────────────────────────────────────────────
  function toggleMute() {
    unlockOnGesture();
    prefs.soundEnabled = !prefs.soundEnabled;
    persistLocalPrefs();
    syncSettingsModalControls();
    refreshMusicLoop();
    pushServerSettings();
    if (prefs.soundEnabled) play('click');
    return prefs.soundEnabled;
  }

  function updateSetting(key, value, { preview = false } = {}) {
    unlockOnGesture();
    if (key in prefs) {
      prefs[key] = value;
      persistLocalPrefs();
      syncSettingsModalControls();
      refreshMusicLoop();
      pushServerSettings();
      if (preview && canPlaySfx()) play('sun');
    }
  }

  function syncMuteButtons() {
    const muted = !prefs.soundEnabled || (!prefs.effectsEnabled && !prefs.musicEnabled);
    document.querySelectorAll('[data-sfx-mute-btn]').forEach(btn => {
      btn.textContent = muted ? '🔇' : '🔊';
      btn.title       = muted ? 'Sound Muted (Click to unmute)' : 'Sound On (Click to mute)';
      btn.classList.toggle('is-muted', muted);
    });
  }

  function syncSettingsModalControls() {
    const masterCb = document.getElementById('set-sound-enabled');
    const musicCb  = document.getElementById('set-music-enabled');
    const sfxCb    = document.getElementById('set-effects-enabled');
    const musicRng = document.getElementById('set-music-vol');
    const sfxRng   = document.getElementById('set-sfx-vol');
    const musicPct = document.getElementById('set-music-pct');
    const sfxPct   = document.getElementById('set-sfx-pct');

    if (masterCb) masterCb.checked = prefs.soundEnabled;
    if (musicCb)  musicCb.checked  = prefs.musicEnabled;
    if (sfxCb)    sfxCb.checked    = prefs.effectsEnabled;

    const mVal = Math.round(prefs.musicVolume * 100);
    const sVal = Math.round(prefs.sfxVolume * 100);
    if (musicRng) musicRng.value = mVal;
    if (sfxRng)   sfxRng.value   = sVal;
    if (musicPct) musicPct.textContent = `${mVal}%`;
    if (sfxPct)   sfxPct.textContent   = `${sVal}%`;
  }

  // ─────────────────────────────────────────────────────────────
  // BOOT
  // ─────────────────────────────────────────────────────────────
  function init() {
    loadLocalPrefs();
    musicTheme = window.location.pathname.includes('board.html') ? 'battle' : 'lobby';

    const unlockEvents = ['pointerdown', 'keydown'];
    const onFirstGesture = () => {
      unlockOnGesture();
      unlockEvents.forEach(ev => window.removeEventListener(ev, onFirstGesture, true));
    };
    unlockEvents.forEach(ev => window.addEventListener(ev, onFirstGesture, true));

    syncMuteButtons();
    syncSettingsModalControls();
    pullServerSettings();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  return {
    play,
    toggleMute,
    updateSetting,
    setMusicTheme,
    syncMuteButtons,
    syncSettingsModalControls,
    getPrefs: () => ({ ...prefs }),
  };
})();
