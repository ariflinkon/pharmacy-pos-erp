<?php

namespace Tests\Feature;

use App\Services\Books;
use App\Services\Buying;
use App\Services\Compliance;
use App\Services\Money;
use App\Services\Notices;
use App\Support\Shop;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Prescriptions, registers, papers, accounts, wages and reports (F033 to F049, F079 to F097, F111, F112). */
final class OfficeTest extends TestCase
{
    private function cash(): int
    {
        return (int) Shop::table('money_accounts')->where('kind', 'drawer')->value('id');
    }

    private function safe(): int
    {
        return (int) Shop::table('money_accounts')->where('kind', 'cash')->value('id');
    }

    public function test_a_prescription_goes_through_its_steps_and_not_past_the_pharmacist(): void
    {
        $p = $this->product(['schedule' => 'rx']);
        $this->batch($p, 100, '01/2028', 1000);
        $id = $this->as('seller', 'POST', 'prescriptions', $this->rx(['lines' => [['written' => 'Testol 500', 'qty' => 14]]]))->assertOk()->assertJsonPath('state', 'received')->json('id');
        $this->as('seller', 'POST', "prescriptions/$id/step", ['to' => 'matched'])->assertStatus(422)->assertJsonPath('error.code', 'RX_UNMATCHED');
        $line = $this->as('seller', 'GET', "prescriptions/$id")->json('lines.0.id');
        $this->as('seller', 'POST', "prescriptions/$id/lines", ['line' => $line, 'product_id' => $p])->assertOk()->assertJsonPath('lines.0.name', 'Testol');
        $this->as('seller', 'POST', "prescriptions/$id/step", ['to' => 'matched'])->assertOk();
        $this->as('seller', 'POST', "prescriptions/$id/step", ['to' => 'checked'])->assertForbidden();
        $this->as('pharmacist', 'POST', "prescriptions/$id/step", ['to' => 'checked'])->assertOk();
        $this->as('pharmacist', 'POST', "prescriptions/$id/step", ['to' => 'given'])->assertStatus(422);
        $this->as('seller', 'POST', "prescriptions/$id/step", ['to' => 'ready'])->assertOk();
        // Test 17: part of it now, and never more than what is left.
        $this->sale([['product_id' => $p, 'qty' => 10]], 1000, ['prescription_id' => $id], 'seller')->assertOk();
        $this->as('seller', 'GET', "prescriptions/$id")->assertJsonPath('state', 'part')->assertJsonPath('lines.0.given', 10);
        $this->sale([['product_id' => $p, 'qty' => 5]], 500, ['prescription_id' => $id], 'seller')->assertStatus(422)->assertJsonPath('error.code', 'RX_MORE');
        $this->sale([['product_id' => $p, 'qty' => 4]], 400, ['prescription_id' => $id], 'seller')->assertOk();
        $this->as('seller', 'GET', "prescriptions/$id")->assertJsonPath('state', 'given')->assertJsonPath('patient_name', 'রহিম');
        $this->assertSame([], $this->as('seller', 'GET', 'prescriptions')->json('prescriptions'));
        $this->assertCount(1, $this->as('seller', 'GET', 'prescriptions?all=1')->json('prescriptions'));
    }

    public function test_registers_come_as_a_sheet_a_pdf_and_excel(): void
    {
        $p = $this->product(['name' => 'Cinol', 'schedule' => 'controlled']);
        $this->batch($p, 100, '01/2028', 1000);
        $this->sale([['product_id' => $p, 'qty' => 6]], 600, ['rx' => $this->rx(['lines' => [['product_id' => $p, 'qty' => 6]]])], 'pharmacist')->assertOk();
        $sheet = $this->as('pharmacist', 'GET', 'registers/controlled')->assertOk()->json('sheets.0');
        $last = array_combine(array_column($sheet['columns'], 'key'), end($sheet['rows']));
        $this->assertSame([6, 94, 'রহিম', 'ডা. নমুনা (A-12345)'], [$last['out'], $last['balance'], $last['who'], $last['doctor']]);
        $this->as('seller', 'GET', 'registers/controlled')->assertForbidden();
        $this->assertStringStartsWith('%PDF', $this->as('pharmacist', 'GET', 'registers/controlled?as=pdf')->assertOk()->getContent());
        $this->assertStringStartsWith('PK', $this->as('pharmacist', 'GET', 'registers/controlled?as=xlsx')->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->as('pharmacist', 'GET', 'inspection')->assertOk()->getContent());
        $this->as('owner', 'GET', 'controlled')->assertOk()->assertJsonPath('products.0.qty', 94);
    }

    public function test_papers_duty_checklist_and_reaction(): void
    {
        $this->as('owner', 'POST', 'papers', ['kind' => 'drug', 'number' => 'DL-1', 'ends_on' => '2027-01-20'])->assertOk();
        Compliance::remindPapers();
        Compliance::remindPapers();
        $this->assertSame(1, Shop::table('notices')->where('key', 'like', 'paper:%')->count());
        $this->as('owner', 'GET', 'papers')->assertOk()->assertJsonPath('papers.0.days', 27)->assertJsonPath('ready.0.ok', true);
        $this->as('pharmacist', 'POST', 'duty', ['in' => true])->assertOk();
        $this->assertSame(1, $this->as('seller', 'GET', 'duty')->json('now.0.pharmacist'));
        $this->as('pharmacist', 'POST', 'duty', ['in' => false])->assertOk()->assertJsonPath('mine', null);
        $this->as('owner', 'POST', 'checklists/model_shop', ['answers' => ['fridge' => true, 'nonsense' => true]])->assertOk()->assertJsonMissing(['key' => 'nonsense']);
        $this->as('seller', 'POST', 'reactions', ['medicine' => 'Testol', 'what' => 'চুলকানি'])->assertForbidden();
        $id = $this->as('pharmacist', 'POST', 'reactions', ['medicine' => 'Testol', 'what' => 'চুলকানি', 'patient' => 'র.'])->assertOk()->json('id');
        $this->assertStringNotContainsString('চুলকানি', (string) Shop::table('reactions')->value('data'));
        $this->assertStringStartsWith('%PDF', $this->as('pharmacist', 'GET', "reactions/$id/pdf")->assertOk()->getContent());
    }

    /** Test 25: closing with less in the drawer needs a reason, and a locked month stays as it is. */
    public function test_25_a_day_and_a_month_are_closed(): void
    {
        $p = $this->product();
        $this->batch($p, 100, '01/2028', 1000);
        $this->sale([['product_id' => $p, 'qty' => 50]], 5000)->assertOk();
        $day = $this->as('owner', 'GET', 'day')->assertOk()->json();
        $drawer = collect($day['places'])->firstWhere('id', $this->cash());
        $this->assertSame(5000, $drawer['end']);
        $this->as('owner', 'POST', 'day/close', ['counted' => [['id' => $drawer['id'], 'counted' => 4800]]])->assertStatus(422)->assertJsonPath('error.code', 'REASON');
        $this->as('owner', 'POST', 'day/close', ['counted' => [['id' => $drawer['id'], 'counted' => 4800, 'reason' => 'খুচরা কম']]])->assertOk()->assertJsonPath('closed.lines.0.difference', -200);
        $this->as('owner', 'POST', 'day/close', ['counted' => []])->assertStatus(409);
        $this->assertSame(4800, (int) Shop::get('money_accounts', $this->cash())->balance);
        $this->as('owner', 'POST', 'months', ['month' => '2026-12', 'on' => true])->assertStatus(422);
        $this->travel(20)->days();
        $this->tokens = [];
        $this->as('accountant', 'POST', 'months', ['month' => '2026-12', 'on' => true])->assertOk();
        // An entry for a locked month stands on the first open day instead.
        $late = Books::tx(fn (): int => Books::post('capital', [['1000', 100, 'money' => $this->safe()], ['3000', -100]], day: '2026-12-30'));
        $this->assertSame('2027-01-01', Shop::get('journals', $late)->day);
        $this->as('accountant', 'POST', 'months', ['month' => '2026-12', 'on' => false, 'reason' => 'x'])->assertForbidden();
        $this->as('owner', 'POST', 'months', ['month' => '2026-12', 'on' => false])->assertStatus(422);
        $this->as('owner', 'POST', 'months', ['month' => '2026-12', 'on' => false, 'reason' => 'ভুল এন্ট্রি'])->assertOk();
        $this->assertBooks();
    }

    public function test_expenses_owner_money_statement_and_wages(): void
    {
        $this->as('owner', 'POST', 'owner-money', ['what' => 'capital', 'amount' => 5000000, 'money_account_id' => $this->safe()])->assertOk();
        $uuid = (string) Str::uuid();
        $spend = ['uuid' => $uuid, 'category' => 'rent', 'amount' => 800000, 'money_account_id' => $this->safe(), 'note' => 'ডিসেম্বর'];
        $x = $this->as('owner', 'POST', 'expenses', $spend)->assertOk()->json('id');
        $this->as('owner', 'POST', 'expenses', $spend)->assertOk()->assertJsonPath('id', $x);
        $this->as('owner', 'POST', 'expenses', ['uuid' => (string) Str::uuid(), 'amount' => 90000000] + $spend)->assertStatus(422);
        $this->as('owner', 'GET', 'expenses')->assertOk()->assertJsonCount(1, 'expenses');
        $this->as('cashier', 'GET', 'expenses')->assertOk()->assertJsonCount(0, 'expenses');
        $this->assertArrayNotHasKey('balance', $this->as('cashier', 'GET', 'accounts')->json('accounts.0'));
        $this->as('owner', 'POST', 'expenses/regular', ['category' => 'rent', 'amount' => 800000, 'day_of_month' => 5])->assertOk();
        Money::remindRegular();
        $this->assertSame(1, Shop::table('notices')->where('key', 'like', 'regular:%')->count());

        $bank = $this->as('owner', 'POST', 'accounts', ['kind' => 'bank', 'name' => 'নমুনা ব্যাংক'])->assertOk()->json('id');
        $this->as('owner', 'POST', 'accounts/move', ['from' => $this->safe(), 'to' => $bank, 'amount' => 1000000, 'charge' => 0])->assertOk();
        $csv = UploadedFile::fake()->createWithContent('st.csv', "Date,Details,Amount\n25/12/2026,Cash deposit,\"10,000.00\"\n26/12/2026,Service charge,-115.00\n");
        $this->post("/api/v1/accounts/$bank/statement", ['file' => $csv], $this->auth('owner'))->assertOk()->assertJson(['added' => 2, 'matched' => 1])->assertJsonPath('statement.0.amount', -11500);
        $this->enterShop($this->shop);
        $s = Shop::table('statement_lines')->whereNull('journal_line_id')->value('id');
        $this->as('owner', 'POST', 'accounts/match', ['statement' => $s, 'write' => true])->assertOk();
        $this->assertSame(988500, (int) Shop::get('money_accounts', $bank)->balance);

        $seller = $this->staff('seller');
        $this->as('owner', 'POST', 'staff', ['id' => $seller->id, 'salary' => 1200000])->assertOk();
        $this->as('owner', 'POST', 'wages/advance', ['staff_id' => $seller->id, 'amount' => 200000, 'money_account_id' => $this->safe()])->assertOk();
        $pay = ['staff_id' => $seller->id, 'month' => '2026-12', 'advance' => 200000, 'money_account_id' => $this->safe()];
        $this->as('owner', 'POST', 'wages', ['advance' => 300000] + $pay)->assertStatus(422);
        $this->as('owner', 'POST', 'wages', $pay)->assertOk()->assertJsonPath('paid', 1000000);
        $this->as('owner', 'POST', 'wages', $pay)->assertStatus(409);
        $this->as('manager', 'GET', 'wages')->assertForbidden();
        $this->assertArrayNotHasKey('salary', $this->as('manager', 'GET', 'staff')->json('staff.0'));
        $this->as('owner', 'POST', "expenses/$x/void", ['reason' => 'ভুল'])->assertOk();
        $profit = $this->as('owner', 'GET', 'profit?from=2026-12-01&to=2026-12-31')->assertOk()->json();
        $this->assertSame(-(1200000 + 11500), $profit['net']);
        $this->as('manager', 'GET', 'profit')->assertForbidden();
        $this->assertBooks();
    }

    public function test_the_ledger_balances_and_every_report_opens(): void
    {
        $p = $this->product();
        $b = $this->batch($p, 200, '01/2028', 1000, 700);
        $c = $this->as('owner', 'POST', 'customers', ['name' => 'করিম', 'phone' => '01712345678', 'credit_limit' => 1000000])->json('id');
        $bill = $this->sale([['product_id' => $p, 'qty' => 50]], 0, ['customer' => ['id' => $c], 'payments' => [['method' => 'due', 'amount' => 5000]]])->assertOk()->json('id');

        $s = $this->as('owner', 'POST', 'suppliers', ['name' => 'নমুনা ফার্মা'])->json('id');
        $this->as('owner', 'POST', 'before', ['who' => 'supplier', 'id' => $s, 'amount' => 700000, 'day' => '2026-11-01'])->assertOk();
        $this->assertSame(700000, Buying::owed($s));
        $this->as('owner', 'POST', 'before', ['who' => 'customer', 'id' => $c, 'amount' => 30000, 'day' => '2026-10-01'])->assertOk();
        $this->assertSame(35000, (int) Shop::get('customers', $c)->balance);
        $trial = $this->as('accountant', 'GET', 'ledger')->assertOk()->json('sheets.0');
        $this->assertSame($trial['total'][2], $trial['total'][3]);
        foreach (['pdf' => '%PDF', 'xlsx' => 'PK'] as $as => $head) {
            $this->assertStringStartsWith($head, $this->as('accountant', 'GET', "ledger?journal=1&as=$as")->assertOk()->getContent());
        }
        $list = $this->as('owner', 'GET', 'reports')->assertOk()->json();
        foreach (array_keys($list['list']) as $key) {
            $this->as('owner', 'GET', "reports/$key?from=2026-12-01&to=2026-12-24")->assertOk()->assertJsonStructure(['sheets' => [['columns', 'rows']]]);
        }
        $this->assertStringStartsWith('PK', $this->as('owner', 'GET', 'reports/'.array_key_first($list['list']).'?as=xlsx')->getContent());
        foreach ($list['sources'] as $source => $about) {
            $own = $this->as('owner', 'POST', 'own-reports', ['name' => "নিজের $source", 'source' => $source, 'columns' => array_slice(array_keys($about['columns']), 0, 4)])->assertOk()->json('id');
            $this->as('owner', 'GET', "own-reports/$own")->assertOk();
        }
        // Somebody who may not see cost finds no such column anywhere.
        $seen = json_encode($this->as('manager', 'GET', 'reports')->json('sources'));
        $this->assertStringNotContainsString('"cost"', $seen);
        $this->as('manager', 'POST', 'own-reports', ['name' => 'x', 'source' => 'sales', 'columns' => ['cost']])->assertStatus(422);
        $this->assertStringStartsWith('%PDF', $this->as('owner', 'GET', "customers/$c/monthly")->assertOk()->getContent());
        $this->assertStringStartsWith('%PDF', $this->as('owner', 'GET', "bills/$bill/challan")->assertOk()->getContent());
        $this->as('owner', 'GET', 'today')->assertOk()->assertJsonPath('sales', 5000)->assertJsonPath('due_today', 5000)->assertJsonPath('profit.gross', 1500);
        $this->as('manager', 'GET', 'today')->assertOk()->assertJsonPath('profit', null);
        $this->as('owner', 'GET', 'unusual?days=30')->assertOk();
        $this->assertBooks();
        $this->assertNotNull($b);
        $this->assertIsArray(Notices::mine());
    }

    /** @return array<string, string> */
    private function auth(string $role): array
    {
        $this->as($role, 'GET', 'me');
        $id = $role === 'owner' ? Shop::staff()->id : $this->staff($role)->id;

        return ['Authorization' => 'Bearer '.$this->tokens[$role.$id].'.'.$this->deviceToken, 'Accept' => 'application/json'];
    }
}
