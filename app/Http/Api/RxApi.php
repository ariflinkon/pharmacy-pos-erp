<?php

namespace App\Http\Api;

use App\Services\Audit;
use App\Services\Books;
use App\Services\Compliance;
use App\Services\Files;
use App\Services\Links;
use App\Services\Paper;
use App\Services\People;
use App\Services\Reader;
use App\Services\Rx;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Prescriptions, registers, papers and who is on duty. */
final class RxApi
{
    public function queue(Request $r): array
    {
        $all = $r->query('all') === '1';
        $rows = Shop::table('prescriptions')->where('branch_id', Shop::branch())->when(! $all, fn ($q) => $q->whereNotIn('state', ['given', 'refused']))->when($r->query('patient'), fn ($q) => $q->where('patient_id', (int) $r->query('patient')))->orderByDesc('id')->limit(200)->get(['id', 'state', 'state_note', 'patient_name', 'doctor_name', 'written_on', 'created_at', 'updated_at']);
        $counts = Shop::table('prescription_lines')->whereIn('prescription_id', $rows->pluck('id'))->groupBy('prescription_id')->selectRaw('prescription_id, count(*) as n, sum(greatest(qty - given, 0)) as `left`')->get()->keyBy('prescription_id');

        return ['prescriptions' => $rows->map(fn (object $p): array => ['patient_name' => Vault::open($p->patient_name), 'lines' => (int) ($counts[$p->id]->n ?? 0), 'left' => (int) ($counts[$p->id]->left ?? 0)] + (array) $p)->all()];
    }

    public function show(int $id): array
    {
        $p = Shop::get('prescriptions', $id);
        $p->patient_id === null || People::seen((int) $p->patient_id, 'prescription');

        return ['patient_name' => Vault::open($p->patient_name), 'next' => Rx::FLOW[$p->state],
            'lines' => Shop::table('prescription_lines')->leftJoin('products', 'products.id', '=', 'prescription_lines.product_id')->where('prescription_id', $id)->orderBy('prescription_lines.id')->get(['prescription_lines.*', 'products.name', 'products.strength', 'products.form', 'products.schedule', 'products.cold', 'products.strip_size', 'products.box_size', 'products.generic'])->all(),
            'steps' => Shop::table('prescription_steps')->join('staff', 'staff.id', '=', 'prescription_steps.staff_id')->where('prescription_id', $id)->orderBy('prescription_steps.id')->get(['prescription_steps.from', 'prescription_steps.to', 'prescription_steps.note', 'prescription_steps.at', 'staff.name as by'])->all(),
            'files' => Files::of('prescription', $id)] + (array) $p;
    }

    public function make(Request $r): array
    {
        $id = Books::tx(function () use ($r): int {
            $id = Rx::make($r->only(['doctor', 'bmdc', 'doctor_place', 'date', 'patient', 'patient_id', 'customer_id', 'lines']));
            Links::attach($id, array_map('intval', (array) $r->input('files')));

            return $id;
        });

        return $this->show($id);
    }

    /** Matching a written line with a medicine of the shop, or correcting what was read. */
    public function line(Request $r, int $id): array
    {
        Books::tx(function () use ($r, $id): void {
            $rx = Shop::get('prescriptions', $id, true);
            in_array($rx->state, ['received', 'matched', 'asked'], true) || throw Fail::flow($rx->state, 'matched');
            if (! $r->filled('line')) {
                Rx::line($id, $r->all());
            } else {
                $line = Shop::table('prescription_lines')->where(['prescription_id' => $id, 'id' => (int) $r->input('line')])->first() ?? throw Fail::missing('prescription_lines');
                if ($r->boolean('drop')) {
                    $line->given === 0 || throw Fail::flow('given', 'dropped');
                    Shop::table('prescription_lines')->where('id', $line->id)->delete();
                } else {
                    $set = array_intersect_key($r->all(), array_flip(['dose', 'meal', 'days']));
                    $r->has('product_id') && $set['product_id'] = $r->input('product_id') ? Shop::get('products', $r->input('product_id'))->id : null;
                    $r->filled('qty') && $set['qty'] = max(1, (int) $line->given, (int) $r->input('qty'));
                    $set === [] || Shop::table('prescription_lines')->where('id', $line->id)->update($set);
                }
            }
            // A change after the check has to be checked again.
            Audit::add('rx.line', 'prescriptions', $id, null, ['line' => $r->input('line'), 'product_id' => $r->input('product_id')]);
        });

        return $this->show($id);
    }

    /** F042: what the picture may say. Each line is offered and has to be accepted by a person. */
    public function read(int $id): array
    {
        Shop::get('prescriptions', $id);
        $file = Shop::table('files')->where(['subject' => 'prescription', 'subject_id' => $id])->orderByDesc('id')->first() ?? throw new Fail('BAD_FILE', 'আগে প্রেসক্রিপশনের ছবি যোগ করুন।', 'First add a picture of the prescription.');
        Audit::add('rx.read', 'prescriptions', $id);

        return ['lines' => Reader::picture('prescription', Files::read($file), (string) $file->mime)];
    }

    public function step(Request $r, int $id): array
    {
        in_array($r->input('to'), ['part', 'given'], true) && throw new Fail('AT_COUNTER', 'ওষুধ দেওয়া হয় কাউন্টারে বিল করে।', 'Medicine is given at the counter with a bill.');
        Books::tx(fn () => Rx::step($id, (string) $r->input('to'), $r->input('note')));

        return $this->show($id);
    }

    public function doctors(Request $r): array
    {
        $find = addcslashes(trim((string) $r->query('q')), '%_\\');

        return ['doctors' => Shop::table('doctors')->where(fn ($q) => $q->where('name', 'like', "%$find%")->orWhere('bmdc', 'like', "$find%"))->orderBy('name')->limit(20)->get(['id', 'name', 'bmdc', 'place'])->all()];
    }

    /** Pictures that the phone has sent for the bill on this screen (F034). */
    public function photos(Request $r): array
    {
        return ['files' => Links::photos((string) $r->query('key'))];
    }

    public function link(Request $r): array
    {
        Roles::need(match ($r->input('kind')) { 'camera' => 'rx', 'sensor' => 'settings', default => 'bills' });

        return Links::make($r->all());
    }

    public function counsel(Request $r, int $id): array
    {
        Shop::get('bills', $id);
        Shop::insert('counsels', ['bill_id' => $id, 'topic' => mb_substr((string) $r->input('topic'), 0, 30), 'staff_id' => Shop::staff()->id, 'at' => now()]);

        return ['ok' => true];
    }

    /** What the blood pressure or sugar was (F029). Health, so it is locked. */
    public function service(Request $r, int $line): array
    {
        $s = Shop::table('services')->where('bill_line_id', $line)->first() ?? throw Fail::missing('services');
        Shop::table('services')->where('id', $s->id)->update(['result' => Vault::lock(mb_substr((string) $r->input('result'), 0, 200)), 'staff_id' => Shop::staff()->id]);

        return ['ok' => true];
    }

    public function services(): array
    {
        return ['services' => Shop::table('services')->join('products', 'products.id', '=', 'services.product_id')->join('staff', 'staff.id', '=', 'services.staff_id')->leftJoin('bill_lines', 'bill_lines.id', '=', 'services.bill_line_id')->leftJoin('bills', 'bills.id', '=', 'bill_lines.bill_id')->orderByDesc('services.id')->limit(100)->get(['services.bill_line_id', 'products.name', 'staff.name as by', 'services.result', 'services.at', 'bills.memo_no', 'bill_lines.net'])
            ->map(fn (object $s): array => ['result' => Vault::open($s->result)] + (array) $s)->all()];
    }

    // ------------------------------------------------------------------ registers and papers

    /** @return array{0: string, 1: string} */
    public static function period(Request $r, int $days = 30): array
    {
        $day = fn (string $key, string $else): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->query($key)) ? (string) $r->query($key) : $else;
        $to = $day('to', Shop::day());
        $from = $day('from', \App\Domain\Calc::addDays($to, -$days + 1));
        $from <= $to || throw new Fail('BAD_DATE', 'শুরুর তারিখ শেষের আগে হবে।', 'The first day must come before the last.');

        return [$from, $to];
    }

    public function register(Request $r, string $book): array|Response
    {
        [$from, $to] = self::period($r);

        return Paper::answer((string) $r->query('as'), "register-$book", [Compliance::register($book, $from, $to, $r->query('product') ? (int) $r->query('product') : null)], $r->query('lang') === 'en' ? 'en' : 'bn', true);
    }

    public function controlled(): array
    {
        $rows = Shop::table('products')->where('schedule', 'controlled')->leftJoin('stock', fn ($j) => $j->on('stock.product_id', '=', 'products.id')->where('stock.branch_id', Shop::branch()))->groupBy('products.id', 'products.name', 'products.strength', 'products.form', 'products.strip_size')->selectRaw('products.id, products.name, products.strength, products.form, products.strip_size, coalesce(sum(stock.qty), 0) as qty')->get();

        return ['products' => $rows->map(fn (object $p): array => ['qty' => (int) $p->qty] + (array) $p)->all(), 'last' => Shop::table('counts')->where(['branch_id' => Shop::branch(), 'kind' => 'controlled', 'state' => 'done'])->max('done_at')];
    }

    public function papers(): array
    {
        return ['papers' => Compliance::papers(), 'kinds' => array_map(fn (array $n): array => ['bn' => $n[0], 'en' => $n[1]], Compliance::PAPERS), 'ready' => Compliance::ready()];
    }

    public function savePaper(Request $r): array
    {
        return ['id' => Compliance::savePaper($r->all())];
    }

    public function inspection(Request $r): Response
    {
        [$from, $to] = self::period($r, 90);
        Audit::add('inspection.file', null, null, null, compact('from', 'to'));

        return response(Compliance::inspection($from, $to), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="inspection.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function checklist(string $kind): array
    {
        return Compliance::checklist($kind);
    }

    public function saveChecklist(Request $r, string $kind): array
    {
        Compliance::saveChecklist($kind, (array) $r->input('answers'));

        return Compliance::checklist($kind);
    }

    public function reactions(): array
    {
        return ['reactions' => Shop::table('reactions')->orderByDesc('id')->limit(100)->get()->map(fn (object $x): array => ['id' => $x->id, 'at' => $x->at, 'medicine' => Vault::openArray($x->data)['medicine'] ?? ''])->all()];
    }

    public function reaction(Request $r): array
    {
        return ['id' => Compliance::reaction($r->all())];
    }

    public function reactionPdf(int $id): Response
    {
        return response(Compliance::reactionPdf($id), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="reaction.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    // ------------------------------------------------------------------ duty

    public function duty(): array
    {
        return Compliance::onDuty();
    }

    public function clock(Request $r): array
    {
        Compliance::clock($r->boolean('in'), (string) $r->input('kind'));

        return Compliance::onDuty();
    }
}
