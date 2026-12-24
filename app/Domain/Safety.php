<?php

namespace App\Domain;

/**
 * Warnings for a bill. No medical fact is written here: the rules come from the loaded data set, and the two checks that work
 * without one only compare names (the same ingredient twice, an ingredient the patient is allergic to).
 * ui/src/domain/safety.ts is the same function for offline; both are checked against shared/cases/safety.json.
 */
final class Safety
{
    /**
     * @param  list<array{key: int|string, name: string, ingredients: list<array{name: string, strength?: ?string}>, perDay?: ?int, current?: bool}>  $drugs  medicines of the bill, and those the patient takes now
     * @param  array{allergies?: list<string>, ageMonths?: ?int, pregnant?: bool, lactating?: bool}  $health
     * @param  list<array{id: int|string, type: string, a: string, b?: ?string, level: int, limits?: ?array<string, int>, bn: string, en?: ?string}>  $rules
     * @return list<array{rule: string, level: int, keys: list<int|string>, bn: string, en: string}>
     */
    public static function check(array $drugs, array $health, array $rules): array
    {
        $low = fn (?string $s): string => mb_strtolower(trim((string) $s));
        $found = [];
        $add = function (string $rule, int $level, array $keys, string $bn, string $en) use (&$found): void {
            $found[$rule.'|'.implode(',', $keys)] ??= ['rule' => $rule, 'level' => $level, 'keys' => $keys, 'bn' => $bn, 'en' => $en];
        };
        $has = [];                                                      // ingredient => drugs that hold it
        foreach ($drugs as $n => $drug) {
            foreach ($drug['ingredients'] as $one) {
                $has[$low($one['name'])][] = $n;
            }
        }
        $new = fn (int $n): bool => ! ($drugs[$n]['current'] ?? false);
        foreach ($has as $name => $in) {
            for ($i = 0; $i < count($in); $i++) {
                for ($j = $i + 1; $j < count($in); $j++) {
                    if ($drugs[$in[$i]]['key'] !== $drugs[$in[$j]]['key'] && ($new($in[$i]) || $new($in[$j]))) {
                        $add("same:$name", 2, [$drugs[$in[$i]]['key'], $drugs[$in[$j]]['key']], "একই উপাদান দুবার: {$drugs[$in[$i]]['name']} ও {$drugs[$in[$j]]['name']}", "Same ingredient twice: {$drugs[$in[$i]]['name']} and {$drugs[$in[$j]]['name']}");
                    }
                }
            }
        }
        $allergies = array_map($low, $health['allergies'] ?? []);
        foreach ($allergies as $allergy) {
            foreach ($has[$allergy] ?? [] as $n) {
                if ($new($n)) {
                    $add("allergy:$allergy", 1, [$drugs[$n]['key']], "রোগীর এই উপাদানে অ্যালার্জি লেখা আছে: {$drugs[$n]['name']}", "The patient is noted as allergic to this: {$drugs[$n]['name']}");
                }
            }
        }
        foreach ($rules as $r) {
            $rule = 'set:'.$r['id'];
            $say = fn (array $on) => $add($rule, $r['level'], array_map(fn (int $n) => $drugs[$n]['key'], $on), $r['bn'], $r['en'] ?? $r['bn']);
            $a = $has[$low($r['a'])] ?? [];
            if ($r['type'] === 'pair') {
                foreach ($a as $x) {
                    foreach ($has[$low($r['b'] ?? '')] ?? [] as $y) {
                        if ($x !== $y && ($new($x) || $new($y))) {
                            $say([$x, $y]);
                        }
                    }
                }

                continue;
            }
            if ($r['type'] === 'allergy') {
                $a = in_array($low($r['a']), $allergies, true) ? ($has[$low($r['b'] ?? '')] ?? []) : [];
            }
            foreach (array_filter($a, $new) as $n) {
                $age = $health['ageMonths'] ?? null;
                $limits = $r['limits'] ?? [];
                $hit = match ($r['type']) {
                    'allergy' => true,
                    'pregnancy' => (bool) ($health['pregnant'] ?? false),
                    'lactation' => (bool) ($health['lactating'] ?? false),
                    'age' => $age !== null && $age >= ($limits['from'] ?? 0) && $age < ($limits['under'] ?? 100000),
                    'max_dose' => self::mgPerDay($drugs[$n], $low($r['a'])) > ($limits['mg'] ?? PHP_INT_MAX),
                    default => false,
                };
                if ($hit) {
                    $say([$n]);
                }
            }
        }
        $found = array_values($found);
        usort($found, fn (array $x, array $y): int => [$x['level'], $x['rule']] <=> [$y['level'], $y['rule']]);

        return $found;
    }

    /** @param array<string, mixed> $drug */
    private static function mgPerDay(array $drug, string $ingredient): float
    {
        foreach ($drug['ingredients'] as $one) {
            if (mb_strtolower(trim($one['name'])) === $ingredient && preg_match('/^([\d.]+)\s*(mcg|mg|g)\b/i', trim((string) ($one['strength'] ?? '')), $m)) {
                return (float) $m[1] * ['mcg' => 0.001, 'mg' => 1, 'g' => 1000][strtolower($m[2])] * ($drug['perDay'] ?? 0);
            }
        }

        return 0;
    }
}
