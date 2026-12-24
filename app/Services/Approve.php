<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Roles;
use App\Support\Shop;

/** A discount, a cancelled bill, an adjustment or credit above a limit waits for the owner or manager, who may answer from a phone. */
final class Approve
{
    /**
     * True when the person here may decide it alone. Otherwise an approval that was given is used up, and without one the
     * counter is told what to ask for.
     */
    public static function need(string $kind, int $amount, string $bn, string $en, ?int $approval = null, bool $mayAlone = false): bool
    {
        if ($mayAlone || Roles::may('approve')) {
            return true;
        }
        if ($approval !== null) {
            $row = Shop::get('approvals', $approval, true);
            if ($row->state === 'yes' && $row->kind === $kind && $row->amount >= $amount && $row->decided_at > now()->subHours(12)->toDateTimeString()) {
                Shop::table('approvals')->where('id', $row->id)->update(['state' => 'used']);

                return false;
            }
        }
        throw new Fail('NEEDS_APPROVAL', "$bn মালিক বা ম্যানেজারের অনুমতি চান।", "$en Ask the owner or manager.", 403, ['ask' => ['kind' => $kind, 'amount' => $amount, 'summary' => $bn]]);
    }
}
