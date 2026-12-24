<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\DB;

/** F114: practising in a shop of its own, with invented medicine. The real books cannot be touched because it is another shop. */
final class Training
{
    /** @return string a login into the practice shop */
    public static function enter(): string
    {
        $me = Shop::staff();
        $real = Shop::row();
        $real->training_of === null || throw Fail::flow('training', 'training');
        $id = DB::table('shops')->where('training_of', $real->id)->value('id') ?? self::make($real);

        return Shop::within((int) $id, function () use ($me): string {
            $twin = Shop::table('staff')->where('phone', "practice:$me->id")->value('id') ?? Shop::insert('staff', ['name' => $me->name, 'phone' => "practice:$me->id", 'roles' => $me->roles, 'pharmacist' => $me->pharmacist, 'sees_cost' => $me->sees_cost, 'created_at' => now(), 'updated_at' => now()]);
            // Rights may have changed since the last practice.
            Shop::table('staff')->where('id', $twin)->update(['roles' => $me->roles, 'pharmacist' => $me->pharmacist, 'sees_cost' => $me->sees_cost]);
            $counter = Shop::table('counters')->value('id');
            $device = Door::pair(Shop::branch(), $counter === null ? null : (int) $counter, 'শেখার মোড');

            return Door::login(Shop::get('staff', $twin), $device['device']);
        });
    }

    private static function make(object $real): int
    {
        $id = Door::makeShop($real->name.' (শেখার মোড)', null, 'শেখার মালিক', ['training_of' => $real->id, 'settings' => ['one_person' => false]]);
        Shop::within($id, function (): void {
            Shop::enter(Shop::row(), Shop::table('staff')->first());
            foreach (self::GOODS as $n => [$name, $generic, $strength, $form, $class, $strip, $box, $mrp]) {
                $p = Shop::insert('products', array_merge(Catalog::clean(['name' => $name, 'ingredients' => [['name' => $generic, 'strength' => $strength]], 'strength' => $strength, 'form' => $form, 'company' => 'শেখার কোম্পানি', 'schedule' => $class, 'strip_size' => $strip, 'box_size' => $box]), ['mrp' => $mrp, 'changed_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
                foreach ([[40, 15], [500, 40]] as $b => [$days, $strips]) {
                    Books::tx(fn () => Opening::batch(Shop::get('products', $p), ['batch_no' => "SH$n$b", 'exp' => Calc::addDays(Shop::today(), $days), 'mrp' => $mrp, 'pack' => $strip, 'cost' => intdiv($mrp * 85, 100), 'qty' => $strips * $strip]));
                }
            }
        });

        return $id;
    }

    /** Names that belong to no real medicine, so that nobody learns a wrong class from the practice shop. */
    public const GOODS = [
        ['Shikhapar', 'Practiceprofen', '500 mg', 'tablet', 'otc', 10, 100, 1200], ['Shikhacin', 'Practicycline', '250 mg', 'capsule', 'antibiotic', 7, 21, 24500], ['Shikhazol', 'Practiprazole', '20 mg', 'capsule', 'rx', 14, 56, 9800],
        ['Shikhatussin', 'Practitussin', '100 mg/5 ml', 'syrup', 'otc', 1, 1, 11000], ['Shikhasulin', 'Practisulin', '100 IU/ml', 'pen', 'rx', 1, 5, 98000], ['Shikhasaline', 'Practisalt', '10.25 g', 'sachet', 'otc', 1, 20, 600],
    ];
}
