# Soracles Oracle Prediction Game — V86 (Current)

**Status:** Live in production. Deployed May 15-16, 2026. First on-chain prediction submitted May 16.
**Last updated:** May 17, 2026 (after full debug + UI iteration session)

---

## Web layer

| | |
|---|---|
| Public URL | https://server-tools.grahamsnumberplus1.com/Oracle_Project/oracle-game.html |
| Web folder | `/var/www/html/Oracle_Project/` |
| Ownership | `www-data:www-data` |
| Cache files (namespaced for V86) | `cache-oracle-state-v86.json`, `cache-admin-utxos-v86.json` |

## State / runtime

| | |
|---|---|
| State folder | `/home/russell/Oracle_Project_v86/` |
| State JSON files | `codes/oracle_{predictions,leaderboard,leaderboard_history,registrations,valid_codes,code_usage}.json` |
| Admin wallet keys | `wallets/payment.{skey,vkey,addr}` (chmod 700 wallets dir, 600 skey) |
| Compiled validator | `plutus-binaries/oracle-prediction-v86.plutus` |
| Script address file | `script-address-v86.addr` |
| Empty datum file | `empty-datum.json` |
| Cron wrappers | `cron/oracle-cron-tx{2,3,4}.sh` |
| Logs | `logs/tx{2,3,4}-cron.log` |

## On-chain

| | |
|---|---|
| Validator script address | `addr1w9rm69uacrw8rrlkes0rtz7c6wlshh34hpfn2652tqy6gmchp6reu` |
| Script hash | `47bd179dc0dc718ff6cc1e358bd8d3bf0bde35b853356a8a5809a46f` |
| Admin wallet address | `addr1v9l0d2448cq5dmk3qudn35fd9d48dngvrlacs38wsxgqetgzhuxal` |
| Admin PKH | `7ef6aab53e0146eed1071b38d12d2b6a76cd0c1ffb8844ee81900cad` |
| Initial lock TX | `6cb3c5fd99f42d9766cc205799b37dcf7e03f0b23d1c920bbb232a97d118272a` (20 ADA + empty datum) |
| Cardanoscan | https://cardanoscan.io/transaction/6cb3c5fd99f42d9766cc205799b37dcf7e03f0b23d1c920bbb232a97d118272a |
| Datum schema | `GameDatum { predictions: [], points_ledger: [], admin_pkh: 7ef6aab5... }` |

## Validator source (Aiken)

| | |
|---|---|
| Source dir | `/home/russell/oracle_v86_rebuild/` |
| Source file | `validators/oracle_prediction.ak` |
| Canonical backup | `validators/oracle_prediction.ak.v85-canonical` (V85 original for reference) |
| Aiken version | v1.1.19 |
| Build cmd | `cd /home/russell/oracle_v86_rebuild && aiken build` |
| Output | `plutus.json` (compiled blueprint) |

## Cron schedule (UTC, no DST drift)

Crontab block uses both `CRON_TZ=UTC` (tells cron to interpret schedule fields as UTC) and `TZ=UTC` (sets wrapper process env, so log timestamps print UTC). On Ubuntu's vixie-cron, **only `CRON_TZ=` controls schedule interpretation** — `TZ=` alone does NOT change when cron fires. Both must be present.

| TX | Crontab entry | Fires at (UTC) |
|---|---|---|
| TX2 (award points) | `15 0,6,12,18 * * *` | 0:15, 6:15, 12:15, 18:15 UTC |
| TX3 (payouts) | `25 6 1,4,7,10,13,16,19,22,25,28 * *` | 6:25 UTC on those days |
| TX4 (removals) | `35 6 1,4,7,10,13,16,19,22,25,28 * *` | 6:35 UTC on those days |

Wrappers call `http://localhost/Oracle_Project/oracle-tx{2,3,4}-XXX.php` (V86 PHP at the standard web path).

## Spec changes from V85

### Behaviour

| Setting | V85 | V86 |
|---|---|---|
| Max predictions per access code | 5 | **8** |
| Tier 1 payout (50,000 pts) | 50 ADA | **100 ADA** |
| Tier 2 payout (10,000 pts) | 10 ADA | **20 ADA** |
| Tier 3 payout (1,000 pts) | 3 ADA | **10 ADA** |
| Tier 4 payout (200 pts) | 1.5 ADA | **5 ADA** |
| Points-deducted thresholds | unchanged | unchanged |
| Prediction price precision | 4 decimals (input `step="0.01"`, display `toFixed(4)`) | **6 decimals** (matches oracle) |

### Architectural

| | |
|---|---|
| Cron schedule | Offset to UTC (was server-local BST in V85, comments wrong about "UTC") |
| Cache files | Namespaced `*-v86.json` to avoid collision with V85_bk |
| Admin wallet | New keypair (V85 wallet untouched) |
| Datum admin_pkh | Updated to V86 admin PKH for `signed_by` validator checks |

### UI improvements

| | |
|---|---|
| Tier descriptions | Updated throughout (How To Play modal, scheduled events tooltips) |
| Prediction usage badge | Initial markup updated 5 dots → 8 dots |
| Stuck "Syncing..." message | **Bug fixed** (cleared on next poll when prediction lands in API response) |
| Donation address | V86 admin wallet |
| Wallet balance display | V86 admin wallet |
| Top-left version label | V86 |

## Deploy workflow

If updating V86 PHP/HTML in future:

```bash
# Stage changes in source dir, then:
sudo cp <updated-file>.{php,html} /var/www/html/Oracle_Project/<file>
sudo chown www-data:www-data /var/www/html/Oracle_Project/<file>
sudo chmod 644 /var/www/html/Oracle_Project/<file>
```

If updating the validator (rebuild from `.ak` source):
1. Edit `/home/russell/oracle_v86_rebuild/validators/oracle_prediction.ak`
2. `aiken build` (writes new `plutus.json`)
3. Compare cborHex — if changed, the script hash and address will change too → would create a new contract version (V87)
4. If only changing PHP/HTML and constants are unchanged in validator, no rebuild needed

## Test plan status (May 17, 2026)

1. ✅ Wait for first V86 TX2 cron fire — completed (logs writing, but cron-tz bug exposed and fixed)
2. ✅ Register a test user via `/Oracle_Project/oracle-register.html` — completed (Lion)
3. ✅ Submit a 6-decimal prediction — completed via curl (TX `9594187a...`)
4. 🕐 Wait 24h for maturity — pending natural progression
5. 🕐 Confirm scoring at next TX2 after maturity — pending (expected 18:15 UTC Sun May 17)
6. 🕐 Wait for next TX3 day (May 19) — pending (expected 06:25 UTC Tue May 19)

## Migration backup files

| | |
|---|---|
| V85 wrappers before redirect | `cron/oracle-cron-tx{2,3,4}.sh.pre-v86` (in V85 state dir) |
| Pre-V86 crontab snapshot | `~/crontab-backup-pre-v86-20260516-115124.txt` |
| V86 deployment zips | `~/oracle-v86-source.zip` (v1), `~/oracle-v86-source-v2.zip` (v2 with admin addr/PKH fix) |

## Cron gotcha #1 (May 16, 2026 — first fix)

Initial V86 crontab used only `TZ=UTC` — which sets the environment for spawned processes (so wrapper logs print UTC times) but **does NOT tell cron how to interpret schedule fields**. The 0:15/6:15/12:15/18:15 cron lines initially fired at server-local BST instead of UTC. Fixed by adding `CRON_TZ=UTC` alongside `TZ=UTC`. Backup of pre-fix crontab: `~/crontab-backup-cron-tz-fix-20260516-122247.txt`.

## Cron gotcha #2 (May 16, 2026 — actual root cause)

After cron gotcha #1, the `CRON_TZ=UTC` line was placed mid-crontab (between V85 lines and V86 lines). **Ubuntu vixie-cron only honours environment variable lines that appear above the cron schedule lines they affect, AND it expects them at the top of the file.** When `CRON_TZ=UTC` is placed in the middle of the file (after some cron lines), it may be ignored entirely.

Symptom: V86 TX2 fires at 11:15, 17:15, 23:15 UTC instead of 0:15, 6:15, 12:15, 18:15 UTC. (These are exactly +1h offset, matching BST→UTC drift.)

Fixed by moving `CRON_TZ=UTC` and `TZ=UTC` to the **very top** of the crontab (above all cron lines, including V85's). Side effect: V85 cron lines now also interpret as UTC, but since V85 is in maintenance mode this is fine. Backup: `~/crontab-backup-before-tz-fix-20260517-003122.txt`.

**Rule for future:** Cron environment variables (`CRON_TZ=`, `TZ=`, `MAILTO=`, etc.) ALWAYS go at the top of the crontab, never mixed in among schedule lines.

## V86 deployment gotchas (May 16, 2026)

Multiple subtle issues discovered during first end-to-end prediction submission test on V86:

### 1. Missing redeemer file in datums/

V86's `/home/russell/Oracle_Project_v86/datums/` was empty after creating the skeleton directory. PHP submit-prediction.php expects `tx1-submit-v4-timing.json` to exist there. Symptom: `cardano-cli transaction build` fails with file-not-found, PHP catches this as a generic build error and (worse) the misleading "Another player submitted a prediction at the same time" message gets shown via the race-condition fallback branch. Fixed by copying V85's static redeemer file to V86. The file's first field contains V85's admin PKH but V86's validator doesn't reject it on TX1 — the static template is interchangeable.

### 2. Wallet skey not readable by www-data

V86's wallets dir was `chmod 700 russell:russell` after key generation. PHP runs as www-data which couldn't traverse the directory or read the skey. Symptom: PHP gets past the build step but signing fails with non-zero exit. Fixed using POSIX ACL (matching V85's approach):

```bash
sudo chmod 755 /home/russell/Oracle_Project_v86/wallets
sudo chmod 640 /home/russell/Oracle_Project_v86/wallets/payment.skey
sudo setfacl -m u:www-data:r /home/russell/Oracle_Project_v86/wallets/payment.skey
```

Confirm with `getfacl <skey>` — should show `user:www-data:r--`.

### 3. Admin wallet had only 1 UTxO after lock TX

The lock TX produced a single change UTxO at the admin address. PHP submit-prediction needs **two separate UTxOs** (one for funding, one for Plutus collateral). Symptom: "Insufficient UTxOs in admin wallet" error. Fixed by running a split TX once. Future top-ups create new UTxOs naturally; admin Consolidate button in the dashboard handles the re-balance if needed.

**Note on collateral**: The 20 ADA at the script address is NOT the Plutus collateral — that's the contract's own "vault" balance. The collateral comes from a wallet UTxO and is just held during TX execution, returned on success.

### 4. Hardcoded `5` in many PHP files (not just one)

The original V85→V86 sed sweep updated `$usedCount >= 5` → `$usedCount >= 8` and `5/5` → `8/8` in five files (submit-prediction, manage-codes, tx2-award, tx3-payout, tx4-remove-users). However:

- **`$remainingUses = 5 - ($usedCount + 1);`** at line 457 of submit-prediction.php was missed (different pattern, not `>= 5`)
- **`oracle-validate-code.php`** was completely missed in the bulk sed (separate file with different patterns: `5 - $usedCount` and `Code has been fully used (5/5 entries)`)

Symptom of the validate-code miss: after registering, the page showed "✓ Valid code! 5 predictions remaining" instead of 8.

Lessons learned: when doing bulk substitutions, grep ALL files for the old value first to enumerate every pattern, not just the obvious one.

### 5. PHP error log silent for first run

`ini_set('error_log', '/tmp/oracle-prediction-errors.log')` writes lazily: file isn't created until the first `error_log()` call. If something fails before that or PHP can't open the path, errors vanish. For diagnosing future issues:
- Run a known-failing submission via curl
- If log doesn't appear, `sudo -u www-data touch /tmp/oracle-prediction-errors.log` to pre-create
- Bypass Apache by `sudo -u www-data php oracle-submit-prediction.php` with stdin JSON for direct stack trace

### 6. Browser cache hides updates aggressively

oracle-game.html is cached aggressively by browsers. After ANY deploy, hard-refresh (Ctrl+Shift+R) is required to see changes. Real-world first-time visitors won't see this issue, but during development each iteration needs a hard refresh. Symptom: "I just updated the prediction limit to 8 but the page still says 5 predictions left" — usually fixed by hard refresh, not a code bug.

## V86 web UI changes summary (May 16, 2026)

Across multiple cosmetic iteration rounds, the V86 oracle-game.html grew from a basic V85 clone to a polished UI:

### Layout
- **Single clean header bar**: Charli3 Oracle pill + GNP1 pool pill on left, Wallet + Disclaimers + Log Off on right. Replaced the previous dual-strip layout.
- **"Current Prediction at a Glance"** container with prominent 3px green border + glow wraps the 6 focus cards
- **Top icon bar buttons**: Show Retired, About, How To Play, Schedule, Code, 🏆 Rewards (last; gold gradient prominent)
- **Active TX line** moved inline inside Make Your Prediction section (was previously above the focus card grid)

### Visual cues
- **Your Prediction card**: 4px red border + red glow to draw attention as the focal point
- **All other focus cards**: 2px gold border
- **Progress bars** on Credited In card + Next prediction allowed/Prediction in progress callouts
- **Color stages** on progress bars: green→cyan (0-50%) → orange→yellow (50-80%) → red (80-99%) → **pulsing red flash** (≥99.65% = within ~5min of end)
- Min-width 140px on main menu buttons for visual consistency

### Content
- **🏆 Rewards modal**: 6 accuracy tiers + 4 payout tiers with color-coded cards (matches calculatePotentialPoints scoring)
- **Default prediction placeholder**: `0.269945` (hints at 6-decimal precision)
- **Label**: "ADA/USD Price Prediction (use up to 6 decimals):"
- **Price range hint**: "Between $0.100000 and $10.000000" (was $0.10/$10.00)
- **Syncing banner**: "🔄 Syncing prediction to blockchain — this may take around 2 minutes" (was 30/90 seconds)

### Bug fixes in the JS
- Progress bar math for "Next prediction allowed": now uses `realNextAllowed - lastTime` as total (was hardcoded 24h, but actual cooldown can be up to 30h due to TX2 rounding)
- Timestamp normalization in localStorage progress bars: handles both seconds (server-synced) and milliseconds (Date.now()) formats with `< 4102444800` sanity check
- Stuck "Syncing prediction" message: cleared on next poll when prediction appears in API response

## V86 register page expansion (May 16, 2026)

`oracle-register.html` expanded from 6 categories × 20 names (120 total) to **15 categories × varying counts (640 total)**:

| Category | Count |
|---|---|
| Animals | 50 |
| Authors | 40 |
| Birds | 30 |
| Cities | 50 |
| Composers | 40 |
| Countries | 50 |
| Elements | 40 |
| Famous Persons (scientists/mathematicians) | 50 |
| Gemstones | 40 |
| Mountains | 30 |
| Mythology | 50 |
| Rivers | 30 |
| Space Objects | 50 |
| Star Signs | 50 |
| Trees | 40 |

Curation principles (since names go on-chain permanently):
- ASCII alphanumeric only — no spaces, hyphens, apostrophes, accents
- All deceased people (no living politicians, athletes, celebrities)
- Family-safe; nothing religious, controversial, or culturally sensitive
- No duplicates within categories; cross-category overlap intentional (e.g. Andromeda in both starsigns and space)

## V86 first on-chain prediction (May 16, 2026)

- **User**: Lion (registered Sun May 16 via oracle-register.html)
- **Prediction**: 0.260000 ADA/USD
- **Submitted via**: curl against oracle-submit-prediction.php (browser path failed initially due to gotchas above; curl test bypassed UI to expose the real errors)
- **TX hash**: `9594187a88bfacad1b06bbba1846e9117b4aa0449c0e119a23fa419a1175a09b`
- **Cardanoscan**: https://cardanoscan.io/transaction/9594187a88bfacad1b06bbba1846e9117b4aa0449c0e119a23fa419a1175a09b
- **Status**: active, awaiting scoring
- **Expected maturity**: ~15:14 UTC Sun May 17, scored at next TX2 (18:15 UTC Sun May 17)
- **Expected payout cycle**: 06:25 UTC Tue May 19 (first V86 TX3 day)

## Pending natural verification (no action needed)

These play out automatically:

| When (UTC) | Event | Verification |
|---|---|---|
| 00:15 Sun May 17 | First post-tz-fix V86 TX2 fires | `tail logs/tx2-cron.log` shows 00:15 timestamp (not 23:15 or 01:15) |
| ~15:14 Sun May 17 | Lion's prediction matures | (no log) |
| 18:15 Sun May 17 | TX2 scores Lion's prediction | Log: "success" with points awarded |
| 06:25 Tue May 19 | First V86 TX3 | Log: ADA payout sent to Lion's address |
| 06:35 Tue May 19 | First V86 TX4 | Log: removal sweep (likely no one to remove yet) |
