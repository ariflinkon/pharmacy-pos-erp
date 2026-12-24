# নিজের কম্পিউটারে চালু করা

লাগবে: PHP 8.3 (`pdo_mysql, gd, mbstring, intl, zip`), Composer, MariaDB 10.11। স্ক্রিনের কোড বদলাতে চাইলে Node 22, ফোনের অ্যাপ বানাতে Node 24।

1. দুটি database বানান: `pharmacy` ও `pharmacy_test`। Backup-এর পরীক্ষা চালাতে `pharmacy_restore`।
2. `composer setup` চালান। শেষে পর্দায় দুটি চাবি আসবে: `PATIENT_KEY` ও `BACKUP_KEY`।
3. `.env` খুলে চাবি দুটি, `DB_USERNAME` ও `DB_PASSWORD` বসান। `APP_ENV=local` দিন। এরপর `php artisan migrate`।
4. নমুনা দোকান: `php artisan pharmacy:demo`। প্রায় ৭ মিনিট লাগে, তিন মাসের বানানো বিক্রি তৈরি হয়। তাড়া থাকলে `--days=12`।
5. `composer dev` চালিয়ে http://localhost:8010 খুলুন।

## ডেমোতে ঢোকা

দরজার পাতায় নিচে "ডেমো দোকান (শুধু এই কম্পিউটারে)" খুলুন। একটি এক কাউন্টারের দোকান, একটি তিন শাখার চেইন। প্রতিটি ভূমিকার একজন করে আছেন, নামে চাপ দিলেই ঢোকা যায়। সবার PIN ২৫৮০৩৬।

এই দরজা কেবল `APP_ENV=local` হলে খোলে। আসল server-এ এর ঠিকানাই থাকে না।

## পরীক্ষা চালানো

| কী | কমান্ড |
|---|---|
| Server | `vendor/bin/phpunit` |
| স্ক্রিনের হিসাব | `ui` ফোল্ডারে `npm ci`, তারপর `npm test` |
| আসল browser | server ও ডেমো চালু রেখে `node --test e2e/counter.test.mjs e2e/contrast.test.mjs` |
| ফোনের অ্যাপের স্ক্রিন | `ui`-তে `npm run build:app`, তারপর `node --test e2e/app.test.mjs` |
