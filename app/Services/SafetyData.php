<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** The interaction data that the super admin loads from a licensed source. Without one the check says that it is off, never that all is well. */
final class SafetyData
{
    public static function active(): ?object
    {
        return DB::table('safety_sets')->where('active', true)->orderByDesc('id')->first();
    }

    /** @return array{on: bool, name?: string, version?: string, dated?: string, source?: string} */
    public static function state(): array
    {
        $set = self::active();

        return $set === null ? ['on' => false] : ['on' => true, 'name' => $set->name, 'version' => $set->version, 'dated' => $set->dated, 'source' => $set->source];
    }

    /** @param list<array<string, mixed>> $drugs @return list<array<string, mixed>> */
    public static function rulesFor(array $drugs): array
    {
        $set = self::active();
        $names = array_values(array_unique(array_map(fn (array $i): string => mb_strtolower(trim($i['name'])), array_merge([], ...array_column($drugs, 'ingredients')))));
        if ($set === null || $names === []) {
            return [];
        }

        return self::shape(DB::table('safety_rules')->where('set_id', $set->id)->where(fn ($q) => $q->whereIn('a', $names)->orWhereIn('b', $names))->get()->all());
    }

    /** @param list<object> $rows @return list<array<string, mixed>> */
    public static function shape(array $rows): array
    {
        return array_map(fn (object $r): array => ['id' => $r->id, 'type' => $r->type, 'a' => $r->a, 'b' => $r->b, 'level' => (int) $r->level, 'limits' => json_decode($r->limits ?? 'null', true), 'bn' => $r->text_bn, 'en' => $r->text_en], $rows);
    }
}
