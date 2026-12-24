<?php

use App\Http\Api\BuyApi;
use App\Http\Api\DoorApi;
use App\Http\Api\PeopleApi;
use App\Http\Api\ProductApi;
use App\Http\Api\SaleApi;
use App\Http\Api\StockApi;
use App\Http\Api\SyncApi;
use Illuminate\Support\Facades\Route;

/*
| Every address names the right it needs (App\Support\Roles). tests/Feature/IsolationTest refuses one without.
| Before signing in there are only three: the brand and names for the PIN pad, a PIN, and pairing a device.
*/
Route::get('boot', [DoorApi::class, 'boot']);
Route::post('pin', [DoorApi::class, 'pin'])->middleware('throttle:30,1');
Route::post('pair', [DoorApi::class, 'pair'])->middleware('throttle:10,1');

$may = fn (string $right) => Route::middleware("enter:$right");

$may('any')->group(function (): void {
    Route::get('me', [DoorApi::class, 'me']);
    Route::post('out', [DoorApi::class, 'out']);
    Route::get('sync/pull', [SyncApi::class, 'pull']);
    Route::get('sync/medicines', [SyncApi::class, 'medicines']);
    Route::post('sync/push', [SyncApi::class, 'push']);
    Route::get('approvals/{id}', [SaleApi::class, 'approval'])->whereNumber('id');
    Route::post('approvals', [SaleApi::class, 'ask']);
});
$may('settings')->group(function (): void {
    Route::post('devices/here', [DoorApi::class, 'pairHere']);
    Route::post('devices/code', [DoorApi::class, 'pairCode']);
    Route::get('devices', [DoorApi::class, 'devices']);
    Route::delete('devices/{id}', [DoorApi::class, 'dropDevice'])->whereNumber('id');
    Route::post('counters', [DoorApi::class, 'addCounter']);
});
$may('sell')->group(function (): void {
    Route::get('sync/rules', [SyncApi::class, 'rules']);
    Route::post('sales', [SaleApi::class, 'sell']);
    Route::post('sales/check', [SaleApi::class, 'check']);
    Route::post('sales/token', [SaleApi::class, 'token']);
    Route::post('wants', [SaleApi::class, 'want']);
});
$may('pay')->group(function (): void {
    Route::post('sales/pay', [SaleApi::class, 'pay']);               // the cash desk finishes a bill that a seller made
    Route::get('waiting', [SaleApi::class, 'waiting']);
    Route::get('waiting/{uuid}', [SaleApi::class, 'draft']);
    Route::delete('waiting/{uuid}', [SaleApi::class, 'dropDraft']);
    Route::post('bills/{id}/give', [SaleApi::class, 'give'])->whereNumber('id');
    Route::post('dues', [SaleApi::class, 'due']);
    Route::get('shift', [SaleApi::class, 'shift']);
    Route::post('shift', [SaleApi::class, 'openShift']);
    Route::post('shift/{id}/close', [SaleApi::class, 'closeShift'])->whereNumber('id');
    Route::post('drawer', [SaleApi::class, 'drawer']);
});
$may('bills')->group(function (): void {
    Route::get('bills', [SaleApi::class, 'bills']);
    Route::get('bills/{id}', [SaleApi::class, 'show'])->whereNumber('id');
    Route::get('bills/{id}/again', [SaleApi::class, 'again'])->whereNumber('id');
    Route::post('bills/{id}/printed', [SaleApi::class, 'printed'])->whereNumber('id');
});
$may('undo.ask')->group(fn () => Route::post('returns', [SaleApi::class, 'back']));
$may('approve')->group(function (): void {
    Route::get('approvals', [SaleApi::class, 'approvals']);
    Route::post('approvals/{id}/decide', [SaleApi::class, 'decide'])->whereNumber('id');
});
$may('stock.see')->group(function (): void {
    Route::get('products', [ProductApi::class, 'list']);
    Route::get('products/{id}', [ProductApi::class, 'show'])->whereNumber('id');
    Route::get('products/{id}/same', [ProductApi::class, 'same'])->whereNumber('id');
    Route::get('products/{id}/elsewhere', [ProductApi::class, 'elsewhere'])->whereNumber('id');
    Route::get('shelves', [ProductApi::class, 'shelves']);
    Route::get('wants', [SaleApi::class, 'wants']);
    Route::get('wants/people', [SaleApi::class, 'wantPeople']);
});
$may('stock.count')->group(function (): void {
    Route::post('products', [ProductApi::class, 'make']);
    Route::post('products/{id}/codes', [ProductApi::class, 'learn'])->whereNumber('id');
    Route::post('products/{id}/code', [ProductApi::class, 'ownCode'])->whereNumber('id');
    Route::post('products/{id}/opening', [ProductApi::class, 'opening'])->whereNumber('id');
});
$may('stock')->group(function (): void {
    Route::patch('products/{id}', [ProductApi::class, 'save'])->whereNumber('id');
    Route::post('products/{id}/shelves', [ProductApi::class, 'place'])->whereNumber('id');
    Route::post('shelves', [ProductApi::class, 'saveShelf']);
    Route::delete('shelves/{id}', [ProductApi::class, 'dropShelf'])->whereNumber('id');
    Route::post('wants/state', [SaleApi::class, 'wantState']);
    Route::get('shortages', [SaleApi::class, 'shortages']);
    Route::post('shortages/{id}', [SaleApi::class, 'settleShortage'])->whereNumber('id');
});
$may('customers')->group(function (): void {
    Route::get('customers', [PeopleApi::class, 'find']);
    Route::post('customers', [PeopleApi::class, 'make']);
    Route::get('customers/dues', [PeopleApi::class, 'dues']);
    Route::get('customers/{id}', [PeopleApi::class, 'show'])->whereNumber('id');
    Route::patch('customers/{id}', [PeopleApi::class, 'save'])->whereNumber('id');
    Route::post('customers/{id}/patients', [PeopleApi::class, 'makePatient'])->whereNumber('id');
    Route::get('patients/{id}', [PeopleApi::class, 'patient'])->whereNumber('id');
    Route::patch('patients/{id}', [PeopleApi::class, 'savePatient'])->whereNumber('id');
    Route::get('groups', [PeopleApi::class, 'groups']);
    Route::get('refills', [PeopleApi::class, 'refills']);
    Route::patch('refills/{id}', [PeopleApi::class, 'saveRefill'])->whereNumber('id');
});
$may('approve')->group(function (): void {
    Route::delete('patients/{id}', [PeopleApi::class, 'erasePatient'])->whereNumber('id');
    Route::get('patients/{id}/views', [PeopleApi::class, 'views'])->whereNumber('id');
    Route::post('groups', [PeopleApi::class, 'saveGroup']);
    Route::get('discounts', [ProductApi::class, 'discounts']);
    Route::post('discounts', [ProductApi::class, 'saveDiscount']);
});

// ---------------------------------------------------------------------- stock, expiry and what leaves without a sale
$may('any')->group(function (): void {
    Route::get('notices', fn () => ['notices' => App\Services\Notices::mine()]);
    Route::post('files/{subject}/{id}', [StockApi::class, 'keepFile'])->whereNumber('id');       // each kind of file asks for its own right
    Route::get('files/{id}', [StockApi::class, 'file'])->whereNumber('id');
    Route::delete('files/{id}', [StockApi::class, 'dropFile'])->whereNumber('id');
});
$may('stock.see')->group(function (): void {
    Route::get('stock/expiry', [StockApi::class, 'expiry']);
    Route::get('stock/held', [StockApi::class, 'held']);
    Route::get('stock/slow', [StockApi::class, 'slow']);
    Route::get('stock/prices', [StockApi::class, 'prices']);
    Route::get('products/{id}/moves', [StockApi::class, 'moves'])->whereNumber('id');
    Route::get('recalls', [StockApi::class, 'recalls']);
    Route::get('transfers', [StockApi::class, 'transfers']);
    Route::get('transfers/{id}', [StockApi::class, 'transfer'])->whereNumber('id');
    Route::post('transfers', [StockApi::class, 'makeTransfer']);                                 // asking for a strip from another branch starts at the counter
    Route::get('claims', [StockApi::class, 'claims']);
    Route::get('claims/{id}', [StockApi::class, 'claim'])->whereNumber('id');
    Route::get('destructions', [StockApi::class, 'destroyed']);
    Route::get('cold', [StockApi::class, 'cold']);
});
$may('stock.count')->group(function (): void {
    Route::get('counts', [StockApi::class, 'counts']);
    Route::post('counts', [StockApi::class, 'startCount']);
    Route::get('counts/{id}', [StockApi::class, 'count'])->whereNumber('id');
    Route::post('counts/{id}', [StockApi::class, 'putCount'])->whereNumber('id');
    Route::post('counts/{id}/finish', [StockApi::class, 'finishCount'])->whereNumber('id');
    Route::post('cold', [StockApi::class, 'temperature']);
    Route::post('outages', [StockApi::class, 'outage']);
});
$may('stock')->group(function (): void {
    Route::post('stock/first', [StockApi::class, 'first']);
    Route::post('stock/adjust', [StockApi::class, 'adjust']);
    Route::post('batches/{id}/hold', [StockApi::class, 'hold'])->whereNumber('id');
    Route::post('claims', [StockApi::class, 'makeClaim']);
    Route::post('claims/{id}', [StockApi::class, 'claimStep'])->whereNumber('id');
    Route::post('destructions', [StockApi::class, 'destroy']);
    Route::post('cold/decision', [StockApi::class, 'coldDecision']);
    Route::post('recalls', [StockApi::class, 'recall']);
    Route::get('recalls/{id}', [StockApi::class, 'recalled'])->whereNumber('id');
    Route::post('transfers/{id}', [StockApi::class, 'transferStep'])->whereNumber('id');
    Route::post('stock/reprice', [StockApi::class, 'reprice']);
});

// ---------------------------------------------------------------------- buying
$may('stock.see')->group(fn () => Route::get('suppliers', [BuyApi::class, 'suppliers']));
$may('buy.see')->group(function (): void {
    Route::get('suppliers/{id}', [BuyApi::class, 'supplier'])->whereNumber('id');
    Route::get('tobuy', [BuyApi::class, 'toBuy']);
    Route::get('orders', [BuyApi::class, 'orders']);
    Route::get('orders/{id}', [BuyApi::class, 'order'])->whereNumber('id');
    Route::get('purchases', [BuyApi::class, 'purchases']);
    Route::get('purchases/{id}', [BuyApi::class, 'purchase'])->whereNumber('id');
});
$may('buy')->group(function (): void {
    Route::post('suppliers', [BuyApi::class, 'saveSupplier']);
    Route::post('orders', [BuyApi::class, 'saveOrder']);
    Route::post('orders/{id}/step', [BuyApi::class, 'orderStep'])->whereNumber('id');
    Route::post('orders/{id}/link', [BuyApi::class, 'orderLink'])->whereNumber('id');
    Route::post('purchases/look', [BuyApi::class, 'look']);
    Route::post('purchases', [BuyApi::class, 'take']);
    Route::post('purchases/quick', [BuyApi::class, 'quick']);
    Route::post('purchases/back', [BuyApi::class, 'back']);
    Route::post('offers', [BuyApi::class, 'offers']);
});
$may('supplier.pay')->group(function (): void {
    Route::get('debts', [BuyApi::class, 'debts']);
    Route::post('debts/pay', [BuyApi::class, 'pay']);
    Route::post('cheques/{id}', [BuyApi::class, 'cheque'])->whereNumber('id');
});
