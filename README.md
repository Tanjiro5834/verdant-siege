# 🌿 Verdant Siege 🧟

**Your lawn. Their brains. Pick a side.**

A Plants vs Zombies inspired strategy game where the zombies can be a real person, and that person can be your friend. For now.

## 🎮 Ways to Play

- ⚔️ **PvP Duel:** turn-based, Plants vs Zombies, 30 seconds per turn
- 🤖 **Solo:** real-time defense against the computer
- 🏆 **Casual or Ranked:** practice quietly or put your ELO on the line

## 🌻 Meet the Garden

| Plant | Sun | Job |
|---|---|---|
| Sunflower | 50 | Pays the bills |
| Wall-nut | 50 | Takes the hits |
| Peashooter | 100 | Old reliable |
| Chomper | 150 | Bites first, asks never |
| Cherry Bomb | 150 | Solves crowds |
| Snow Pea | 175 | Tells zombies to chill |

Zombies spend **🧠 Brains** to send in the horde, from basic walkers to coneheads and bucketheads.

## 🏁 How to Win

- **Plants:** survive and clear every wave
- **Zombies:** break through and destroy the base
- **Everyone:** don't go AFK. Miss 3 turns in a row and you forfeit.

## ✨ Extras

Friends, direct challenges, live-ish chat with emotes, and a garden shop for board themes and avatar frames.

## 🛠️ Under the Soil

PHP 8 · MySQL · JWT · JavaScript (ES6+) · Tailwind CSS · Server-Sent Events

The server validates PvP moves, so editing your Sun in DevTools won't save you.

## 🚀 Plant It Locally

You need XAMPP (PHP 8+) and Composer.

```bash
cd /path/to/xampp/htdocs
git clone https://github.com/Tanjiro5834/verdant-siege.git
cd verdant-siege
composer install
cp backend/.env.example backend/.env
mysql -u root -p < config/db.sql
```

1. Set your DB credentials and `JWT_SECRET` in `backend/.env`.
2. Start Apache and MySQL.
3. Open http://localhost/verdant-siege/frontend/login.html

For leaderboard refreshes, set `event_scheduler=ON` in MySQL.

## 📄 License

MIT

---

Grown with 🌱 (and a few eaten brains) by **Nathaniel Coronacion**
