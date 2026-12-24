<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What belongs to the product and not to one shop: the medicine list, safety data, rules of law, brand and channels. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_accounts', function (Blueprint $t): void {
            $t->unsignedBigInteger('id')->primary();                    // the number of the account on geckox.net
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('locale', 2)->default('bn');
            $t->json('access')->nullable();                             // the last answer about the licence
            $t->dateTime('access_at')->nullable();
            $t->dateTimes();
        });
        Schema::create('shops', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('owner_account')->nullable()->unique();
            $t->string('name');
            $t->string('name_en')->nullable();
            $t->json('identity')->nullable();                           // address, phone, drug licence number, pharmacist, logo
            $t->json('settings')->nullable();
            $t->string('demo', 20)->nullable();
            $t->unsignedBigInteger('training_of')->nullable()->index(); // F114: a practice copy never touches the real books
            $t->dateTime('last_used_at')->nullable();
            $t->dateTimes();
        });
        Schema::create('companies', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->unique();
            $t->string('name_bn')->nullable();
        });
        Schema::create('medicines', function (Blueprint $t): void {
            $t->id();
            $t->string('brand', 160)->index();
            $t->string('brand_bn', 160)->nullable();
            $t->string('generic', 500)->nullable();                     // for reading, "Amoxicillin + Clavulanic Acid"
            $t->json('ingredients')->nullable();                        // [{name, strength}]
            $t->string('same_key', 64)->nullable()->index();            // equal only when every ingredient, strength, form and release are equal
            $t->string('strength', 200)->nullable();
            $t->string('form', 40)->default('tablet');
            $t->string('release', 10)->default('');
            $t->foreignId('company_id')->nullable()->constrained();
            $t->string('dar_no', 60)->nullable()->index();
            $t->string('kind', 20)->default('allopathic');
            $t->string('schedule', 12)->nullable();                     // otc, rx, antibiotic, controlled; null = not known, treated as rx
            $t->boolean('cold')->default(false);
            $t->string('storage', 200)->nullable();
            $t->unsignedInteger('strip_size')->default(1);
            $t->unsignedInteger('box_size')->default(1);                // smallest units in a box
            $t->boolean('breakable')->default(true);
            $t->string('state', 12)->default('active');                 // active, off_market, banned, recalled
            $t->string('state_source', 300)->nullable();
            $t->string('source', 60);
            $t->unsignedBigInteger('asked_by_shop')->nullable();
            $t->boolean('approved')->default(true)->index();
            $t->unsignedBigInteger('merged_into')->nullable();
            $t->dateTime('changed_at')->index();
            $t->dateTimes();
        });
        Schema::create('medicine_codes', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('medicine_id')->constrained();
            $t->string('code', 60)->unique();
        });
        Schema::create('lookalikes', function (Blueprint $t): void {
            $t->id();
            $t->string('a', 160);
            $t->string('b', 160);
            $t->string('kind', 10)->default('look');                    // look, sound
            $t->string('source', 300);
            $t->unique(['a', 'b']);
        });
        Schema::create('safety_sets', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('version', 40);
            $t->string('source', 300);
            $t->string('licence', 300);
            $t->date('dated');
            $t->boolean('active')->default(false);
            $t->dateTimes();
        });
        Schema::create('safety_rules', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('set_id')->constrained('safety_sets')->cascadeOnDelete();
            $t->string('type', 16);                                     // pair, allergy, age, pregnancy, lactation, max_dose
            $t->string('a', 160)->index();
            $t->string('b', 160)->nullable();
            $t->unsignedTinyInteger('level');                           // 1 stop, 2 look, 3 know
            $t->json('limits')->nullable();
            $t->text('text_bn');
            $t->text('text_en')->nullable();
        });
        Schema::create('laws', function (Blueprint $t): void {
            $t->id();
            $t->string('key', 60);
            $t->json('value');
            $t->date('starts');
            $t->string('source', 500);
            $t->boolean('confirmed')->default(false);
            $t->string('note', 500)->nullable();
            $t->string('entered_by', 120);
            $t->dateTimes();
            $t->index(['key', 'starts']);
        });
        Schema::create('platform', function (Blueprint $t): void {
            $t->string('key', 60)->primary();
            $t->longText('value');
            $t->dateTime('updated_at');
        });
        Schema::create('platform_audits', function (Blueprint $t): void {
            $t->id();
            $t->string('who', 160);
            $t->string('action', 80);
            $t->json('data')->nullable();
            $t->string('reason', 500)->nullable();
            $t->dateTime('at')->index();
        });
        Schema::create('announcements', function (Blueprint $t): void {
            $t->id();
            $t->string('kind', 12);                                     // news, banned, recall, price
            $t->string('text_bn', 1000);
            $t->string('text_en', 1000)->nullable();
            $t->foreignId('medicine_id')->nullable()->constrained();
            $t->string('batch_no', 60)->nullable();
            $t->bigInteger('mrp')->nullable();                          // of one pack, for kind price
            $t->string('source', 500)->nullable();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at')->nullable();
        });
        Schema::create('sso_states', function (Blueprint $t): void {
            $t->string('state', 64)->primary();
            $t->string('area', 10);
            $t->string('back', 300)->nullable();
            $t->dateTime('at');
        });
        Schema::create('admin_sessions', function (Blueprint $t): void {
            $t->string('token', 64)->primary();
            $t->unsignedBigInteger('account');
            $t->string('name', 160);
            $t->dateTime('expires_at');
        });
        Schema::create('channel_months', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('shop')->index();
            $t->string('month', 7);
            $t->string('channel', 12);
            $t->unsignedInteger('messages')->default(0);
            $t->unsignedInteger('parts')->default(0);
            $t->bigInteger('cost')->default(0);
            $t->unique(['shop', 'month', 'channel']);
        });
        Schema::create('backup_runs', function (Blueprint $t): void {
            $t->id();
            $t->string('file');
            $t->unsignedBigInteger('bytes')->default(0);
            $t->string('sha256', 64)->nullable();
            $t->dateTime('restored_at')->nullable();                    // the last time this file was proved by a restore
            $t->string('problem', 500)->nullable();
            $t->dateTime('at');
        });
    }
};
