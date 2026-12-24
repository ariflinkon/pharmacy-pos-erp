<?php

namespace Tests\Unit;

use App\Domain\Calc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CalcTest extends TestCase
{
    /** @return iterable<string, array{string, list<mixed>, mixed}> */
    public static function cases(): iterable
    {
        foreach (json_decode((string) file_get_contents(__DIR__.'/../../shared/cases/calc.json'), true) as $case) {
            yield $case['name'] => [$case['fn'], $case['args'], $case['want']];
        }
    }

    /** @param list<mixed> $args */
    #[DataProvider('cases')]
    public function test_shared_example(string $fn, array $args, mixed $want): void
    {
        $this->assertSame($want, Calc::$fn(...$args));
    }

    public function test_parts_of_a_batch_add_up_to_what_it_cost(): void
    {
        for ($i = 0; $i < 500; $i++) {
            [$of, $total] = [random_int(1, 500), random_int(0, 1000000)];
            [$left, $sum] = [$of, 0];
            while ($left > 0) {
                $take = random_int(1, $left);
                $sum += Calc::worth($left, $total, $of) - Calc::worth($left - $take, $total, $of);
                $left -= $take;
            }
            $this->assertSame($total, $sum);
        }
    }
}
