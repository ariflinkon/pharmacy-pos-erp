<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;

/** Care of the stock between buying and selling: adjustments, expiry, counting, returns to the company, recalls, transfers. */
final class Care
{
    /** Settles pieces that went out without being in the books. */
    public static function settleShortage(int $id, string $how, ?int $batchId, string $note): array
    {
        return Books::tx(function () use ($id, $how, $batchId, $note): array {
            $s = Shop::get('shortages', $id, true);
            $left = $s->qty - $s->settled;
            $left > 0 || throw Fail::flow('settled', 'settled');
            if ($how === 'batch') {
                // The strip came from another batch that is still in the books.
                $batch = Shop::get('batches', $batchId ?? 0);
                (int) $batch->product_id === (int) $s->product_id || throw Fail::missing('batches');
                $value = Stock::move((int) $batch->id, -$left, 'shortage', 'shelf', ['type' => 'shortage', 'id' => $id, 'note' => $note]);
                Books::post('shortage', [['1250', $s->value], ['1200', -$value], ['5000', $value - $s->value]], 'shortage', $id, $note);
            } elseif ($how === 'found') {
                // There was more on the shelf than in the books, so nothing is missing: it comes in and goes out at once.
                trim($note) !== '' || throw new Fail('REASON', 'কারণ লিখুন।', 'Write the reason.');
                Roles::need('stock.approve');
                Stock::move((int) $s->batch_id, $left, 'found', 'shelf', ['type' => 'shortage', 'id' => $id, 'note' => $note]);
                Stock::move((int) $s->batch_id, -$left, 'shortage', 'shelf', ['type' => 'shortage', 'id' => $id, 'note' => $note]);
                Books::post('shortage', [['1250', $s->value], ['5110', -$s->value]], 'shortage', $id, $note);
            } else {
                throw new Fail('BAD_KIND', 'কীভাবে মিলল বাছুন।', 'Choose how it was settled.');
            }
            Shop::table('shortages')->where('id', $id)->update(['settled' => $s->qty, 'settled_at' => now()]);
            Audit::add('shortage.settle', 'shortages', $id, null, ['how' => $how], $note);

            return ['ok' => true];
        });
    }

    public static function afterApproval(object $approval): ?array
    {
        $payload = json_decode($approval->payload, true) ?: [];

        return match ($approval->kind) {
            'adjust' => self::adjust($payload, true),
            default => null,
        };
    }

    /**
     * Broken, lost, used in the shop, given away, or found (F057).
     *
     * @param  array{batch_id: int, qty: int, why: string, note?: string, place?: string}  $in  qty is negative when it goes out
     * @return array<string, mixed>
     */
    public static function adjust(array $in, bool $approved = false): array
    {
        return Books::tx(function () use ($in, $approved): array {
            $batch = Stock::batch((int) $in['batch_id']);
            $qty = (int) $in['qty'];
            $why = (string) $in['why'];
            in_array($why, ['broken', 'lost', 'own_use', 'gift', 'found'], true) && $qty !== 0 && ($qty > 0) === ($why === 'found') || throw new Fail('BAD_KIND', 'কারণ ও পরিমাণ ঠিক করুন।', 'Correct the reason and the quantity.');
            $note = trim((string) ($in['note'] ?? ''));
            $value = Calc::worth(abs($qty), $batch->cost_total, $batch->cost_qty);
            if (! $approved) {
                if (! Roles::may('stock.approve')) {
                    $id = Shop::insert('approvals', ['branch_id' => Shop::branch(), 'kind' => 'adjust', 'payload' => $in, 'summary' => "{$batch->name} {$batch->strength}, ব্যাচ {$batch->batch_no}: ".abs($qty).'টি '.['broken' => 'ভাঙা', 'lost' => 'হারানো', 'own_use' => 'নিজে ব্যবহার', 'gift' => 'দান', 'found' => 'পাওয়া গেছে'][$why], 'amount' => $value, 'asked_by' => Shop::staff()->id, 'reason' => $note, 'at' => now()]);
                    Notices::add("approval:$id", 1, Shop::staff()->name.' মজুদ সমন্বয়ের অনুমতি চেয়েছেন।', Shop::staff()->name.' asks to adjust stock.', 'owner/approvals', $value, ['owner', 'manager']);

                    return ['waiting' => $id];
                }
            }
            $cost = Stock::move((int) $batch->id, $qty, $why, (string) ($in['place'] ?? 'shelf'), ['type' => 'adjust', 'note' => $note]);
            $sign = $qty < 0 ? 1 : -1;
            Books::post('adjust', [[$why === 'own_use' ? '3100' : '5110', $sign * $cost], ['1200', -$sign * $cost]], 'batch', (int) $batch->id, $note);
            Audit::add('stock.adjust', 'batches', (int) $batch->id, null, ['qty' => $qty, 'why' => $why, 'value' => $cost], $note, ! $approved);

            return ['ok' => true];
        });
    }
}
