<?php

use App\Support\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/** Customers, patients, bills, prescriptions and registers. */
return new class extends Migration
{
    public function up(): void
    {
        Tenant::create('groups', function (Blueprint $t): void {
            $t->string('name');
            $t->string('kind', 10)->default('member');                  // member, wholesale
            $t->unsignedInteger('discount_bp')->default(0);
            $t->boolean('active')->default(true);
        });
        Tenant::create('customers', function (Blueprint $t): void {     // one phone, one family, one account of dues
            $t->string('kind', 12)->default('person');                  // person, institution
            $t->text('name')->nullable();                               // encrypted
            $t->text('phone')->nullable();                              // encrypted
            $t->string('phone_hash', 64)->nullable();
            $t->text('address')->nullable();                            // encrypted
            $t->string('bin', 30)->nullable();
            Tenant::ref($t, 'group_id', 'groups', true);
            $t->bigInteger('credit_limit')->default(0);
            $t->bigInteger('balance')->default(0);                      // owes us; compared with the ledger every night
            $t->bigInteger('advance')->default(0);
            $t->json('instalments')->nullable();
            $t->boolean('active')->default(true);
            $t->dateTimes();
            $t->unique(['shop_id', 'phone_hash']);
        });
        Tenant::create('patients', function (Blueprint $t): void {
            Tenant::ref($t, 'customer_id', 'customers', true);
            $t->text('name');                                           // encrypted, as all below
            $t->text('health')->nullable();                             // {allergies, conditions, pregnant, lactating, weight}
            $t->date('born')->nullable();
            $t->char('sex', 1)->nullable();
            $t->dateTime('consent_at')->nullable();
            $t->dateTime('erased_at')->nullable();
            $t->dateTimes();
        });
        Tenant::create('patient_views', function (Blueprint $t): void {
            $t->unsignedBigInteger('patient_id');
            $t->unsignedBigInteger('staff_id');
            $t->string('what', 20);
            $t->dateTime('at');
            $t->index(['shop_id', 'patient_id']);
        });
        Tenant::create('doctors', function (Blueprint $t): void {
            $t->string('name');
            $t->string('bmdc', 30)->nullable();
            $t->string('place')->nullable();
            $t->index(['shop_id', 'name']);
        });
        Tenant::create('prescriptions', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'customer_id', 'customers', true);
            Tenant::ref($t, 'patient_id', 'patients', true);
            Tenant::ref($t, 'doctor_id', 'doctors', true);
            $t->text('patient_name')->nullable();                       // encrypted, for a patient without a profile
            $t->string('doctor_name');
            $t->string('bmdc', 30)->nullable();
            $t->date('written_on');
            $t->string('state', 14)->default('received');               // received, matched, checked, ready, part, given, asked, refused
            $t->string('state_note', 500)->nullable();
            $t->dateTimes();
            $t->index(['shop_id', 'state']);
        });
        Tenant::create('prescription_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'prescription_id', 'prescriptions');
            Tenant::ref($t, 'product_id', 'products', true);
            $t->string('written', 200);
            $t->string('dose', 20)->nullable();                         // 101
            $t->string('meal', 10)->nullable();                         // before, after, any
            $t->unsignedInteger('days')->nullable();
            $t->unsignedInteger('qty');
            $t->unsignedInteger('given')->default(0);
        });
        Tenant::create('prescription_steps', function (Blueprint $t): void {
            Tenant::ref($t, 'prescription_id', 'prescriptions');
            $t->string('from', 14)->nullable();
            $t->string('to', 14);
            Tenant::ref($t, 'staff_id', 'staff');
            $t->string('note', 500)->nullable();
            $t->dateTime('at');
        });
        Tenant::create('shifts', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'counter_id', 'counters');
            Tenant::ref($t, 'staff_id', 'staff');
            $t->uuid('uuid');
            $t->bigInteger('open_cash');
            $t->dateTime('opened_at');
            $t->dateTime('closed_at')->nullable();
            $t->bigInteger('counted')->nullable();
            $t->json('counted_other')->nullable();
            $t->bigInteger('expected')->nullable();
            $t->bigInteger('difference')->nullable();
            $t->string('reason', 300)->nullable();
            $t->unsignedBigInteger('handed_to')->nullable();
            $t->unique(['shop_id', 'uuid']);
        });
        Tenant::create('bills', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'counter_id', 'counters', true);
            $t->unsignedBigInteger('device_id')->nullable();
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->uuid('uuid');
            $t->string('memo_no', 24)->nullable();
            $t->string('token', 10)->nullable();                        // F021
            $t->string('state', 10);                                    // open, held, paid, given, part_back, back, void
            $t->string('kind', 10)->default('retail');                  // retail, wholesale
            Tenant::ref($t, 'customer_id', 'customers', true);
            Tenant::ref($t, 'patient_id', 'patients', true);
            Tenant::ref($t, 'prescription_id', 'prescriptions', true);
            $t->text('customer_name')->nullable();                      // encrypted, as it was then
            $t->bigInteger('gross')->default(0);
            $t->bigInteger('line_discount')->default(0);
            $t->bigInteger('bill_discount')->default(0);
            $t->bigInteger('vat')->default(0);                          // inside the total
            $t->bigInteger('rounding')->default(0);
            $t->bigInteger('total')->default(0);
            $t->bigInteger('cost')->default(0);
            $t->bigInteger('refunded')->default(0);
            $t->json('seller')->nullable();                             // names as they were then
            Tenant::ref($t, 'staff_id', 'staff');
            $t->unsignedBigInteger('cashier_id')->nullable();
            $t->date('day');
            $t->boolean('offline')->default(false);
            $t->dateTime('device_at')->nullable();
            $t->dateTime('at');
            $t->dateTime('given_at')->nullable();
            $t->string('void_reason', 300)->nullable();
            $t->unsignedInteger('printed')->default(0);
            $t->json('flags')->nullable();                              // cold pack given, warned about a child, no pharmacist on duty
            $t->unique(['shop_id', 'uuid']);
            $t->unique(['shop_id', 'memo_no']);
            $t->index(['shop_id', 'day', 'state']);
            $t->index(['shop_id', 'customer_id']);
        });
        Tenant::create('bill_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'bill_id', 'bills');
            Tenant::ref($t, 'branch_id', 'branches');              // of the bill, kept here too: every report asks by branch
            $t->unsignedSmallInteger('no');
            Tenant::ref($t, 'product_id', 'products');
            Tenant::ref($t, 'batch_id', 'batches', true);               // null for a service
            $t->json('was');                                            // name, strength, generic, company, form, batch, expiry, schedule as sold
            $t->unsignedInteger('qty');
            $t->bigInteger('pack_price');
            $t->unsignedInteger('pack');
            $t->bigInteger('gross');
            $t->bigInteger('discount')->default(0);
            $t->bigInteger('share')->default(0);                        // of the discount on the whole bill
            $t->bigInteger('net');
            $t->unsignedInteger('vat_bp')->default(0);
            $t->bigInteger('vat')->default(0);
            $t->bigInteger('cost')->default(0);
            $t->unsignedInteger('returned')->default(0);
            $t->unsignedBigInteger('instead_of')->nullable();           // F005: the medicine that was asked for
            $t->string('batch_reason', 200)->nullable();
            $t->json('dose')->nullable();
            $t->string('schedule', 12)->nullable();
            $t->date('day');
            $t->index(['shop_id', 'product_id', 'day']);
            $t->index(['shop_id', 'batch_id']);
            $t->index(['shop_id', 'branch_id', 'product_id', 'day', 'qty', 'net'], 'bill_lines_speed');
            $t->index(['shop_id', 'day']);
        });
        Tenant::create('payments', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'bill_id', 'bills', true);
            Tenant::ref($t, 'customer_id', 'customers', true);
            $t->unsignedBigInteger('shift_id')->nullable()->index();
            $t->string('method', 10);                                   // cash, bkash, nagad, rocket, card, due, advance
            Tenant::ref($t, 'money_account_id', 'money_accounts', true);
            $t->bigInteger('amount');                                   // negative when given back
            $t->string('trx_id', 40)->nullable();
            $t->string('trx_key', 60)->nullable();                      // method:trx, once only
            $t->date('day');
            $t->dateTime('at');
            $t->unique(['shop_id', 'trx_key']);
            $t->index(['shop_id', 'day', 'method']);
        });
        Tenant::create('shortages', function (Blueprint $t): void {     // sold offline on two counters, one strip
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'bill_line_id', 'bill_lines');
            Tenant::ref($t, 'product_id', 'products');
            Tenant::ref($t, 'batch_id', 'batches');
            $t->unsignedInteger('qty');
            $t->unsignedInteger('settled')->default(0);
            $t->bigInteger('value')->default(0);
            $t->dateTime('at');
            $t->dateTime('settled_at')->nullable();
        });
        Tenant::create('bill_returns', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'bill_id', 'bills');
            $t->uuid('uuid');
            $t->string('kind', 6);                                      // back, void
            $t->bigInteger('amount');
            $t->string('reason', 300);
            Tenant::ref($t, 'staff_id', 'staff');
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->date('day');
            $t->dateTime('at');
            $t->unique(['shop_id', 'uuid']);
        });
        Tenant::create('bill_return_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'return_id', 'bill_returns');
            Tenant::ref($t, 'bill_line_id', 'bill_lines');
            $t->unsignedInteger('qty');
            $t->bigInteger('amount');
            $t->bigInteger('cost');
            $t->string('place', 12);                                    // shelf or held
            $t->string('why_held', 100)->nullable();
        });
        Tenant::create('registers', function (Blueprint $t): void {     // antibiotic, controlled and prescription registers, written with the sale
            Tenant::ref($t, 'branch_id', 'branches');
            $t->string('book', 12);                                     // antibiotic, controlled, rx
            $t->unsignedInteger('no');
            $t->string('direction', 4);                                 // in, out
            Tenant::ref($t, 'product_id', 'products');
            Tenant::ref($t, 'batch_id', 'batches', true);
            $t->integer('qty');
            $t->integer('balance')->nullable();
            $t->json('was');                                            // medicine, batch, supplier or doctor as written then
            $t->text('person')->nullable();                             // encrypted patient
            $t->string('ref_type', 20)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->date('day');
            $t->dateTime('at');
            $t->unique(['shop_id', 'branch_id', 'book', 'no']);
            $t->index(['shop_id', 'book', 'day']);
            $t->index(['shop_id', 'product_id']);
        });
        Tenant::create('safety_events', function (Blueprint $t): void {
            $t->unsignedBigInteger('bill_id')->nullable();
            $t->string('rule', 120);
            $t->unsignedTinyInteger('level');
            $t->string('text', 500);
            $t->string('answer', 10);                                   // passed, accepted, changed
            $t->string('reason', 300)->nullable();
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
            $t->index(['rule']);
        });
        Tenant::create('wants', function (Blueprint $t): void {         // asked for and not there
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'product_id', 'products', true);
            $t->string('name', 200);
            $t->unsignedInteger('qty')->default(1);
            $t->bigInteger('value')->default(0);
            Tenant::ref($t, 'customer_id', 'customers', true);
            $t->string('state', 10)->default('open');                   // open, ordered, arrived, told, dropped
            Tenant::ref($t, 'staff_id', 'staff');
            $t->date('day');
            $t->dateTime('at');
            $t->index(['shop_id', 'state']);
        });
        Tenant::create('refills', function (Blueprint $t): void {
            Tenant::ref($t, 'customer_id', 'customers');
            Tenant::ref($t, 'patient_id', 'patients', true);
            Tenant::ref($t, 'product_id', 'products');
            $t->unsignedInteger('per_day');
            $t->unsignedInteger('qty');
            $t->date('start');
            $t->date('last');
            $t->unsignedTinyInteger('before')->default(3);
            $t->date('remind');
            $t->dateTime('told_at')->nullable();
            $t->boolean('active')->default(true);
            $t->index(['shop_id', 'active', 'remind']);
        });
        Tenant::create('counsels', function (Blueprint $t): void {
            Tenant::ref($t, 'bill_id', 'bills');
            $t->string('topic', 30);
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
        });
        Tenant::create('reactions', function (Blueprint $t): void {     // F043
            $t->text('data');                                           // encrypted
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
        });
        Tenant::create('services', function (Blueprint $t): void {
            $t->unsignedBigInteger('bill_line_id')->nullable();
            Tenant::ref($t, 'product_id', 'products');
            Tenant::ref($t, 'staff_id', 'staff');
            $t->text('result')->nullable();                             // encrypted, such as 120/80
            $t->dateTime('at');
        });
        Tenant::create('discounts', function (Blueprint $t): void {
            $t->string('scope', 10);                                    // company, kind
            $t->string('value', 160);
            $t->unsignedInteger('bp');
            $t->date('starts')->nullable();
            $t->date('ends')->nullable();
            $t->boolean('active')->default(true);
        });
        Tenant::create('messages', function (Blueprint $t): void {
            $t->uuid('uuid');
            $t->string('channel', 10);
            $t->string('kind', 20);
            $t->text('to');                                             // encrypted
            $t->string('body', 1500);
            $t->string('state', 10);                                    // queued, sent, failed, refused, test
            $t->string('problem', 100)->nullable();
            $t->unsignedInteger('parts')->default(1);
            $t->dateTime('at');
        });
        Tenant::create('feedback', function (Blueprint $t): void {
            Tenant::ref($t, 'bill_id', 'bills', true);
            $t->string('kind', 10);                                     // opinion, complaint
            $t->text('text');
            $t->text('solution')->nullable();
            $t->string('state', 10)->default('open');
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->dateTime('at');
            $t->dateTime('solved_at')->nullable();
        });
    }
};
