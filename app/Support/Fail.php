<?php

namespace App\Support;

use RuntimeException;

/** Something the person at the counter can act on. The text says what to do next, in both languages. */
final class Fail extends RuntimeException
{
    /** @param array<string, mixed> $data */
    public function __construct(public string $why, public string $bn, public string $en, public int $status = 422, public array $data = [])
    {
        $this->bn = \App\Services\Say::counts($bn);
        parent::__construct($en);
    }

    public static function missing(string $what = ''): self
    {
        return new self('NOT_FOUND', 'এটি পাওয়া যায়নি। তালিকা আবার খুলুন।', 'Not found. Open the list again.', 404, $what === '' ? [] : ['what' => $what]);
    }

    public static function denied(): self
    {
        return new self('NOT_ALLOWED', 'এই কাজের অনুমতি আপনার নেই। মালিককে বলুন।', 'You are not allowed to do this. Ask the owner.', 403);
    }

    public static function flow(string $from, string $to): self
    {
        return new self('WRONG_STEP', 'এই অবস্থা থেকে এই কাজ করা যায় না। পেজটি আবার খুলুন।', 'This step is not possible from the present state. Open the page again.', 409, compact('from', 'to'));
    }
}
