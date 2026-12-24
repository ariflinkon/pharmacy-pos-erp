<?php

use App\Support\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/** People, places, products, batches, stock and the books. */
return new class extends Migration
{
    public function up(): void
    {
        Tenant::create('branches', function (Blueprint $t): void {
            $t->string('name');
            $t->json('identity')->nullable();                           // what differs from the shop on a memo
            $t->boolean('active')->default(true);
            $t->dateTimes();
        });
        Tenant::create('staff', function (Blueprint $t): void {
            $t->unsignedBigInteger('account')->nullable();              // only the owner has a geckox.net account
            $t->string('name');
            $t->string('phone', 30)->nullable();
            $t->json('roles');
            $t->json('branches')->nullable();                           // null = every branch
            $t->boolean('pharmacist')->default(false);
            $t->string('registration_no', 60)->nullable();
            $t->string('pin')->nullable();
            $t->unsignedTinyInteger('pin_tries')->default(0);
            $t->dateTime('pin_locked_until')->nullable();
            $t->unsignedInteger('discount_limit_bp')->nullable();
            $t->boolean('sees_cost')->default(false);
            $t->bigInteger('salary')->default(0);
            $t->date('joined_on')->nullable();
            $t->boolean('active')->default(true);
            $t->dateTimes();
            $t->index(['account']);
        });
        Tenant::create('counters', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->string('name');
            $t->string('letter', 3);                                    // begins every memo number of this counter
            $t->unsignedInteger('last_memo')->default(0);
            $t->boolean('active')->default(true);
            $t->unique(['shop_id', 'letter']);
        });
        Tenant::create('devices', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'counter_id', 'counters', true);
            $t->string('name');
            $t->string('kind', 10)->default('web');
            $t->string('token', 64)->nullable()->unique();
            $t->string('pair_code', 64)->nullable()->unique();
            $t->dateTime('pair_until')->nullable();
            $t->dateTime('seen_at')->nullable();
            $t->integer('clock_off')->default(0);
            $t->boolean('active')->default(true);
            $t->dateTimes();
        });
        Tenant::create('logins', function (Blueprint $t): void {
            Tenant::ref($t, 'staff_id', 'staff');
            Tenant::ref($t, 'device_id', 'devices', true);
            $t->string('token', 64)->unique();
            $t->dateTime('expires_at');
            $t->dateTime('at');
        });
        Tenant::create('products', function (Blueprint $t): void {
            $t->unsignedBigInteger('medicine_id')->nullable()->index();
            $t->string('name', 160);
            $t->string('name_bn', 160)->nullable();
            $t->string('generic', 500)->nullable();
            $t->json('ingredients')->nullable();
            $t->string('same_key', 64)->nullable();
            $t->string('strength', 200)->nullable();
            $t->string('form', 40)->default('tablet');
            $t->string('release', 10)->default('');
            $t->string('company', 160)->nullable();
            $t->string('kind', 20)->default('allopathic');              // also device, food, sanitary, surgical, cosmetic, service
            $t->string('schedule', 12)->nullable();
            $t->boolean('cold')->default(false);
            $t->unsignedInteger('strip_size')->default(1);
            $t->unsignedInteger('box_size')->default(1);
            $t->boolean('breakable')->default(true);
            $t->string('state', 12)->default('active');
            $t->bigInteger('mrp')->nullable();                          // the newest price, per strip (or bottle)
            $t->unsignedInteger('discount_bp')->default(0);
            $t->boolean('no_discount')->default(false);
            $t->boolean('no_return')->default(false);
            $t->unsignedInteger('vat_bp')->nullable();                  // null = the rule of the kind
            $t->unsignedInteger('warranty_months')->default(0);
            $t->char('ved', 1)->nullable();                             // V, E, D
            $t->unsignedInteger('lead_days')->nullable();
            $t->unsignedInteger('cover_days')->nullable();
            $t->unsignedInteger('safety_days')->nullable();
            $t->unsignedBigInteger('sold')->default(0);                 // puts what this shop sells most first in the search
            $t->boolean('active')->default(true);
            $t->dateTime('changed_at');
            $t->dateTimes();
            $t->index(['shop_id', 'name']);
            $t->index(['shop_id', 'same_key']);
            $t->index(['shop_id', 'changed_at']);
            $t->unique(['shop_id', 'medicine_id']);
        });
        Tenant::create('product_codes', function (Blueprint $t): void {
            Tenant::ref($t, 'product_id', 'products');
            $t->string('code', 60);
            $t->unique(['shop_id', 'code']);
        });
        Tenant::create('shelves', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->string('kind', 10);                                     // rack, shelf, drawer, fridge
            $t->string('name', 60);
            $t->unsignedSmallInteger('x')->default(0);
            $t->unsignedSmallInteger('y')->default(0);
            $t->unsignedSmallInteger('w')->default(2);
            $t->unsignedSmallInteger('h')->default(1);
            $t->unsignedBigInteger('parent_id')->nullable();
        });
        Tenant::create('product_shelves', function (Blueprint $t): void {
            Tenant::ref($t, 'product_id', 'products');
            Tenant::ref($t, 'shelf_id', 'shelves');
            $t->unique(['shop_id', 'product_id', 'shelf_id']);
        });
        Tenant::create('suppliers', function (Blueprint $t): void {
            $t->string('name');
            $t->string('kind', 12)->default('company');                 // company, depot, wholesaler, neighbour
            $t->string('rep_name')->nullable();
            $t->string('phone', 30)->nullable();
            $t->json('visit_days')->nullable();                         // 0 = Sunday
            $t->unsignedInteger('credit_days')->default(0);
            $t->unsignedInteger('early_bp')->default(0);                // discount for paying early
            $t->unsignedInteger('early_days')->default(0);
            $t->unsignedInteger('return_before_days')->default(90);     // takes back this long before the expiry
            $t->unsignedInteger('return_after_days')->default(0);
            $t->unsignedInteger('return_bp')->default(10000);
            $t->unsignedInteger('lead_days')->default(3);
            $t->string('licence_no', 80)->nullable();
            $t->json('alert_days')->nullable();
            $t->boolean('active')->default(true);
            $t->dateTimes();
        });
        Tenant::create('batches', function (Blueprint $t): void {
            Tenant::ref($t, 'product_id', 'products');
            $t->string('batch_no', 60);
            $t->date('exp')->nullable();
            $t->bigInteger('mrp');                                      // of one pack
            $t->unsignedInteger('pack');                                // pieces the MRP is for
            $t->unsignedInteger('strip_size');
            $t->unsignedInteger('box_size');
            $t->bigInteger('cost_total')->default(0);                   // what cost_qty pieces really cost
            $t->unsignedInteger('cost_qty')->default(1);
            Tenant::ref($t, 'supplier_id', 'suppliers', true);
            $t->unsignedBigInteger('purchase_id')->nullable()->index();
            $t->string('state', 12)->default('active');                 // active, held, recalled. Near and past expiry follow from exp
            $t->string('state_reason', 300)->nullable();
            $t->dateTime('sell_first_at')->nullable();                  // the counter offers this one before others of the same kind
            $t->dateTime('changed_at');
            $t->dateTimes();
            $t->index(['shop_id', 'product_id', 'exp']);
            $t->index(['shop_id', 'batch_no']);
            $t->index(['shop_id', 'exp']);
        });
        Tenant::create('stock', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'batch_id', 'batches');
            $t->unsignedBigInteger('product_id');
            $t->string('place', 12)->default('shelf');                  // shelf, held (kept apart), claim (waits for the company), transit
            $t->integer('qty')->default(0);
            $t->unsignedInteger('loose')->default(0);                   // pieces in cut strips, part of qty
            $t->dateTime('changed_at');
            $t->unique(['shop_id', 'branch_id', 'batch_id', 'place']);
            $t->index(['shop_id', 'product_id']);
            $t->index(['shop_id', 'branch_id', 'place', 'product_id', 'qty'], 'stock_speed');
        });
        Tenant::create('stock_moves', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'batch_id', 'batches');
            $t->unsignedBigInteger('product_id');
            $t->string('place', 12);
            $t->integer('qty');                                         // + in, - out
            $t->bigInteger('value');                                    // what these pieces cost, same sign
            $t->integer('after');
            $t->string('reason', 20);
            $t->string('ref_type', 20)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            Tenant::ref($t, 'staff_id', 'staff', true);
            $t->string('note', 300)->nullable();
            $t->date('day');
            $t->dateTime('at');
            $t->index(['shop_id', 'product_id', 'at']);
            $t->index(['shop_id', 'batch_id']);
            $t->index(['shop_id', 'reason', 'day']);
            $t->index(['shop_id', 'branch_id', 'place', 'product_id', 'day', 'reason', 'qty'], 'stock_moves_speed');
            $t->index(['shop_id', 'ref_type', 'ref_id']);
        });
        Tenant::create('money_accounts', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches', true);
            Tenant::ref($t, 'counter_id', 'counters', true);
            $t->string('kind', 10);                                     // drawer, cash, bank, mfs, card
            $t->string('method', 10)->nullable();                       // bkash, nagad, rocket, card
            $t->string('name');
            $t->string('number', 60)->nullable();
            $t->unsignedInteger('fee_bp')->default(0);
            $t->bigInteger('balance')->default(0);                      // compared with the ledger every night
            $t->boolean('active')->default(true);
        });
        Tenant::create('journals', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->date('day');
            $t->string('type', 20);
            $t->string('ref_type', 20)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->unsignedBigInteger('reverses')->nullable();
            $t->string('note', 300)->nullable();
            Tenant::ref($t, 'staff_id', 'staff', true);
            $t->unsignedBigInteger('shift_id')->nullable()->index();
            $t->dateTime('at');
            $t->index(['shop_id', 'day']);
            $t->index(['shop_id', 'ref_type', 'ref_id']);
        });
        Tenant::create('journal_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'journal_id', 'journals');
            $t->string('account', 8);
            $t->bigInteger('amount');                                   // + debit, - credit
            $t->unsignedBigInteger('money_account_id')->nullable();
            $t->string('party', 10)->nullable();                        // customer, supplier, staff
            $t->unsignedBigInteger('party_id')->nullable();
            $t->date('day');
            $t->index(['shop_id', 'account', 'day']);
            $t->index(['shop_id', 'party', 'party_id', 'account']);
            $t->index(['shop_id', 'money_account_id', 'day']);
        });
        Tenant::create('month_locks', function (Blueprint $t): void {
            $t->string('month', 7);
            $t->unsignedBigInteger('staff_id');
            $t->dateTime('at');
            $t->dateTime('opened_at')->nullable();
            $t->unique(['shop_id', 'month']);
        });
        Tenant::create('audits', function (Blueprint $t): void {
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->unsignedBigInteger('device_id')->nullable();
            $t->string('action', 60);
            $t->string('subject', 40)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('reason', 500)->nullable();
            $t->boolean('own_approval')->default(false);
            $t->dateTime('at');
            $t->index(['shop_id', 'at']);
            $t->index(['shop_id', 'action', 'at']);
            $t->index(['shop_id', 'subject', 'subject_id']);
        });
        Tenant::create('approvals', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->string('kind', 20);                                     // discount, void, return, adjust, credit, destroy, count, transfer
            $t->json('payload');
            $t->string('summary', 500);
            $t->bigInteger('amount')->default(0);
            Tenant::ref($t, 'asked_by', 'staff');
            $t->string('reason', 500)->nullable();
            $t->string('state', 10)->default('open');                   // open, yes, no, used
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->json('result')->nullable();
            $t->dateTime('at');
            $t->index(['shop_id', 'state']);
        });
        Tenant::create('ops', function (Blueprint $t): void {
            $t->uuid('uuid');                                           // the same one again gives the same answer, never a second bill
            $t->string('type', 30);
            $t->unsignedBigInteger('device_id')->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->json('answer')->nullable();
            $t->dateTime('device_at')->nullable();
            $t->dateTime('at');
            $t->unique(['shop_id', 'uuid']);
        });
        Tenant::create('files', function (Blueprint $t): void {
            $t->string('subject', 30);
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('name', 200);
            $t->string('mime', 60);
            $t->unsignedInteger('bytes');
            $t->string('path', 200);
            $t->boolean('private')->default(false);                     // encrypted on disk
            $t->dateTime('delete_after')->nullable()->index();
            $t->dateTime('at');
            $t->index(['shop_id', 'subject', 'subject_id']);
        });
        Tenant::create('links', function (Blueprint $t): void {
            $t->string('hash', 64)->unique();
            $t->string('kind', 20);
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('data')->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('revoked_at')->nullable();
            $t->unsignedInteger('opened')->default(0);
            $t->dateTime('at');
        });
    }
};
