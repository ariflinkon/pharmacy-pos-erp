<?php

namespace App\Services;

use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;

/** F120: everything of the shop in one Excel file, or the main lists as a PDF. It works after the package has ended too. */
final class Export
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $first = Shop::table('journals')->min('day') ?? Shop::day();
        $today = Shop::day();
        $names = Shop::table('products')->get(['id', 'name', 'strength'])->keyBy('id');
        $health = Roles::may('health');

        return [
            Paper::sheet('ওষুধ', 'Medicines', [['name', 'নাম', 'Name'], ['generic', 'জেনেরিক', 'Generic'], ['strength', 'শক্তি', 'Strength'], ['form', 'ধরন', 'Form'], ['company', 'কোম্পানি', 'Company'], ['schedule', 'শ্রেণি', 'Class'], ['strip_size', 'পাতায়', 'Per strip', 'number'], ['box_size', 'বক্সে', 'Per box', 'number'], ['mrp', 'MRP', 'MRP', 'money']], Shop::table('products')->orderBy('name')->get()),
            Paper::sheet('মজুদ', 'Stock', [['branch', 'শাখা', 'Branch'], ['name', 'ওষুধ', 'Medicine'], ['strength', 'শক্তি', 'Strength'], ['batch_no', 'ব্যাচ', 'Batch'], ['exp', 'মেয়াদ', 'Expiry', 'date'], ['place', 'জায়গা', 'Place'], ['qty', 'পিস', 'Pieces', 'qty'], ['mrp', 'MRP', 'MRP', 'money'], ['cost', 'মোট খরচ', 'Cost', 'money']], Shop::table('stock')->join('batches', 'batches.id', '=', 'stock.batch_id')->join('products', 'products.id', '=', 'stock.product_id')->join('branches', 'branches.id', '=', 'stock.branch_id')->where('stock.qty', '>', 0)->orderBy('products.name')->selectRaw('branches.name as branch, products.name, products.strength, batches.batch_no, batches.exp, stock.place, stock.qty, batches.mrp, round(stock.qty * batches.cost_total / batches.cost_qty) as cost')->get(), ['cost']),
            Paper::sheet('বিল', 'Bills', [['memo_no', 'মেমো', 'Memo'], ['day', 'তারিখ', 'Date', 'date'], ['name', 'ক্রেতা', 'Customer'], ['gross', 'মোট', 'Gross', 'money'], ['discount', 'ছাড়', 'Discount', 'money'], ['vat', 'ভ্যাট', 'VAT', 'money'], ['total', 'দেওয়ার কথা', 'Total', 'money'], ['refunded', 'ফেরত', 'Refunded', 'money'], ['state', 'অবস্থা', 'State']], Shop::table('bills')->whereNotNull('memo_no')->orderBy('id')->cursor()->map(fn (object $b): array => ['name' => Vault::open($b->customer_name), 'discount' => $b->line_discount + $b->bill_discount] + (array) $b), ['total', 'refunded']),
            Paper::sheet('বিলের লাইন', 'Bill lines', [['memo_no', 'মেমো', 'Memo'], ['day', 'তারিখ', 'Date', 'date'], ['name', 'ওষুধ', 'Medicine'], ['batch', 'ব্যাচ', 'Batch'], ['qty', 'পিস', 'Pieces', 'qty'], ['returned', 'ফেরত', 'Returned', 'qty'], ['net', 'টাকা', 'Amount', 'money'], ['cost', 'খরচ', 'Cost', 'money']], Shop::table('bill_lines')->join('bills', 'bills.id', '=', 'bill_lines.bill_id')->whereNotNull('bills.memo_no')->orderBy('bill_lines.id')->select(['bills.memo_no', 'bill_lines.day', 'bill_lines.product_id', 'bill_lines.was', 'bill_lines.qty', 'bill_lines.returned', 'bill_lines.net', 'bill_lines.cost'])->cursor()->map(fn (object $l): array => ['name' => trim($names[$l->product_id]->name.' '.$names[$l->product_id]->strength), 'batch' => json_decode($l->was, true)['batch'] ?? ''] + (array) $l)),
            Paper::sheet('ক্রেতা', 'Customers', [['name', 'নাম', 'Name'], ['phone', 'ফোন', 'Phone'], ['address', 'ঠিকানা', 'Address'], ['balance', 'বাকি', 'Due', 'money'], ['advance', 'অগ্রিম', 'Advance', 'money']], Shop::table('customers')->orderBy('id')->get()->map(fn (object $c): array => ['name' => Vault::open($c->name), 'phone' => Vault::open($c->phone), 'address' => Vault::open($c->address)] + (array) $c), ['balance', 'advance']),
            ...($health ? [Paper::sheet('রোগী', 'Patients', [['name', 'নাম', 'Name'], ['born', 'জন্ম', 'Born', 'date'], ['health', 'তথ্য', 'Health']], Shop::table('patients')->whereNull('erased_at')->get()->map(fn (object $p): array => ['name' => Vault::open($p->name), 'born' => $p->born, 'health' => json_encode(Vault::openArray($p->health), JSON_UNESCAPED_UNICODE)]))] : []),
            Paper::sheet('কেনা', 'Purchases', [['day', 'তারিখ', 'Date', 'date'], ['supplier', 'সরবরাহকারী', 'Supplier'], ['invoice_no', 'চালান', 'Invoice'], ['total', 'মোট', 'Total', 'money'], ['returned', 'ফেরত', 'Returned', 'money'], ['paid', 'শোধ', 'Paid', 'money']], Shop::table('purchases')->join('suppliers', 'suppliers.id', '=', 'purchases.supplier_id')->orderBy('purchases.id')->get(['purchases.*', 'suppliers.name as supplier']), ['total', 'returned', 'paid']),
            Paper::sheet('সরবরাহকারী', 'Suppliers', [['name', 'নাম', 'Name'], ['rep_name', 'প্রতিনিধি', 'Representative'], ['phone', 'ফোন', 'Phone'], ['licence_no', 'লাইসেন্স', 'Licence']], Shop::table('suppliers')->orderBy('name')->get()),
            Paper::sheet('খরচ', 'Expenses', [['day', 'তারিখ', 'Date', 'date'], ['kind', 'ধরন', 'Kind'], ['amount', 'টাকা', 'Amount', 'money'], ['note', 'বিবরণ', 'Note'], ['void_at', 'বাতিল', 'Cancelled', 'time']], Shop::table('expenses')->orderBy('id')->get()->map(fn (object $e): array => ['kind' => Books::ACCOUNTS[Money::CATEGORIES[$e->category]][0]] + (array) $e)),
            Compliance::register('antibiotic', $first, $today), Compliance::register('controlled', $first, $today), Compliance::register('rx', $first, $today),
            Money::journal($first, $today),
        ];
    }

    /** The lists that make sense on paper. @return list<array<string, mixed>> */
    public static function paper(): array
    {
        $all = self::all();

        return array_values(array_filter($all, fn (array $s): bool => ! in_array($s['en'], ['Bill lines', 'Journal'], true)));
    }
}
