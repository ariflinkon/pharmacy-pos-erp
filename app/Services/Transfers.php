<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;

/** F066: asked, approved, sent, taken in. What is on the way belongs to neither shelf, and what is missing shows. */
final class Transfers
{
    /** @param array{from_branch?: int, to_branch?: int, send?: bool, note?: string, lines: list<array{product_id: int, batch_id?: ?int, qty: int}>} $in */
    public static function make(array $in): int
    {
        return Books::tx(function () use ($in): int {
            $here = (int) Shop::branch();
            $from = (int) Shop::get('branches', $in['from_branch'] ?? $here)->id;
            $to = (int) Shop::get('branches', $in['to_branch'] ?? $here)->id;
            $from !== $to && in_array($here, [$from, $to], true) || throw new Fail('BAD_KIND', 'অন্য একটি শাখা বাছুন।', 'Choose another branch.');
            $lines = array_values(array_filter((array) ($in['lines'] ?? []), fn (array $l): bool => (int) ($l['qty'] ?? 0) > 0));
            $lines !== [] || throw new Fail('EMPTY', 'কোন ওষুধ কয়টি লিখুন।', 'Write which medicine and how many.');
            $id = Shop::insert('transfers', ['from_branch' => $from, 'to_branch' => $to, 'no' => 'TR-'.str_pad((string) (1 + Shop::table('transfers')->count()), 4, '0', STR_PAD_LEFT), 'state' => 'asked', 'note' => $in['note'] ?? null, 'staff_id' => Shop::staff()->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($lines as $l) {
                Shop::insert('transfer_lines', ['transfer_id' => $id, 'product_id' => Shop::get('products', $l['product_id'])->id, 'batch_id' => empty($l['batch_id']) ? null : Shop::get('batches', $l['batch_id'])->id, 'asked' => (int) $l['qty']]);
            }
            if (! empty($in['send'])) {
                $from === $here || throw Fail::denied();
                self::step($id, 'approved');
                self::step($id, 'sent');
            } else {
                Notices::add("transfer:$id", 2, Shop::get('branches', $to)->name.' শাখা ওষুধ চেয়েছে।', Shop::get('branches', $to)->name.' asks for medicine.', 'stock/transfers', 0, ['owner', 'manager', 'store', 'pharmacist']);
            }

            return $id;
        });
    }

    /** @param array<int, int> $figures line => pieces, sent or taken in @return array<string, mixed> */
    public static function step(int $id, string $to, array $figures = [], ?string $note = null): array
    {
        Books::tx(function () use ($id, $to, $figures, $note): void {
            $t = Shop::get('transfers', $id, true);
            in_array($to, ['asked' => ['approved', 'refused'], 'approved' => ['sent', 'refused'], 'sent' => ['got']][$t->state] ?? [], true) || throw Fail::flow($t->state, $to);
            $here = (int) Shop::branch();
            $side = (int) ($to === 'got' ? $t->to_branch : $t->from_branch);
            $here === $side || throw new Fail('OTHER_BRANCH', 'এই কাজ '.Shop::get('branches', $side)->name.' শাখা থেকে করতে হবে।', 'This is done from the branch '.Shop::get('branches', $side)->name.'.', 409);
            in_array($to, ['approved', 'refused'], true) && ! Roles::may('stock') && throw Fail::denied();
            $lines = Shop::table('transfer_lines')->where('transfer_id', $id)->get();
            $ref = ['type' => 'transfer', 'id' => $id];
            if ($to === 'sent') {
                foreach ($lines as $l) {
                    self::send($l, $figures[$l->id] ?? (int) $l->asked, $ref);
                }
            }
            if ($to === 'got') {
                [$lost, $names] = [0, []];
                foreach ($lines as $l) {
                    if ($l->batch_id === null || $l->sent == 0) {
                        continue;
                    }
                    $got = max(0, min((int) $l->sent, $figures[$l->id] ?? (int) $l->sent));
                    $out = Stock::move((int) $l->batch_id, -$l->sent, 'transfer', 'transit', $ref + ['branch' => (int) $t->from_branch]);
                    $in = $got > 0 ? Stock::move((int) $l->batch_id, $got, 'transfer', 'shelf', $ref + ['branch' => (int) $t->to_branch]) : 0;
                    Shop::table('transfer_lines')->where('id', $l->id)->update(['got' => $got]);
                    $lost += $out - $in;
                    if ($got < $l->sent) {
                        $names[] = Shop::get('products', $l->product_id)->name.' '.($l->sent - $got).'টি';
                    }
                }
                Books::post('transfer', [['5110', $lost], ['1200', -$lost]], 'transfer', $id, $names === [] ? null : 'পথে কম: '.mb_substr(implode(', ', $names), 0, 200));
                $names === [] || Notices::add("transfer.short:$id", 1, "{$t->no}: পথে কম পাওয়া গেছে, ".implode(', ', $names), "{$t->no}: less arrived than was sent.", 'stock/transfers', $lost, ['owner', 'manager']);
            }
            Notices::done("transfer:$id");
            Shop::table('transfers')->where('id', $id)->update(['state' => $to, 'note' => $note ?? $t->note, 'updated_at' => now()]);
            Audit::add("transfer.$to", 'transfers', $id);
        });

        return self::show($id);
    }

    /** Takes the batches that expire first when none was named. One line may become several. */
    private static function send(object $line, int $qty, array $ref): void
    {
        $qty = max(0, $qty);
        $have = array_values(array_filter(Stock::sellable((int) $line->product_id), fn (array $b): bool => $line->batch_id === null || (int) $b['id'] === (int) $line->batch_id));
        $picked = Calc::pickBatches($qty, $have, Shop::today());
        $picked['short'] === 0 || throw new Fail('NOT_ENOUGH', Shop::get('products', $line->product_id)->name.': মজুদে এত নেই।', Shop::get('products', $line->product_id)->name.': not enough in stock.', 409, ['product_id' => $line->product_id, 'left' => $qty - $picked['short']]);
        foreach ($picked['parts'] as $i => $part) {
            Stock::shift((int) $part['id'], $part['qty'], 'shelf', 'transit', 'transfer', $ref);
            $row = ['batch_id' => $part['id'], 'sent' => $part['qty']];
            $i === 0 ? Shop::table('transfer_lines')->where('id', $line->id)->update($row) : Shop::insert('transfer_lines', $row + ['transfer_id' => $line->transfer_id, 'product_id' => $line->product_id, 'asked' => 0]);
        }
    }

    /** @return array<string, mixed> */
    public static function show(int $id): array
    {
        $t = Shop::get('transfers', $id);

        return (array) $t + ['from' => Shop::get('branches', $t->from_branch)->name, 'to' => Shop::get('branches', $t->to_branch)->name,
            'lines' => Shop::table('transfer_lines')->join('products', 'products.id', '=', 'transfer_lines.product_id')->leftJoin('batches', 'batches.id', '=', 'transfer_lines.batch_id')->where('transfer_id', $id)->get(['transfer_lines.id', 'products.name', 'products.strength', 'products.form', 'products.strip_size', 'products.box_size', 'batches.batch_no', 'batches.exp', 'transfer_lines.asked', 'transfer_lines.sent', 'transfer_lines.got'])->all()];
    }
}
