<?php

use App\Http\Api\AdminApi;
use App\Http\Api\BooksApi;
use App\Http\Api\BuyApi;
use App\Http\Api\DoorApi;
use App\Http\Api\LocalApi;
use App\Http\Api\OwnerApi;
use App\Http\Api\PeopleApi;
use App\Http\Api\ProductApi;
use App\Http\Api\RxApi;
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
    Route::post('purchases/read', [BuyApi::class, 'read']);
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

// ---------------------------------------------------------------------- prescriptions, registers, papers
$may('rx')->group(function (): void {
    Route::get('prescriptions', [RxApi::class, 'queue']);
    Route::post('prescriptions', [RxApi::class, 'make']);
    Route::get('prescriptions/{id}', [RxApi::class, 'show'])->whereNumber('id');
    Route::post('prescriptions/{id}/lines', [RxApi::class, 'line'])->whereNumber('id');
    Route::post('prescriptions/{id}/step', [RxApi::class, 'step'])->whereNumber('id');                // checking it is for the pharmacist: Rx::step
    Route::post('prescriptions/{id}/read', [RxApi::class, 'read'])->whereNumber('id');
    Route::get('doctors', [RxApi::class, 'doctors']);
    Route::get('photos', [RxApi::class, 'photos']);
    Route::post('bills/{id}/counsel', [RxApi::class, 'counsel'])->whereNumber('id');
    Route::get('services', [RxApi::class, 'services']);
    Route::post('services/{line}', [RxApi::class, 'service'])->whereNumber('line');
    Route::get('reactions', [RxApi::class, 'reactions']);
    Route::post('reactions', [RxApi::class, 'reaction']);
    Route::get('reactions/{id}/pdf', [RxApi::class, 'reactionPdf'])->whereNumber('id');
});
$may('register.see')->group(function (): void {
    Route::get('registers/{book}', [RxApi::class, 'register']);
    Route::get('controlled', [RxApi::class, 'controlled']);
});
$may('papers')->group(function (): void {
    Route::get('papers', [RxApi::class, 'papers']);
    Route::post('papers', [RxApi::class, 'savePaper']);
    Route::get('inspection', [RxApi::class, 'inspection']);
    Route::get('checklists/{kind}', [RxApi::class, 'checklist']);
    Route::post('checklists/{kind}', [RxApi::class, 'saveChecklist']);
});
$may('any')->group(function (): void {
    Route::get('duty', [RxApi::class, 'duty']);
    Route::post('duty', [RxApi::class, 'clock']);
    Route::post('links', [RxApi::class, 'link']);                                                     // each kind asks for its own right
    Route::post('training/enter', [OwnerApi::class, 'practise']);
    Route::post('training/leave', [OwnerApi::class, 'stopPractise']);
});

// ---------------------------------------------------------------------- accounts
$may('spend')->group(function (): void {
    Route::get('accounts', [BooksApi::class, 'accounts']);
    Route::get('expenses', [BooksApi::class, 'expenses']);
    Route::post('expenses', [BooksApi::class, 'spend']);
});
$may('books.see')->group(function (): void {
    Route::get('accounts/{id}/lines', [BooksApi::class, 'lines'])->whereNumber('id');
    Route::get('accounts/{id}/unmatched', [BooksApi::class, 'unmatched'])->whereNumber('id');
    Route::get('day', [BooksApi::class, 'day']);
    Route::post('day/close', [BooksApi::class, 'closeDay']);
    Route::get('months', [BooksApi::class, 'months']);
    Route::get('profit', [BooksApi::class, 'profit']);
    Route::get('ledger', [BooksApi::class, 'ledger']);
});
$may('books')->group(function (): void {
    Route::post('accounts', [BooksApi::class, 'saveAccount']);
    Route::post('accounts/move', [BooksApi::class, 'move']);
    Route::post('accounts/{id}/statement', [BooksApi::class, 'statement'])->whereNumber('id');
    Route::post('accounts/match', [BooksApi::class, 'match']);
    Route::post('expenses/regular', [BooksApi::class, 'regular']);
    Route::post('expenses/{id}/void', [BooksApi::class, 'unspend'])->whereNumber('id');
    Route::post('owner-money', [BooksApi::class, 'owner']);
    Route::post('before', [BooksApi::class, 'before']);
    Route::post('months', [BooksApi::class, 'lock']);
    Route::get('wages', [BooksApi::class, 'wages']);
    Route::post('wages', [BooksApi::class, 'payWage']);
    Route::post('wages/advance', [BooksApi::class, 'advance']);
});
$may('bills')->group(function (): void {
    Route::get('customers/{id}/monthly', [BooksApi::class, 'monthly'])->whereNumber('id');
    Route::get('bills/{id}/challan', [BooksApi::class, 'challan'])->whereNumber('id');
});

// ---------------------------------------------------------------------- the owner
$may('today')->get('today', [OwnerApi::class, 'today']);
$may('reports')->group(function (): void {
    Route::get('reports', [OwnerApi::class, 'reports']);
    Route::get('reports/{key}', [OwnerApi::class, 'report'])->where('key', '[a-z_]+');
    Route::get('own-reports/{id}', [OwnerApi::class, 'own'])->whereNumber('id');
    Route::post('own-reports', [OwnerApi::class, 'saveOwn']);
});
$may('staff.see')->group(function (): void {
    Route::get('unusual', [OwnerApi::class, 'unusual']);
    Route::get('staff', [OwnerApi::class, 'staff']);
    Route::get('duties', [OwnerApi::class, 'duties']);
    Route::post('duties', [OwnerApi::class, 'saveDuty']);
    Route::get('history', [OwnerApi::class, 'history']);
});
$may('staff')->group(function (): void {
    Route::post('staff', [OwnerApi::class, 'saveStaff']);
    Route::post('staff/{id}/leave', [OwnerApi::class, 'leave'])->whereNumber('id');
});
$may('settings')->group(function (): void {
    Route::post('shop', [OwnerApi::class, 'saveShop']);
    Route::post('settings', [OwnerApi::class, 'saveSettings']);
    Route::get('rules', [OwnerApi::class, 'rules']);
    Route::get('branches', [OwnerApi::class, 'branches']);
    Route::post('branches', [OwnerApi::class, 'saveBranch']);
    Route::post('support', [OwnerApi::class, 'support']);
});
$may('import')->group(function (): void {
    Route::get('imports', [OwnerApi::class, 'imports']);
    Route::post('imports', [OwnerApi::class, 'import']);
    Route::post('imports/{id}/look', [OwnerApi::class, 'seeImport'])->whereNumber('id');
    Route::post('imports/{id}/run', [OwnerApi::class, 'runImport'])->whereNumber('id');
    Route::post('imports/{id}/undo', [OwnerApi::class, 'undoImport'])->whereNumber('id');
});
$may('export')->get('export', [OwnerApi::class, 'export']);
$may('undo.ask')->group(function (): void {
    Route::get('feedback', [OwnerApi::class, 'feedback']);
    Route::post('feedback', [OwnerApi::class, 'saveFeedback']);
});
$may('deliver')->group(function (): void {
    Route::get('deliveries', [OwnerApi::class, 'deliveries']);
    Route::post('deliveries', [OwnerApi::class, 'makeDelivery']);
    Route::post('requests/{id}', [OwnerApi::class, 'answerRequest'])->whereNumber('id');
    Route::get('requests/{id}/photo', [OwnerApi::class, 'requestPhoto'])->whereNumber('id');
});
$may('any')->post('deliveries/{id}/step', [OwnerApi::class, 'deliveryStep'])->whereNumber('id');      // a rider only with their own: Deliveries::step
$may('ride')->get('rides', [OwnerApi::class, 'rides']);
$may('customers')->post('messages', [OwnerApi::class, 'message']);

// ---------------------------------------------------------------------- the super admin
Route::prefix('admin')->middleware('admin')->group(function (): void {
    Route::get('overview', [AdminApi::class, 'overview']);
    Route::post('out', [AdminApi::class, 'out']);
    Route::get('shops', [AdminApi::class, 'shops']);
    Route::get('shops/{id}/support', [AdminApi::class, 'support'])->whereNumber('id');
    Route::get('medicines', [AdminApi::class, 'medicines']);
    Route::post('medicines/import', [AdminApi::class, 'import']);
    Route::post('medicines/{id}', [AdminApi::class, 'saveMedicine'])->whereNumber('id');
    Route::post('medicines/{id}/price', [AdminApi::class, 'price'])->whereNumber('id');
    Route::get('asked', [AdminApi::class, 'asked']);
    Route::post('asked/{id}', [AdminApi::class, 'answer'])->whereNumber('id');
    Route::get('rules', [AdminApi::class, 'rules']);
    Route::post('safety', [AdminApi::class, 'safety']);
    Route::post('lookalikes', [AdminApi::class, 'lookalike']);
    Route::post('laws', [AdminApi::class, 'law']);
    Route::get('look', [AdminApi::class, 'look']);
    Route::post('brand', [AdminApi::class, 'saveBrand']);
    Route::post('channels', [AdminApi::class, 'saveChannels']);
    Route::post('switches', [AdminApi::class, 'saveSwitch']);
    Route::post('news', [AdminApi::class, 'news']);
});
if (app()->environment('local')) {
    Route::get('local/doors', [LocalApi::class, 'doors']);
    Route::post('local/enter', [LocalApi::class, 'enter']);
    Route::post('local/admin', [LocalApi::class, 'admin']);
}
