# Hostinger-এ বসানো

server-এ Node বা সবসময় চলা কোনো program লাগে না। বানানো স্ক্রিন `public/build`-এ repo-র সঙ্গেই আছে।

**ক্রম:** আগে License Panel 2.9.0, তারপর GeckoX website-এর branch, শেষে এই অ্যাপ।

## প্রথমবার

1. hPanel-এ PHP 8.3 বাছুন। extension: `pdo_mysql, gd, mbstring, intl, zip`।
2. একটি নতুন database ও user বানান। দ্বিতীয় একটি খালি database বানান, backup ফেরত আনার পরীক্ষার জন্য। GeckoX-এর database ব্যবহার করবেন না।
3. SSH দিয়ে কোড আনুন, website-এর ফোল্ডারের বাইরে:

   ```bash
   cd ~/domains/geckox.net
   git clone https://github.com/ariflinkon/pharmacy-pos-erp.git pharmacy
   cd pharmacy && composer install --no-dev --optimize-autoloader
   cp .env.example .env && php artisan key:generate && php artisan pharmacy:key
   ```

4. `.env` ভরুন:

   | ঘর | মান |
   |---|---|
   | `APP_ENV`, `APP_DEBUG` | `production`, `false` |
   | `APP_URL` | `https://geckox.net/pharmacy` |
   | `DB_…` | ২ নম্বর ধাপের database |
   | `PATIENT_KEY`, `BACKUP_KEY` | পর্দায় আসা চাবি। **একটি কপি কাগজে, server-এর বাইরে রাখুন।** |
   | `RESTORE_DATABASE` | খালি দ্বিতীয় database |
   | `BACKUP_DIR` | website-এর ফোল্ডারের বাইরের একটি জায়গা |
   | `SITE_URL`, `TOOL_SECRET` | `https://geckox.net`, আর website-এর `PHARMACY_TOOL_SECRET`-এর একই মান |
   | `DEMO_OPEN` | বিক্রির পেজের নমুনা দোকান চালাতে `true` |

5. `php artisan migrate --force`, তারপর `php artisan config:cache && php artisan route:cache`।
6. ঠিকানাটি জুড়ুন। GeckoX website-এর `public` ফোল্ডারে:

   ```bash
   ln -s ~/domains/geckox.net/pharmacy/public ~/domains/geckox.net/geckox/public/pharmacy
   ```

7. hPanel, Advanced, Cron Jobs-এ প্রতি মিনিটে:

   ```bash
   cd ~/domains/geckox.net/pharmacy && php artisan schedule:run >/dev/null 2>&1
   ```

8. নমুনা দোকান চাইলে একবার `php artisan pharmacy:night` চালান। এরপর প্রতি রাতে নিজে থেকে নতুন হয়।

## দেখে নেওয়া

- https ঠিকানায় দরজার পাতা খোলে, `/pharmacy/.env` খোলে না।
- একটি পরীক্ষার অ্যাকাউন্ট দিয়ে website থেকে ঢোকা যায়।
- একটি বিল হয়, ইন্টারনেট বন্ধ করে আরেকটি হয়, আবার চালু করলে সেটি জমা পড়ে।
- পরদিন সুপার অ্যাডমিনের প্রথম পাতায় রাতের backup দেখা যায়।
- একবার [backup ফেরত আনুন](backup-restore.md)। না দেখে কোনো দোকানকে বিক্রি করবেন না।

## নতুন সংস্করণ

```bash
php artisan pharmacy:backup
git pull && composer install --no-dev --optimize-autoloader
php artisan migrate --force && php artisan config:cache && php artisan route:cache
```

খোলা কাউন্টারগুলো পরেরবার পাতা খুললে নতুনটি পায়। সমস্যা হলে আগের commit-এ ফিরুন। migration শুধু যোগ করে, তাই পুরোনো কোডও চলে।
