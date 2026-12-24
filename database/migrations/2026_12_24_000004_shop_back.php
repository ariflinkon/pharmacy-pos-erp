<?php

use App\Support\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/** Buying, stock care, papers, money, staff and branches. */
return new class extends Migration
{
    public function up(): void
    {
        Tenant::create('orders', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'supplier_id', 'suppliers');
            $t->string('no', 20);
            $t->string('state', 10)->default('draft');                  // draft, sent, part, full, paid, void
            $t->string('note', 500)->nullable();
            Tenant::ref($t, 'staff_id', 'staff');
            $t->date('due_on')->nullable();
            $t->dateTimes();
            $t->index(['shop_id', 'state']);
        });
        Tenant::create('order_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'order_id', 'orders');
            Tenant::ref($t, 'product_id', 'products');
            $t->unsignedInteger('packs');
            $t->unsignedInteger('per_pack');
            $t->unsignedInteger('got')->default(0);                     // pieces
            $t->bigInteger('price')->default(0);
            $t->string('why', 200)->nullable();
        });
        Tenant::create('purchases', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'supplier_id', 'suppliers');
            Tenant::ref($t, 'order_id', 'orders', true);
            $t->string('invoice_no', 60);
            $t->date('invoice_on');
            $t->date('due_on')->nullable();
            $t->bigInteger('total');
            $t->bigInteger('discount')->default(0);
            $t->bigInteger('paid')->default(0);
            $t->bigInteger('returned')->default(0);
            $t->json('warnings')->nullable();
            Tenant::ref($t, 'staff_id', 'staff');
            $t->date('day');
            $t->dateTime('at');
            $t->dateTime('void_at')->nullable();
            $t->index(['shop_id', 'supplier_id', 'invoice_no']);
        });
        Tenant::create('purchase_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'purchase_id', 'purchases');
            Tenant::ref($t, 'product_id', 'products');
            Tenant::ref($t, 'batch_id', 'batches');
            $t->unsignedInteger('packs');
            $t->unsignedInteger('free')->default(0);
            $t->unsignedInteger('per_pack');
            $t->bigInteger('price');
            $t->unsignedInteger('discount_bp')->default(0);
            $t->bigInteger('vat')->default(0);
            $t->bigInteger('mrp');
            $t->unsignedInteger('qty');
            $t->bigInteger('cost');
            $t->unsignedInteger('returned')->default(0);
        });
        Tenant::create('purchase_returns', function (Blueprint $t): void {
            Tenant::ref($t, 'purchase_line_id', 'purchase_lines');
            Tenant::ref($t, 'supplier_id', 'suppliers');
            $t->unsignedInteger('qty');
            $t->bigInteger('amount');
            $t->string('reason', 300);
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
        });
        Tenant::create('supplier_payments', function (Blueprint $t): void {
            Tenant::ref($t, 'supplier_id', 'suppliers');
            Tenant::ref($t, 'money_account_id', 'money_accounts');
            $t->bigInteger('amount');
            $t->bigInteger('early_discount')->default(0);
            $t->json('covers')->nullable();
            $t->string('cheque_no', 40)->nullable();
            $t->date('cheque_on')->nullable();
            $t->string('cheque_state', 10)->nullable();                 // given, passed, bounced
            Tenant::ref($t, 'staff_id', 'staff');
            $t->date('day');
            $t->dateTime('at');
        });
        Tenant::create('claims', function (Blueprint $t): void {        // back to the company
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'supplier_id', 'suppliers');
            $t->string('no', 20);
            $t->string('state', 10)->default('list');                   // list, sent, taken, granted, refused, settled
            $t->bigInteger('amount')->default(0);
            $t->unsignedInteger('granted_bp')->nullable();
            $t->bigInteger('due')->default(0);
            $t->bigInteger('loss')->default(0);
            $t->bigInteger('received')->default(0);
            $t->string('taken_by', 120)->nullable();
            $t->string('note', 500)->nullable();
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTimes();
            $t->index(['shop_id', 'state']);
        });
        Tenant::create('claim_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'claim_id', 'claims');
            Tenant::ref($t, 'batch_id', 'batches');
            $t->unsignedInteger('qty');
            $t->bigInteger('value');
        });
        Tenant::create('destructions', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->string('method', 200);
            $t->string('witness', 200);
            $t->json('lines');
            $t->bigInteger('value');
            Tenant::ref($t, 'staff_id', 'staff');
            $t->date('day');
            $t->dateTime('at');
        });
        Tenant::create('counts', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'shelf_id', 'shelves', true);
            $t->string('kind', 10)->default('shelf');                   // shelf, opening, controlled
            $t->string('state', 10)->default('open');                   // open, wait, done, void
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
            $t->dateTime('done_at')->nullable();
        });
        Tenant::create('count_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'count_id', 'counts');
            Tenant::ref($t, 'batch_id', 'batches');
            $t->unsignedInteger('counted')->nullable();
            $t->integer('expected')->nullable();                        // what the books said at the moment of counting
            $t->integer('difference')->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->dateTime('at')->nullable();
            $t->unique(['shop_id', 'count_id', 'batch_id']);
        });
        Tenant::create('transfers', function (Blueprint $t): void {
            Tenant::ref($t, 'from_branch', 'branches');
            Tenant::ref($t, 'to_branch', 'branches');
            $t->string('no', 20);
            $t->string('state', 10)->default('asked');                  // asked, approved, sent, got, refused
            $t->string('note', 500)->nullable();
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTimes();
        });
        Tenant::create('transfer_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'transfer_id', 'transfers');
            Tenant::ref($t, 'product_id', 'products');
            Tenant::ref($t, 'batch_id', 'batches', true);
            $t->unsignedInteger('asked');
            $t->unsignedInteger('sent')->default(0);
            $t->unsignedInteger('got')->nullable();
        });
        Tenant::create('temperatures', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'shelf_id', 'shelves', true);               // null = the room
            $t->integer('tenths');                                      // 45 = 4.5 °C
            $t->boolean('outside')->default(false);
            $t->string('source', 10)->default('hand');
            $t->unsignedBigInteger('staff_id')->nullable();
            $t->string('decision', 500)->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('at');
            $t->index(['shop_id', 'at']);
        });
        Tenant::create('outages', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->dateTime('from_at');
            $t->dateTime('to_at')->nullable();
            $t->string('note', 300)->nullable();
            $t->string('decision', 500)->nullable();
            $t->unsignedBigInteger('staff_id')->nullable();
        });
        Tenant::create('recalls', function (Blueprint $t): void {
            Tenant::ref($t, 'product_id', 'products');
            $t->string('batch_no', 60);
            $t->string('reason', 500);
            $t->string('source', 300)->nullable();
            Tenant::ref($t, 'staff_id', 'staff', true);
            $t->dateTime('at');
        });
        Tenant::create('papers', function (Blueprint $t): void {        // licences and their end
            Tenant::ref($t, 'branch_id', 'branches', true);
            $t->string('kind', 20);
            $t->string('number', 80)->nullable();
            $t->date('issued_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->string('note', 300)->nullable();
            $t->dateTimes();
        });
        Tenant::create('checklists', function (Blueprint $t): void {
            $t->string('kind', 20);                                     // model_pharmacy, model_shop, inspection
            $t->json('answers');
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
        });
        Tenant::create('duties', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'staff_id', 'staff');
            $t->string('kind', 10)->default('work');                    // work, night, leave
            $t->dateTime('from_at');
            $t->dateTime('to_at')->nullable();
            $t->string('note', 200)->nullable();
            $t->index(['shop_id', 'from_at']);
        });
        Tenant::create('expenses', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->string('category', 30);
            $t->bigInteger('amount');
            Tenant::ref($t, 'money_account_id', 'money_accounts');
            $t->string('note', 300)->nullable();
            $t->unsignedBigInteger('shift_id')->nullable()->index();
            Tenant::ref($t, 'staff_id', 'staff');
            $t->date('day');
            $t->dateTime('at');
            $t->dateTime('void_at')->nullable();
        });
        Tenant::create('regular_expenses', function (Blueprint $t): void {
            $t->string('category', 30);
            $t->bigInteger('amount');
            $t->unsignedTinyInteger('day_of_month');
            $t->string('note', 300)->nullable();
            $t->string('done_month', 7)->nullable();
            $t->boolean('active')->default(true);
        });
        Tenant::create('statement_lines', function (Blueprint $t): void {
            Tenant::ref($t, 'money_account_id', 'money_accounts');
            $t->date('day');
            $t->bigInteger('amount');
            $t->string('text', 300)->nullable();
            $t->unsignedBigInteger('journal_line_id')->nullable();
            $t->unique(['shop_id', 'journal_line_id']);
        });
        Tenant::create('day_closes', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            $t->date('day');
            $t->json('lines');
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
            $t->unique(['shop_id', 'branch_id', 'day']);
        });
        Tenant::create('payrolls', function (Blueprint $t): void {
            Tenant::ref($t, 'staff_id', 'staff');
            $t->string('month', 7);
            $t->bigInteger('salary');
            $t->bigInteger('bonus')->default(0);
            $t->bigInteger('advance')->default(0);
            $t->bigInteger('cut')->default(0);
            $t->bigInteger('paid');
            $t->json('how')->nullable();
            $t->dateTime('at');
            $t->unique(['shop_id', 'staff_id', 'month']);
        });
        Tenant::create('deliveries', function (Blueprint $t): void {
            Tenant::ref($t, 'branch_id', 'branches');
            Tenant::ref($t, 'bill_id', 'bills');
            $t->string('state', 10)->default('ordered');                // ordered, ready, rider, arrived, settled, back
            $t->text('name');                                           // encrypted, as the two below
            $t->text('phone');
            $t->text('address');
            Tenant::ref($t, 'rider_id', 'staff', true);
            $t->bigInteger('collect')->default(0);
            $t->boolean('cold')->default(false);
            $t->string('note', 300)->nullable();
            $t->dateTimes();
        });
        Tenant::create('requests', function (Blueprint $t): void {      // F099, the order page of the shop
            Tenant::ref($t, 'branch_id', 'branches');
            $t->text('data');                                           // encrypted
            $t->string('state', 10)->default('new');                    // new, priced, accepted, refused
            $t->bigInteger('price')->nullable();
            $t->string('answer', 500)->nullable();
            $t->string('follow', 64)->unique();
            $t->dateTime('at');
        });
        Tenant::create('saved_reports', function (Blueprint $t): void {
            $t->string('name');
            $t->string('source', 30);
            $t->json('columns');
            $t->json('filters')->nullable();
            $t->string('every', 10)->nullable();                        // day, week, month
            $t->unsignedTinyInteger('on')->nullable();
            $t->dateTime('last_at')->nullable();
            Tenant::ref($t, 'staff_id', 'staff');
        });
        Tenant::create('imports', function (Blueprint $t): void {
            $t->string('kind', 20);
            $t->string('name', 200);
            $t->json('map')->nullable();
            $t->longText('rows');
            $t->json('problems')->nullable();
            $t->string('state', 10)->default('seen');                   // seen, done, back
            $t->json('made')->nullable();
            Tenant::ref($t, 'staff_id', 'staff');
            $t->dateTime('at');
        });
        Tenant::create('notices', function (Blueprint $t): void {
            $t->string('key', 100);
            $t->unsignedTinyInteger('level')->default(2);
            $t->string('bn', 500);
            $t->string('en', 500);
            $t->string('to', 60)->nullable();                           // the page to work on it
            $t->bigInteger('amount')->default(0);
            $t->json('roles')->nullable();
            $t->dateTime('at');
            $t->dateTime('done_at')->nullable();
            $t->unique(['shop_id', 'key']);
        });
        Tenant::create('support_grants', function (Blueprint $t): void {
            $t->unsignedBigInteger('staff_id');
            $t->dateTime('until');
            $t->dateTime('ended_at')->nullable();
            $t->dateTime('at');
        });
    }
};
