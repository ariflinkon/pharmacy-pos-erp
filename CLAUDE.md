# Pharmacy management system

A cloud app for pharmacies in Bangladesh: counter, expiry, buying, registers, accounts, branches. Laravel 13 on PHP 8.3 and MariaDB on
Hostinger shared hosting (no Node, no worker, one cron line a minute), with a React + TypeScript interface that is also the phone app.

**Read first:** `docs/SPEC.md` (the whole assignment, F001 to F120), `docs/PROGRESS.md` (what exists, what comes next), `docs/DECISIONS.md` (why it is so),
`docs/OPEN-ITEMS.md` (what a person has to confirm). Update PROGRESS, DECISIONS and OPEN-ITEMS in the same commit as the work.

## Commands

| What | How |
|---|---|
| First time | `composer setup`, then the two keys it prints go into `.env` |
| Server | `composer dev` (http://localhost:8010) |
| Demo shops (local only) | `php artisan migrate:fresh && php artisan pharmacy:demo` (`--days=12` for a quick one); PIN of everybody 258036 |
| Server tests | `vendor/bin/phpunit` (MariaDB, database `pharmacy_test`; the backup test also `pharmacy_restore`) |
| One test | `vendor/bin/phpunit --filter test_11` |
| Interface | in `ui/`: `npm ci`, `npm run dev`, `npm test`, `npm run build` (writes `public/build`, which is committed) |
| Browser tests | server + demo running, then `node --test e2e/counter.test.mjs e2e/contrast.test.mjs` |
| Speed | `e2e/speed/` (a copy of the demo database whose name ends in `_big`) |
| Phone app | `mobile/README.md` |

## Where things are

- `app/Domain` rules without database or clock (`Calc`, `Safety`). `ui/src/domain` holds the same rules in TypeScript. Both are tested with `shared/cases/*.json`: change a rule in both, and the example first.
- `app/Services` the work itself, one class per subject. `app/Http/Api` only reads the request and calls a service. `routes/api.php` names the right each address needs.
- `app/Support/Shop.php` the only door to the tables of a shop. `Roles.php` who may do what. `Vault.php` encryption of patient data. `Fail.php` an error a person can act on, in Bangla and English.
- `ui/src/pages` one folder per place of work. `ui/src/ui` the shared parts. `ui/src/lib` data, sync, session, printing. `ui/src/tokens.css` every colour, size and space.
- `docs/API.md` the shapes of the larger requests.

## Rules that do not change

1. A shop never sees another shop. Tables of a shop are opened with `Shop::table()` / `Shop::get()`, never `DB::table()`. A new table has `shop_id` with a composite key or is named in `Tenant::GLOBAL` with a reason. `IsolationTest` refuses anything else. The shop comes from the login, never from the request.
2. Money is whole poisha, stock whole smallest units, percent basis points. No float. A line is rounded once, at its end, downwards, and never above the MRP of the batch.
3. Every movement of stock names a batch. Stock, money, dues and controlled medicine are ledgers: nothing is updated or deleted, a mistake gets a reverse entry (`Books`, `Stock::move`).
4. Money or stock changes happen inside `Books::tx()` (READ COMMITTED, rows locked in order). Anything the browser may send twice goes through `Once::run()` with a UUID.
5. A medicine is good until the end of its month in Dhaka, offline too. First expired goes first; another batch needs a reason.
6. The server decides. What somebody may not see is not in the answer at all. New address = `enter:<right>`.
7. Never write a medical fact (dose, interaction, pregnancy, prescription or not). It comes from a data set with a source. Unknown is treated as "needs a prescription", and no data means the screen says that nothing is checked, never that all is well.
8. Rules of law live in the table `laws` with date and source, not in code. The rule "no prescription medicine without a prescription" has no switch.
9. Phone, illness, allergy and prescription pictures are encrypted, and never in a log, URL, notification, SMS or error report. No medicine name in any message.
10. The brand comes from the super admin. No GeckoX colour, logo or name inside the app, no package price and no buy button, no analytics or pixel.
11. A test is not weakened, skipped or given a fixed answer to pass. Missing key or data = an adapter that says "সেট করা হয়নি", plus a line in OPEN-ITEMS.
12. Every text on the screen exists in Bangla and English (`t('…', '…')`), in plain words that say what to do next.
13. Screens: colours only by meaning, one font size of 40 (the total), radius 4, no cards in cards, no row of number boxes, no green tick for "nothing wrong". Each page has its empty, loading, error and offline state. Contrast is measured, not guessed.
