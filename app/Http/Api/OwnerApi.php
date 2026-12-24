<?php

namespace App\Http\Api;

use App\Http\Middleware\Enter;
use App\Services\Admin;
use App\Services\Audit;
use App\Services\Deliveries;
use App\Services\Door;
use App\Services\Dues;
use App\Services\Export;
use App\Services\Import;
use App\Services\Links;
use App\Services\Messages;
use App\Services\Package;
use App\Services\Paper;
use App\Services\Platform;
use App\Services\Reports;
use App\Services\Training;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The owner: today, reports, people, branches, settings, and the data of the shop itself. */
final class OwnerApi
{
    public function today(): array
    {
        return Reports::today();
    }

    public function unusual(Request $r): array
    {
        return ['days' => $days = max(1, min(90, (int) $r->query('days', 7))), 'list' => Reports::unusual($days)];
    }

    // ------------------------------------------------------------------ reports

    public function reports(): array
    {
        $cost = Roles::may('cost');
        $sources = array_map(fn (array $s): array => ['bn' => $s[0], 'en' => $s[1], 'columns' => array_map(fn (array $c): array => ['bn' => $c[0], 'en' => $c[1], 'kind' => $c[2]], $cost ? $s[2] : array_diff_key($s[2], ['cost' => 1, 'profit' => 1]))], Reports::SOURCES);

        return ['list' => array_map(fn (array $x): array => ['bn' => $x[0], 'en' => $x[1]], array_filter(Reports::LIST, fn (string $k): bool => $k !== 'branches' || Shop::table('branches')->count() > 1, ARRAY_FILTER_USE_KEY)), 'sources' => $sources,
            'own' => Shop::table('saved_reports')->orderBy('name')->get()->map(fn (object $s): array => ['columns' => json_decode($s->columns, true), 'filters' => json_decode($s->filters ?? '{}', true)] + (array) $s)->all()];
    }

    public function report(Request $r, string $key): array|Response
    {
        [$from, $to] = RxApi::period($r, 30);

        return Paper::answer((string) $r->query('as'), $key, [Reports::make($key, $from, $to)], $r->query('lang') === 'en' ? 'en' : 'bn', true);
    }

    public function own(Request $r, int $id): array|Response
    {
        $s = Shop::get('saved_reports', $id);
        [$from, $to] = RxApi::period($r, ['day' => 1, 'week' => 7][$s->every] ?? 30);

        return Paper::answer((string) $r->query('as'), 'report', [Reports::own($s->source, json_decode($s->columns, true), $from, $to, json_decode($s->filters ?? '{}', true) ?: [], $s->name)], 'bn', true);
    }

    public function saveOwn(Request $r): array
    {
        if ($r->filled('id') && $r->boolean('drop')) {
            Shop::table('saved_reports')->where('id', Shop::get('saved_reports', $r->input('id'))->id)->delete();

            return ['ok' => true];
        }
        $name = trim((string) $r->input('name')) ?: throw new Fail('NO_NAME', 'রিপোর্টের নাম লিখুন।', 'Write a name for the report.');
        $columns = array_values(array_map('strval', (array) $r->input('columns')));
        // Made once here, so a wrong column shows now and not at night.
        Reports::own((string) $r->input('source'), $columns, Shop::day(), Shop::day(), (array) $r->input('filters'));

        return ['id' => Shop::insert('saved_reports', ['name' => mb_substr($name, 0, 100), 'source' => $r->input('source'), 'columns' => $columns, 'filters' => (array) $r->input('filters'), 'every' => in_array($r->input('every'), ['day', 'week', 'month'], true) ? $r->input('every') : null, 'on' => $r->input('on') === null ? null : max(0, min(31, (int) $r->input('on'))), 'staff_id' => Shop::staff()->id])];
    }

    // ------------------------------------------------------------------ people

    public function staff(): array
    {
        $money = Roles::may('staff');

        return ['staff' => Shop::table('staff')->orderByDesc('active')->orderBy('id')->get()->map(fn (object $s): array => ['id' => $s->id, 'name' => $s->name, 'phone' => $s->phone, 'roles' => json_decode($s->roles, true), 'branches' => json_decode($s->branches ?? 'null', true), 'pharmacist' => (bool) $s->pharmacist, 'registration_no' => $s->registration_no, 'discount_limit_bp' => $s->discount_limit_bp, 'sees_cost' => (bool) $s->sees_cost,
            'joined_on' => $s->joined_on, 'active' => (bool) $s->active, 'owner' => $s->account !== null, 'has_pin' => $s->pin !== null] + ($money ? ['salary' => $s->salary] : []))->all()];
    }

    public function saveStaff(Request $r): array
    {
        $old = $r->filled('id') ? Shop::get('staff', $r->input('id')) : null;
        $set = ['updated_at' => now()];
        if ($r->has('name') || $old === null) {
            $set['name'] = mb_substr(trim((string) $r->input('name')) ?: throw new Fail('NO_NAME', 'কর্মীর নাম লিখুন।', 'Write the name.'), 0, 100);
        }
        if ($r->has('roles') || $old === null) {
            $roles = array_values(array_intersect((array) $r->input('roles'), Roles::ALL));
            $roles !== [] || throw new Fail('NO_ROLE', 'কমপক্ষে একটি ভূমিকা বাছুন।', 'Choose at least one role.');
            // The owner is whoever has the account. Nobody else can be made one here, and the owner stays one.
            $old?->account !== null ? $roles = array_values(array_unique(['owner', ...$roles])) : (in_array('owner', $roles, true) && throw new Fail('BAD_ROLE', 'মালিক একজনই, যার অ্যাকাউন্টে প্যাকেজ আছে।', 'There is one owner, who holds the package.'));
            $set['roles'] = json_encode($roles);
        }
        foreach (['phone', 'registration_no', 'joined_on'] as $key) {
            $r->has($key) && $set[$key] = $r->input($key) ?: null;
        }
        foreach (['pharmacist', 'sees_cost'] as $key) {
            $r->has($key) && $set[$key] = $r->boolean($key);
        }
        if (($set['pharmacist'] ?? false) && blank($set['registration_no'] ?? $old->registration_no ?? null)) {
            throw new Fail('REGISTRATION', 'ফার্মাসিস্টের নিবন্ধন নম্বর লিখুন।', 'Write the registration number of the pharmacist.');
        }
        $r->has('salary') && $set['salary'] = max(0, (int) $r->input('salary'));
        $r->has('discount_limit_bp') && $set['discount_limit_bp'] = $r->input('discount_limit_bp') === null ? null : max(0, min(10000, (int) $r->input('discount_limit_bp')));
        if ($r->has('branches')) {
            $list = array_map(fn ($b): int => (int) Shop::get('branches', $b)->id, (array) $r->input('branches'));
            $set['branches'] = $list === [] ? null : json_encode($list);
        }
        if ($old === null) {
            Package::needLive();
            Package::room('staff', Shop::table('staff')->where('active', true)->count());
            $id = Shop::insert('staff', $set + ['created_at' => now()]);
            Audit::add('staff.add', 'staff', $id, null, ['name' => $set['name'], 'roles' => $roles]);
        } else {
            $id = (int) $old->id;
            Audit::update('staff', $id, $set, 'staff.save');
        }
        $r->filled('pin') && Door::setPin($id, (string) $r->input('pin'));

        return ['id' => $id];
    }

    /** Somebody left: the door shuts at once on every device. */
    public function leave(Request $r, int $id): array
    {
        $s = Shop::get('staff', $id);
        $s->account === null || throw new Fail('BAD_ROLE', 'মালিককে বন্ধ করা যায় না।', 'The owner cannot be shut out.');
        if ($r->boolean('back')) {
            Package::room('staff', Shop::table('staff')->where('active', true)->count());
            Shop::table('staff')->where('id', $id)->update(['active' => true, 'updated_at' => now()]);
            Audit::add('staff.back', 'staff', $id);
        } else {
            Shop::table('staff')->where('id', $id)->update(['active' => false, 'pin' => null, 'updated_at' => now()]);
            Door::shut($id);
            Audit::add('staff.leave', 'staff', $id);
        }

        return ['ok' => true];
    }

    public function duties(Request $r): array
    {
        [$from, $to] = RxApi::period($r, 7);

        return ['from' => $from, 'to' => $to, 'duties' => Shop::table('duties')->join('staff', 'staff.id', '=', 'duties.staff_id')->where('duties.branch_id', Shop::branch())->where('from_at', '>=', gmdate('Y-m-d H:i:s', strtotime("$from UTC") - \App\Domain\Calc::DHAKA))->where('from_at', '<', gmdate('Y-m-d H:i:s', strtotime("$to UTC") + 86400 - \App\Domain\Calc::DHAKA))->orderBy('from_at')->get(['duties.id', 'duties.staff_id', 'staff.name', 'duties.kind', 'duties.from_at', 'duties.to_at', 'duties.note'])->all()];
    }

    /** Leave, or a duty that somebody forgot to write. */
    public function saveDuty(Request $r): array
    {
        $kind = in_array($r->input('kind'), ['work', 'night', 'leave'], true) ? $r->input('kind') : 'leave';
        $time = function (string $key) use ($r): ?string {
            $t = strtotime((string) $r->input($key).' UTC');

            return $r->filled($key) && $t !== false ? gmdate('Y-m-d H:i:s', $t - \App\Domain\Calc::DHAKA) : null;
        };
        $from = $time('from') ?? throw new Fail('BAD_DATE', 'কবে থেকে লিখুন।', 'Write from when.');
        $id = Shop::insert('duties', ['branch_id' => Shop::branch(), 'staff_id' => Shop::get('staff', $r->input('staff_id'))->id, 'kind' => $kind, 'from_at' => $from, 'to_at' => $time('to') ?? $from, 'note' => mb_substr((string) $r->input('note'), 0, 200)]);
        Audit::add('duty.write', 'duties', $id, null, ['kind' => $kind, 'from' => $from]);

        return ['id' => $id];
    }

    public function history(Request $r): array
    {
        $rows = Shop::table('audits')->leftJoin('staff', 'staff.id', '=', 'audits.staff_id')->when($r->query('staff'), fn ($q) => $q->where('audits.staff_id', (int) $r->query('staff')))->when($r->query('action'), fn ($q) => $q->where('audits.action', 'like', addcslashes((string) $r->query('action'), '%_\\').'%'))->when($r->query('before'), fn ($q) => $q->where('audits.id', '<', (int) $r->query('before')))
            ->orderByDesc('audits.id')->limit(100)->get(['audits.id', 'audits.action', 'audits.subject', 'audits.subject_id', 'audits.before', 'audits.after', 'audits.reason', 'audits.own_approval', 'audits.at', 'staff.name as by']);

        return ['history' => $rows->map(fn (object $a): array => ['before' => json_decode($a->before ?? 'null', true), 'after' => json_decode($a->after ?? 'null', true)] + (array) $a)->all()];
    }

    // ------------------------------------------------------------------ the shop and its branches

    public function saveShop(Request $r): array
    {
        $set = ['updated_at' => now()];
        if ($r->has('name')) {
            $set['name'] = mb_substr(trim((string) $r->input('name')) ?: throw new Fail('NO_NAME', 'দোকানের নাম লিখুন।', 'Write the name of the shop.'), 0, 120);
        }
        $r->has('name_en') && $set['name_en'] = mb_substr((string) $r->input('name_en'), 0, 120) ?: null;
        if ($r->has('identity')) {
            $id = array_map(fn ($v): string => mb_substr(trim((string) $v), 0, 300), array_intersect_key((array) $r->input('identity'), array_flip(['address', 'phone', 'licence', 'pharmacist', 'registration', 'bin', 'foot'])));
            Links::claims($id['foot'] ?? '') && throw new Fail('CLAIM', 'রোগ সারানোর দাবি লেখা যাবে না, অনুমোদন লাগে (আইন ২০২৩, ধারা ৭১)।', 'A claim that something heals needs a permit (Act of 2023, section 71).');
            $set['identity'] = json_encode($id, JSON_UNESCAPED_UNICODE);
        }
        \Illuminate\Support\Facades\DB::table('shops')->where('id', Shop::id())->update($set);
        Audit::add('shop.save', 'shops', Shop::id(), null, array_diff_key($set, ['updated_at' => 1]));

        return ['ok' => true];
    }

    public function saveSettings(Request $r): array
    {
        $now = [];
        foreach (Shop::DEFAULTS as $key => $default) {
            if (! $r->has($key)) {
                continue;
            }
            $v = $r->input($key);
            $now[$key] = match (true) {
                is_bool($default) => filter_var($v, FILTER_VALIDATE_BOOL), is_int($default) => max(0, min(100000000, (int) $v)), is_array($default) => (array) $v,
                default => $v === null ? null : mb_substr((string) $v, 0, 100)
            };
        }
        if ($now['order_page'] ?? false) {
            Platform::needOn('order_page');
            Links::licence() || throw new Fail('LICENCE', 'আগে মেয়াদসহ ড্রাগ লাইসেন্সের নম্বর তুলুন। লাইসেন্স ছাড়া অনলাইনে ওষুধের অর্ডার নেওয়া যায় না (আইন ২০২৩, ধারা ১৪)।', 'First enter a drug licence that has not ended. Orders cannot be taken online without one (Act of 2023, section 14).');
            $now['order_slug'] = Shop::setting('order_slug') ?? Platform::slug(Shop::row()->name_en ?? '').'-'.Shop::id();
        }
        ($now['reader_on'] ?? false) && Platform::needOn('reader');
        if (($now['reader_on'] ?? false) && blank(config('pharmacy.reader'))) {
            throw new Fail('NOT_SET_UP', 'ছবি পড়ার সেবা সেট করা হয়নি।', 'The service that reads pictures is not set up.');
        }
        isset($now['closing_blind']) && $now['closing_blind'] = (bool) $now['closing_blind'];
        $before = array_combine(array_keys($now), array_map(Shop::setting(...), array_keys($now)));
        Shop::set($now);
        Audit::add('settings.save', 'shops', Shop::id(), $before, $now);

        return ['ok' => true];
    }

    /** Rules that stand in the settings with their source, for reading. */
    public function rules(): array
    {
        return ['laws' => \Illuminate\Support\Facades\DB::table('laws')->orderBy('key')->orderByDesc('starts')->get(['key', 'value', 'starts', 'source', 'confirmed', 'note'])->map(fn (object $l): array => ['value' => json_decode($l->value, true)] + (array) $l)->all(), 'support' => Shop::table('support_grants')->whereNull('ended_at')->where('until', '>', now())->value('until'), 'reader' => filled(config('pharmacy.reader')), 'plans' => \App\Services\Site::ready() ? \App\Services\Site::plansUrl() : null];
    }

    public function branches(): array
    {
        return ['branches' => Shop::table('branches')->orderBy('id')->get(['id', 'name', 'identity', 'active'])->map(fn (object $b): array => ['identity' => json_decode($b->identity ?? '{}')] + (array) $b)->all(), 'may' => Package::of()->allows];
    }

    public function saveBranch(Request $r): array
    {
        $name = mb_substr(trim((string) $r->input('name')) ?: throw new Fail('NO_NAME', 'শাখার নাম লিখুন।', 'Write the name of the branch.'), 0, 100);
        $identity = json_encode((object) array_intersect_key((array) $r->input('identity'), array_flip(['address', 'phone', 'licence'])), JSON_UNESCAPED_UNICODE);
        if ($r->filled('id')) {
            Audit::update('branches', (int) $r->input('id'), ['name' => $name, 'identity' => $identity], 'branch.save');

            return ['id' => (int) $r->input('id')];
        }
        Package::needLive();
        Package::room('branches', Shop::table('branches')->where('active', true)->count());
        $id = Door::makeBranch($name);
        Shop::table('branches')->where('id', $id)->update(['identity' => $identity]);
        Door::makeCounter($id, '১');
        Audit::add('branch.add', 'branches', $id, null, ['name' => $name]);

        return ['id' => $id];
    }

    // ------------------------------------------------------------------ data in and out

    public function import(Request $r): array
    {
        $file = $r->file('file') ?? throw new Fail('BAD_FILE', 'Excel বা CSV ফাইল বাছুন।', 'Choose an Excel or CSV file.');

        return Import::start((string) $r->input('kind'), $file->getRealPath(), $file->getClientOriginalName());
    }

    public function seeImport(Request $r, int $id): array
    {
        return Import::see($id, $r->has('columns') ? $r->only(['columns', 'bijoy']) : null);
    }

    public function runImport(int $id): array
    {
        Package::needLive();

        return Import::run($id);
    }

    public function undoImport(int $id): array
    {
        Import::undo($id);

        return ['ok' => true];
    }

    public function imports(): array
    {
        return ['imports' => Shop::table('imports')->join('staff', 'staff.id', '=', 'imports.staff_id')->whereIn('state', ['done', 'back'])->orderByDesc('imports.id')->limit(30)->get(['imports.id', 'imports.kind', 'imports.name', 'imports.state', 'imports.at', 'staff.name as by'])->all()];
    }

    /** F120. It asks for no package: the data belongs to the shop. */
    public function export(Request $r): Response
    {
        Audit::add('data.export', 'shops', Shop::id(), null, ['as' => $r->query('as')]);

        return Paper::answer($r->query('as') === 'pdf' ? 'pdf' : 'xlsx', 'data', $r->query('as') === 'pdf' ? Export::paper() : Export::all(), 'bn', true);
    }

    public function support(Request $r): array
    {
        return ['until' => Admin::grant($r->boolean('on'))];
    }

    // ------------------------------------------------------------------ practice

    public function practise(Request $r): JsonResponse
    {
        Platform::needOn('training');
        $token = Training::enter();
        [, , $app] = Enter::tokens($r);

        return DoorApi::withCookie(['ok' => true] + ($app ? ['login' => $token] : []), Enter::LOGIN, $token, Door::LOGIN_HOURS * 60);
    }

    /** Back to the PIN pad, or for the owner to the website that knows who they are. */
    public function stopPractise(Request $r): JsonResponse
    {
        Shop::row()->training_of !== null || throw Fail::flow('real', 'real');
        Shop::table('logins')->where('token', hash('sha256', (string) Enter::tokens($r)[0]))->delete();

        return response()->json(['ok' => true])->withoutCookie(Enter::LOGIN, DoorApi::path());
    }

    // ------------------------------------------------------------------ feedback, delivery, orders, messages

    public function feedback(): array
    {
        return ['feedback' => Shop::table('feedback')->leftJoin('bills', 'bills.id', '=', 'feedback.bill_id')->orderByRaw("feedback.state = 'open' desc")->orderByDesc('feedback.id')->limit(200)->get(['feedback.id', 'feedback.kind', 'feedback.text', 'feedback.solution', 'feedback.state', 'feedback.at', 'feedback.solved_at', 'bills.memo_no', 'feedback.bill_id'])->all()];
    }

    public function saveFeedback(Request $r): array
    {
        if ($r->filled('id')) {
            Roles::need('approve');
            $f = Shop::get('feedback', $r->input('id'));
            Shop::table('feedback')->where('id', $f->id)->update(['solution' => mb_substr(trim((string) $r->input('solution')) ?: throw new Fail('REASON', 'কী সমাধান হলো লিখুন।', 'Write how it was solved.'), 0, 2000), 'state' => 'solved', 'solved_at' => now(), 'staff_id' => Shop::staff()->id]);

            return ['id' => $f->id];
        }
        $text = trim((string) $r->input('text')) ?: throw new Fail('EMPTY', 'ক্রেতা কী বলেছেন লিখুন।', 'Write what the customer said.');
        $bill = $r->filled('memo') ? Shop::table('bills')->where('memo_no', strtoupper(trim((string) $r->input('memo'))))->value('id') ?? throw Fail::missing('bills') : null;

        return ['id' => Shop::insert('feedback', ['bill_id' => $bill, 'kind' => $r->input('kind') === 'complaint' ? 'complaint' : 'opinion', 'text' => mb_substr($text, 0, 2000), 'staff_id' => Shop::staff()->id, 'at' => now()])];
    }

    public function deliveries(): array
    {
        return ['deliveries' => Deliveries::list(false), 'riders' => Shop::table('staff')->where('active', true)->whereJsonContains('roles', 'rider')->get(['id', 'name'])->all(), 'requests' => Shop::setting('order_page') ? Links::requests() : null];
    }

    public function makeDelivery(Request $r): array
    {
        return ['id' => Deliveries::make($r->all())];
    }

    public function deliveryStep(Request $r, int $id): array
    {
        Deliveries::step($id, (string) $r->input('to'), $r->filled('rider') ? (int) $r->input('rider') : null, $r->input('note'));

        return ['ok' => true];
    }

    public function rides(): array
    {
        return ['deliveries' => Deliveries::list(true)];
    }

    public function answerRequest(Request $r, int $id): array
    {
        Links::answer($id, $r->filled('price') ? (int) $r->input('price') : null, (string) $r->input('answer'), $r->boolean('refuse'));

        return ['ok' => true];
    }

    /** The picture that came with an order of the order page. */
    public function requestPhoto(int $id): Response
    {
        Roles::need('rx');
        $file = Shop::get('files', Vault::openArray(Shop::get('requests', $id)->data)['file'] ?? 0);

        return response(\App\Services\Files::read($file), 200, ['Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The words for a share button, or a message that goes by itself where the channel is on. */
    public function message(Request $r): array
    {
        $kind = (string) $r->input('kind');
        $data = [];
        $phone = '';
        if ($r->filled('customer_id')) {
            $c = Shop::get('customers', $r->input('customer_id'));
            $phone = (string) Vault::open($c->phone);
            $data['amount'] = $c->balance;
        }
        if ($kind === 'memo') {
            $bill = Shop::get('bills', $r->input('bill_id'));
            $data['url'] = Platform::link('memo', (int) $bill->id, 30);
            $phone = $phone ?: (string) Vault::open(Shop::table('customers')->where('id', $bill->customer_id)->value('phone'));
        }
        $channel = (string) $r->input('channel', 'share');
        if ($channel === 'share') {
            Platform::channelOn('share') || throw Fail::missing('channels');

            return ['text' => Messages::text($kind, $data), 'phone' => $phone ?: null];
        }
        $phone !== '' || throw new Fail('BAD_PHONE', 'এই ক্রেতার ফোন নম্বর নেই।', 'This customer has no phone number.');

        return Messages::send($channel, $kind, $phone, $data, $r->input('uuid'));
    }

    /** One quiet reminder at a time: those whose dues are the oldest. */
    public function remind(Request $r): array
    {
        $c = Shop::get('customers', $r->input('customer_id'));

        return ['text' => Messages::text('due', ['amount' => $c->balance]), 'phone' => Vault::open($c->phone), 'ages' => Dues::of((int) $c->id)['ages']];
    }
}
