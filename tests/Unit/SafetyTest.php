<?php

namespace Tests\Unit;

use App\Domain\Safety;
use PHPUnit\Framework\TestCase;

class SafetyTest extends TestCase
{
    public function test_shared_examples(): void
    {
        foreach (json_decode((string) file_get_contents(__DIR__.'/../../shared/cases/safety.json'), true) as $case) {
            $this->assertSame($case['want'], array_map(fn (array $a): array => [$a['rule'], $a['level'], $a['keys']], Safety::check(...$case['args'])), $case['name']);
        }
    }
}
