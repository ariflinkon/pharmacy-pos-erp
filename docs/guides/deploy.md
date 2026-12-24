# Hostinger-এ বসানো

server-এ Node বা সবসময় চলা কোনো program লাগে না। বানানো স্ক্রিন `public/build`-এ repo-র সঙ্গেই আছে।

**ক্রম:** আগে License Panel 2.9.0, তারপর GeckoX website-এর branch, শেষে এই অ্যাপ।

## প্রথমবার

কোড থাকে `~/domains/geckox.net/pharmacy-app`-এ, website-এর বাইরে। `public_html/pharmacy`-তে শুধু ছবি, স্ক্রিনের ফাইল ও একটি ছোট `index.php` যায়।

1. PHP 8.3, extension: `pdo_mysql, gd, mbstring, intl, zip`।
2. hPanel-এ দুটি নতুন database বানান, প্রতিটির user-এর নাম database-এর নামের মতোই। একটি চালু দোকানের, আরেকটি খালি, backup ফেরত আনার পরীক্ষার জন্য। অন্য কোনো অ্যাপের database ব্যবহার করবেন না।
3. SSH দিয়ে:

   ```bash
   cd ~/domains/geckox.net
   git clone https://github.com/ariflinkon/pharmacy-pos-erp.git pharmacy-app
   cd pharmacy-app
   PH_DB=... PH_DB_PASS=... PH_RESTORE=... PH_RESTORE_PASS=... php deploy/configure.php ~/domains/geckox.net/geckox/.env
   sh deploy/install.sh
   ```

   `configure.php` সব চাবি নিজে বানিয়ে `.env`-এ লেখে, database-এর password-ও বদলে দেয়। **`.env`-এর `PATIENT_KEY` ও `BACKUP_KEY` কাগজে লিখে server-এর বাইরে রাখুন।**
4. hPanel, Advanced, Cron Jobs-এ প্রতি মিনিটে:

   ```bash
   /opt/alt/php83/usr/bin/php /home/ACCOUNT/domains/geckox.net/pharmacy-app/artisan schedule:run
   ```

5. নমুনা দোকান (`DEMO_OPEN=true`) প্রতি রাতে নিজে থেকে নতুন হয়। প্রথমবার সঙ্গে সঙ্গে চাইলে `php artisan pharmacy:night`।

## দেখে নেওয়া

- https ঠিকানায় দরজার পাতা খোলে, `/pharmacy/.env` খোলে না।
- একটি পরীক্ষার অ্যাকাউন্ট দিয়ে website থেকে ঢোকা যায়।
- একটি বিল হয়, ইন্টারনেট বন্ধ করে আরেকটি হয়, আবার চালু করলে সেটি জমা পড়ে।
- পরদিন সুপার অ্যাডমিনের প্রথম পাতায় রাতের backup দেখা যায়।
- একবার [backup ফেরত আনুন](backup-restore.md)। না দেখে কোনো দোকানকে বিক্রি করবেন না।

## নতুন সংস্করণ

```bash
cd ~/domains/geckox.net/pharmacy-app
/opt/alt/php83/usr/bin/php artisan pharmacy:backup
git pull && sh deploy/install.sh
```

খোলা কাউন্টারগুলো পরেরবার পাতা খুললে নতুনটি পায়। সমস্যা হলে আগের commit-এ ফিরে আবার `sh deploy/install.sh` চালান। migration শুধু যোগ করে, তাই পুরোনো কোডও চলে।
