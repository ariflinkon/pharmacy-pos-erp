<?php

namespace App\Services;

/** Money, numbers and quantities as people read them. */
final class Say
{
    public static function bn(string|int $text): string
    {
        return strtr((string) $text, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    }

    /** A count inside a Bangla sentence: "3টি" is read as "৩টি". The strength of a medicine stays as the pack has it. */
    public static function counts(string $text): string
    {
        return preg_replace_callback('/(?<![\w.\-\/])\d[\d,.]*(?=\s?(?:টি|জন|দিন|বার|মিনিট|মাস|%))/u', fn (array $m): string => self::bn($m[0]), $text) ?? $text;
    }

    /** ৳১২,৩৪,৫৬৭.৫০ */
    public static function taka(int $poisha, string $lang = 'bn'): string
    {
        $whole = (string) intdiv(abs($poisha), 100);
        $head = substr($whole, 0, -3);
        $text = ($head === '' ? '' : preg_replace('/\B(?=(\d{2})+$)/', ',', $head).',').substr($whole, -3).'.'.str_pad((string) (abs($poisha) % 100), 2, '0', STR_PAD_LEFT);

        return ($poisha < 0 ? '−' : '').'৳'.($lang === 'bn' ? self::bn($text) : $text);
    }

    public static function qty(int $qty, int $strip, string $form = 'tablet', string $lang = 'bn'): string
    {
        if ($strip <= 1) {
            return $lang === 'bn' ? self::bn($qty).'টি' : (string) $qty;
        }
        [$s, $l] = [intdiv($qty, $strip), $qty % $strip];
        $parts = $lang === 'bn' ? array_filter([$s ? self::bn($s).' পাতা' : '', $l ? self::bn($l).'টি' : '']) : array_filter([$s ? "$s strip".($s > 1 ? 's' : '') : '', $l ? (string) $l : '']);

        return implode($lang === 'bn' ? ' ' : ' + ', $parts) ?: ($lang === 'bn' ? '০' : '0');
    }

    public static function date(?string $day, string $lang = 'bn'): string
    {
        if ($day === null) {
            return $lang === 'bn' ? 'নেই' : 'none';
        }
        $text = date('d/m/Y', (int) strtotime($day));

        return $lang === 'bn' ? self::bn($text) : $text;
    }

    public static function month(?string $day, string $lang = 'bn'): string
    {
        $text = $day === null ? '-' : date('m/Y', (int) strtotime($day));

        return $lang === 'bn' ? self::bn($text) : $text;
    }

    /** UTC from the database, as Dhaka reads it. */
    public static function time(string $utc, string $lang = 'bn'): string
    {
        $text = gmdate('d/m/Y h:i A', (int) strtotime($utc.' UTC') + \App\Domain\Calc::DHAKA);

        return $lang === 'bn' ? self::bn($text) : $text;
    }
}
