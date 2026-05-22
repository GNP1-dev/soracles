# Soracles V86 — Project Manual & Handover Note

**Version:** V86 (deployed mainnet, May 2026)  
**Purpose:** Cardano oracle-based price prediction game; free educational demonstration of Plutus smart contracts and Charli3 oracle integration  
**Operator:** GNP1 Stake Pool (Russell Wallace)  
**Last updated:** May 2026

---

## 1. Project Overview

Soracles is a free, on-chain prediction game where users guess the future price of ADA. Predictions are scored against the Charli3 oracle price 24 hours later. Closest predictions receive points based on accuracy tier. Points accumulate and can be cashed out for ADA via tiered payouts.

**Live URLs:**
- Play: https://server-tools.grahamsnumberplus1.com/Oracle_Project/oracle-game.html
- Registration: https://server-tools.grahamsnumberplus1.com/Oracle_Project/oracle-register.html
- Admin (operator only): https://server-tools.grahamsnumberplus1.com/Oracle_Project/oracle-admin.php

**Key design properties:**
- No wallet connection required (address entered as plain text)
- No payment, deposit, or consideration required to enter
- Fully on-chain: predictions, datum updates, payouts all recorded on Cardano mainnet
- Capacity: 16 active users (smart contract datum size constraint)
- Oracle source: Charli3 ADA/USD feed (public, on-chain)

---

## 2. Architecture

### Frontend
- Static HTML/CSS/JS served by Apache on gnp1 server
- Files: `oracle-game.html`, `oracle-register.html`, plus various `.php` API endpoints
- Polls leaderboard JSON every few seconds for live updates
- No build pipeline; edit HTML directly

### Backend (PHP API)
| Endpoint | Purpose |
|---|---|
| `oracle-register-user.php` | New user registration + disclaimer acceptance |
| `oracle-submit-prediction.php` | Accepts a prediction, writes to JSON + datum |
| `oracle-tx2-award.php` | Scores mature predictions against Charli3, awards points (cron) |
| `oracle-tx3-payout.php` | Pays out ADA to users at payout tier thresholds (cron) |
| `oracle-tx4-remove-users.php` | Removes inactive users from active datum (cron) |
| `oracle-leaderboard.php` | Returns current leaderboard JSON |
| `oracle-admin.php` | Operator dashboard with logs and manual TX buttons |

### Smart Contract (on-chain)
- Language: **Aiken** (compiles to Plutus V3)
- Script address: `addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu`
- Script hash: `47bd179dc0dc718ff6cc1e358bd8d3bf0bde35b853356a8a5809a46f`
- Holds a static 20 ADA vault carrying the active state datum
- Validates TX2 (award), TX3 (payout), TX4 (removal) redeemers

### Datum structure
```
constructor 0 [
    [list of active predictions],
    [list of point ledger entries (PKH, username, points)],
    admin PKH
]
```

### Wallets
| Wallet | Address | Purpose |
|---|---|---|
| Admin | `addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal` | Pays fees + payout ADA |
| Script vault | (script address above) | Holds 20 ADA + state datum |
| Player wallets | User-provided at registration | Receive payouts |

### Oracle integration
- Reads Charli3 ADA/USD feed from their public reference UTxO
- Price is in micro-cents (e.g. 0.248800 USD → integer 248800)
- TX2 scoring uses the latest Charli3 datum at scoring time
- No paid agreement required — uses public on-chain feed only

---

## 3. Game Mechanics

### Scoring (TX2 cron, every 6h at 00:15/06:15/12:15/18:15 UTC)
TX2 runs through all predictions ≥24h old, compares against current Charli3 price, awards points by accuracy tier:

| Accuracy tier | Threshold (Δ vs oracle) | Points awarded |
|---|---|---|
| Exact | 0 micro-cents | 50,000 |
| Excellent | ≤ 200 (≈$0.0002) | 10,000 |
| Great | ≤ 1,000 (≈$0.001) | 1,000 |
| Good | ≤ 10,000 (≈$0.01) | 100 |
| Okay | ≤ 100,000 (≈$0.10) | 50 |
| Miss | > 100,000 | 0 |

### Payouts (TX3 cron, day 1/4/7/.../28 at 06:25 UTC)
TX3 cashes out users whose banked points reach a tier threshold:

| Payout tier | Banked points ≥ | ADA paid |
|---|---|---|
| Tier 1 | 50,000 | 100 ADA |
| Tier 2 | 10,000 | 20 ADA |
| Tier 3 | 1,000 | 10 ADA |
| Tier 4 | 200 | 5 ADA |

After payout, the user's spendable `points` is reset to whatever remains after the tier threshold is deducted. The `total_points_earned` field (lifetime cumulative) is preserved.

### User removal (TX4 cron, day 2/5/8/.../29 at 06:35 UTC)
TX4 removes users from the active datum (freeing slots) if:
- Their access code is exhausted (8/8 predictions used) AND
- Their banked points are < 200 (cannot earn another payout)

Removed users' history (final points, total earned, ADA earned) is archived to `oracle_leaderboard_history.json`.

### User lifecycle
1. Register via `oracle-register.html` — username, ADA address, access code, disclaimer acceptance
2. Receive 8 predictions per access code
3. Submit prediction (USD price to 6 decimals)
4. Wait 24h for maturity; next TX2 fires and scores it
5. Banked points accumulate across multiple predictions
6. Reach a payout threshold → next TX3 fires and pays ADA
7. After all 8 predictions used + below threshold → TX4 removes from active list

---

## 4. Server Infrastructure (gnp1)

### Paths
| Path | Purpose |
|---|---|
| `/var/www/html/Oracle_Project/` | Web root (HTML + PHP) |
| `/home/russell/Oracle_Project_v86/` | Source code, state, logs, keys |
| `/home/russell/Oracle_Project_v86/codes/` | State JSONs (leaderboard, predictions, codes) |
| `/home/russell/Oracle_Project_v86/logs/` | Cron log files (tx2/3/4-cron.log) |
| `/home/russell/Oracle_Project_v86/plutus-binaries/` | Compiled Plutus scripts |

### State JSONs
- `oracle_leaderboard.json` — user points, ADA earned, total_points_earned (lifetime)
- `oracle_leaderboard_history.json` — archived removed users
- `oracle_predictions.json` — active prediction queue
- `oracle_registrations.json` — registered users + disclaimer acceptance
- `oracle_valid_codes.json` — list of valid access codes
- `oracle_code_usage.json` — usage counter per code

### Cron schedule
| Cron | Schedule (UTC) | Wrapper |
|---|---|---|
| TX2 (score) | `15 0,6,12,18 * * *` | oracle-cron-tx2.sh |
| TX3 (payout) | `25 6 1,4,7,10,13,16,19,22,25,28 * *` | oracle-cron-tx3.sh |
| TX4 (remove) | `35 6 2,5,8,11,14,17,20,23,26,29 * *` | oracle-cron-tx4.sh |

System timezone MUST be UTC (`timedatectl set-timezone UTC`). Cron interprets schedules against system TZ, not user crontab CRON_TZ.

### Permissions
- Web files: `www-data:www-data 644`
- State JSONs: `www-data:www-data` (PHP writes to these)
- Cron logs: `russell:www-data 664` (shared write between wrapper-as-russell and PHP-as-www-data)
- Logs directory: `russell:www-data 775`

### Wallet keys
- Admin payment key: `/home/russell/Oracle_Project_v86/admin/payment.skey`
- Permissions: `russell:russell 600`
- Used by PHP via `cardano-cli` shelled out as user russell

---

## 5. Tooling & Dependencies

- **cardano-node** 10.5+ (or 10.7 when production-ready)
- **cardano-cli** with conway support
- **Plutus binaries**: Aiken-compiled .plutus files
- **PHP 8.x** with json, curl extensions
- **Apache 2.4** with PHP-FPM
- **PostgreSQL** (used by gnp1 server but NOT by Soracles directly)
- **Charli3 oracle UTxO** (read-only, no setup needed)

---

## 6. Disaster Recovery

### What's backed up
- Backup directories generated on each major change (`*.bk-YYYYMMDDTHHMMSSZ`)
- Manual backups before any PHP/HTML deploy

### What's NOT backed up (FLAG: future task)
- Wallet keys (kept on gnp1 only)
- State JSONs (kept on gnp1 only)
- No off-server backup regime yet

### Recovery scenarios
- **Bug in PHP:** revert from `.bk-` file in same directory
- **Bad JSON state:** restore from `oracle_leaderboard.json.bk-*`
- **Lost admin keys:** would be a project-ending event; secure them offsite
- **Cardano node fails:** uses local relay/BP; recover from peer node sync

---

## 7. Known Quirks & Footguns

1. **Float precision (FIXED May 2026):** PHP `intval($f * 1000000)` truncates IEEE-754 floats — fix uses `(int) round(...)`. JS also sends `prediction_micro` integer alongside the float.
2. **Cron timezone (FIXED May 2026):** vixie-cron evaluates schedule against system TZ regardless of `CRON_TZ` in user crontab. System must be UTC.
3. **Submit button vs hourglass (FIXED May 2026):** Both must use same `realNextAllowed` calculation (24h + next TX2 fire slot).
4. **Off-chain bookkeeping (FIXED May 2026):** `total_points_earned` field must be set by TX2 to preserve lifetime stats after TX3 zeroes spendable points.
5. **Datum size constraint:** Max 16 active users. Adding a 17th will fail TX2/TX3.
6. **Oracle staleness:** Charli3 updates ~every 6 hours. Predictions scored against potentially-6h-old price.

---

## 8. Operating Procedure (Day-to-Day)

### Daily checks
```
# Verify crons fired correctly
tail -20 /home/russell/Oracle_Project_v86/logs/tx2-cron.log
tail -20 /home/russell/Oracle_Project_v86/logs/tx3-cron.log
tail -20 /home/russell/Oracle_Project_v86/logs/tx4-cron.log

# Verify admin wallet balance
cardano-cli query utxo --address addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal --mainnet --output-json | jq '[.[].value.lovelace] | add / 1000000'

# Verify leaderboard health
cat /home/russell/Oracle_Project_v86/codes/oracle_leaderboard.json | python3 -m json.tool
```

### Adding new access codes
Edit `oracle_valid_codes.json` to add new codes. Distribute via DM only to verified Cardano accounts.

### Force-firing a TX (operator only)
Use admin dashboard buttons OR direct curl:
```
curl -s -X POST http://localhost/Oracle_Project/oracle-tx3-payout.php
```

---

## 9. cardano.org Submission

The cardano.org registry at https://cardano.org/apps is the official ecosystem directory. Listings added via PR to `cardano-foundation/cardano-org` GitHub repo.

**Submission entry for `src/data/apps.js` (append before the closing `]`):**

```javascript
  {
    title: "Soracles",
    description: "Free on-chain ADA price prediction game powered by Charli3 oracle data. Players earn points based on prediction accuracy across 5 graded tiers, with ADA payouts up to 100 per prediction at tier thresholds. No wallet connection required. Smart contract written in Aiken on Cardano. Run by GNP1 stake pool with proceeds supporting mental health charities.",
    url: "https://server-tools.grahamsnumberplus1.com/Oracle_Project/oracle-game.html",
    twitter: "https://x.com/GrahamsNoPlus1",
    github: "",
    discord: "",
    telegram: "",
    youtube: "",
    image: "soracles.png",
    tags: ["games", "educational"],
  },
```

**To submit:**
1. Fork `https://github.com/cardano-foundation/cardano-org`
2. Create branch: `add-soracles`
3. Edit `src/data/apps.js`, add the entry above (alphabetical order)
4. Add a 256×256 PNG logo to `static/img/apps/` named `soracles.png`
5. Open PR titled "Add Soracles - ADA price prediction game"
6. PR requires 3 approvals from cardano-org maintainers (same as Quiz V1000 took)

**Optional logo for submission:** the existing poster `soracles-poster.png` could be cropped/repurposed, or commission a simple icon.

---

## 10. Marketing Assets (current)

- **Poster:** `soracles-poster.png` (1080×1080, black + gold) — for X launch
- **X handle:** @GrahamsNoPlus1
- **Hashtags:** #Cardano #ADA #CardanoCommunity
- **Launch tagline:** "Predict ADA's price. Earn up to 100 ADA per prediction."

---

## 11. Outstanding TODOs (post-launch)

1. **Off-server backup regime** for state JSONs + wallet keys (flagged repeatedly, deferred)
2. **DRep-based eligibility filter** as a future quiz-farmer deterrent — only DReps can register
3. **cardano.org submission** (per Section 9)
4. **Optional logo asset** for cardano.org listing
5. **Already on Plutus V3** (Conway-era validators - no migration needed)
6. **Capacity increase exploration** — datum compression to fit 20+ users
7. **Mobile-only animations** — hourglass may animate at lower framerate on slow phones; profile if complaints arise

---

## 12. Quick Reference Card

| Item | Value |
|---|---|
| Game URL | server-tools.grahamsnumberplus1.com/Oracle_Project/oracle-game.html |
| Admin wallet | addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal |
| Script address | addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu |
| Script hash | 47bd179dc0dc718ff6cc1e358bd8d3bf0bde35b853356a8a5809a46f |
| Capacity | 16 active users |
| Payout range | 5 / 10 / 20 / 100 ADA |
| Cron timezone | UTC (system) |
| Disclaimer version | v1.0 |
| Operator | GNP1 Stake Pool (pool1fv9f8phzn7hp623ypw6ctf73a98hd7nrh8wm7glpcuhf64856g2) |
| Twitter | @GrahamsNoPlus1 |

---

## 13. Change Log

| Date | Change |
|---|---|
| 2026-05-18 | V86 functional bookkeeping fix (`total_points_earned`), float-precision fix, observer mode polished, disclaimer v1.0, admin dashboard logging |
| 2026-05-17 | Hourglass cosmetic overhaul, layout restructured |
| 2026-05-15 | V86 deployed, replacing V85 |
| 2026-05-15 | V85 retired (V86 successor) |
| (earlier) | V85, V84, V83 iterations developed |

---

*Handover note ends. Keep this document next to wallet keys; update on each significant change.*
