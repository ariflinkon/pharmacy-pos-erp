<?php

namespace App\Services;

use App\Domain\Calc;
use App\Support\Fail;
use OpenSpout\Reader\CSV\Reader as Csv;
use OpenSpout\Reader\XLSX\Reader as Xlsx;
use ZipArchive;

/** Reads the first page of an Excel or CSV file that somebody uploaded, without trusting it. */
final class Tables
{
    private const MOST_ROWS = 60000;

    /** @return list<list<string>> */
    public static function read(string $path, string $name, int $most = self::MOST_ROWS): array
    {
        $csv = preg_match('/\.(csv|txt)$/i', $name) === 1;
        if (! $csv) {
            self::look($path);
        }
        $reader = $csv ? new Csv : new Xlsx;
        $rows = [];
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(fn (mixed $v): string => match (true) {
                        $v instanceof \DateTimeInterface => $v->format('Y-m-d'), $v instanceof \DateInterval, is_bool($v) => '',
                        is_float($v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.'), default => mb_substr(trim((string) $v), 0, 500)
                    }, array_slice($row->toArray(), 0, 60));
                    if (implode('', $cells) !== '') {
                        $rows[] = $cells;
                    }
                    if (count($rows) > $most) {
                        throw new Fail('BIG_FILE', 'ফাইলে লাইন বেশি। '.Say::bn($most).'-এর কম লাইনে ভাগ করে দিন।', "The file has more than $most lines. Split it.");
                    }
                }
                break;
            }
            $reader->close();
        } catch (Fail $e) {
            throw $e;
        } catch (\Throwable) {
            throw new Fail('BAD_FILE', 'ফাইলটি খোলা গেল না। Excel (.xlsx) বা CSV হিসেবে আবার সেভ করুন।', 'The file could not be read. Save it again as Excel (.xlsx) or CSV.');
        }

        return $rows;
    }

    /** A small file can hold gigabytes. The sizes inside are read before anything is unpacked. */
    private static function look(string $path): void
    {
        $zip = new ZipArchive;
        $zip->open($path) === true || throw new Fail('BAD_FILE', 'এটি Excel (.xlsx) ফাইল নয়।', 'This is not an Excel (.xlsx) file.');
        [$size, $names] = [0, []];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $s = $zip->statIndex($i);
            $size += $s['size'];
            $names[] = $s['name'];
        }
        in_array('xl/workbook.xml', $names, true) || throw new Fail('BAD_FILE', 'এটি Excel (.xlsx) ফাইল নয়।', 'This is not an Excel (.xlsx) file.');
        $big = fn (): Fail => new Fail('BIG_FILE', 'ফাইলের ভেতরের মাপ অস্বাভাবিক বড়।', 'What is inside the file is unusually large.');
        $size <= 150 * 1024 * 1024 && count($names) < 2000 || throw $big();
        // The reader makes room for every row and column that a file claims to have (GHSA-84qc-g7hh-cwgg, mended only for PHP 8.4),
        // so the claims are read first.
        foreach (preg_grep('#^xl/.*\.xml$#i', $names) ?: [] as $name) {
            $in = $zip->getStream($name) ?: throw $big();
            $tail = '';
            while (! feof($in)) {
                $part = $tail.fread($in, 262144);
                if (preg_match('/<(?:\w+:)?(?:row|c|dimension)\s[^>]{2000}/', $part) === 1) {
                    throw $big();
                }
                preg_match_all('/<(?:\w+:)?(row|c)\s[^>]*?\br\s*=\s*["\']([A-Za-z]*)(\d*)/', $part, $m, PREG_SET_ORDER);
                foreach ($m as [, , $column, $row]) {
                    strlen($column) <= 2 && strlen($row) <= 6 || throw $big();
                }
                $tail = substr($part, -4096);
            }
            fclose($in);
        }
        $zip->close();
    }

    // ------------------------------------------------------------------ Bijoy

    private const BIJOY = [
        // Conjuncts first, longest first; then letters and signs. The ANSI codes of SutonnyMJ.
        '°' => 'ক্ক', '±' => 'ক্ট', '³' => 'ক্ত', '²' => 'ক্ষ্ম', '´' => 'ক্র', 'µ' => 'ক্র', '¶' => 'ক্ষ', '·' => 'ক্স', '¸' => 'গু', '¹' => 'জ্ঞ', 'º' => 'গ্ধ', '¼' => 'ঙ্ক', '½' => 'ঙ্গ', '¾' => 'জ্জ', '¿' => '্ত্র', 'À' => 'জ্ঝ', 'Á' => 'জ্ঞ', 'Â' => 'ঞ্চ', 'Ã' => 'ঞ্ছ', 'Ä' => 'ঞ্জ', 'Å' => 'ঞ্ঝ', 'Æ' => 'ট্ট', 'Ç' => 'ড্ড', 'È' => 'ণ্ট', 'É' => 'ণ্ঠ', 'Ê' => 'ণ্ড', 'Ë' => 'ত্ত', 'Ì' => 'ত্থ', 'Í' => 'ত্ম', 'Î' => 'ত্র', 'Ï' => 'দ্দ', 'Ñ' => '-', '×' => 'দ্ধ', 'Ø' => 'দ্ব', 'Ù' => 'দ্ম', 'Ú' => 'ন্ঠ', 'Û' => 'ন্ড', 'Ü' => 'ন্ধ', 'Ý' => 'ন্স', 'Þ' => 'প্ট', 'ß' => 'প্ত', 'à' => 'প্প', 'á' => 'প্স', 'â' => 'ব্জ', 'ã' => 'ব্দ', 'ä' => 'ব্ধ', 'å' => 'ভ্র', 'æ' => 'ম্ন', 'ç' => 'ম্ফ', 'é' => 'ল্ক', 'ê' => 'ল্গ', 'ë' => 'ল্ট', 'ì' => 'ল্ড', 'í' => 'ল্প', 'î' => 'ল্ফ', 'ï' => 'শু', 'ð' => 'শ্চ', 'ñ' => 'শ্ছ', 'ò' => 'ষ্ণ', 'ó' => 'ষ্ট', 'ô' => 'ষ্ঠ', 'õ' => 'ষ্ফ', 'ö' => 'স্খ', '÷' => 'স্ট', 'ù' => 'স্ফ', 'û' => 'হু', 'ü' => 'হৃ', 'ý' => 'হ্ন', 'þ' => 'হ্ম',
        'Av' => 'আ', 'A' => 'অ', 'B' => 'ই', 'C' => 'ঈ', 'D' => 'উ', 'E' => 'ঊ', 'F' => 'ঋ', 'G' => 'এ', 'H' => 'ঐ', 'I' => 'ও', 'J' => 'ঔ', 'K' => 'ক', 'L' => 'খ', 'M' => 'গ', 'N' => 'ঘ', 'O' => 'ঙ', 'P' => 'চ', 'Q' => 'ছ', 'R' => 'জ', 'S' => 'ঝ', 'T' => 'ঞ', 'U' => 'ট', 'V' => 'ঠ', 'W' => 'ড', 'X' => 'ঢ', 'Y' => 'ণ', 'Z' => 'ত', '_' => 'থ', '`' => 'দ', 'a' => 'ধ', 'b' => 'ন', 'c' => 'প', 'd' => 'ফ', 'e' => 'ব', 'f' => 'ভ', 'g' => 'ম', 'h' => 'য', 'i' => 'র', 'j' => 'ল', 'k' => 'শ', 'l' => 'ষ', 'm' => 'স', 'n' => 'হ', 'o' => 'ড়', 'p' => 'ঢ়', 'q' => 'য়', 'r' => 'ৎ', 's' => 'ং', 't' => 'ঃ', 'u' => 'ঁ', 'v' => 'া', 'w' => 'ি', 'x' => 'ী', 'y' => 'ু', 'z' => 'ু', '~' => 'ূ', '‚' => 'ূ', '„' => 'ৃ', '…' => 'ৃ', '†' => 'ে', '‡' => 'ে', 'ˆ' => 'ৈ', '‰' => 'ৈ', 'Š' => 'ৗ', '©' => 'র্', 'ª' => '্র', '«' => '্র', '¨' => '্য', '¬' => '্ল', '&' => '্', '^' => '্ব', '¡' => '্ব', '¢' => '্ভ', '£' => '্ভ্র', '¤' => 'ম্', '¥' => '্ম', '¦' => '্ব', '§' => '্ম', '®' => 'ষ্', '¯' => 'স্', '™' => 'দ্', 'š' => 'ন্', '›' => 'ন্', '“' => 'চ্', '”' => 'চ্', '•' => 'ঙ্', '˜' => 'দ্', '—' => 'ত্', '–' => '-', 'œ' => '্ন', 'è' => '্ন', 'Ö' => '্র', '|' => '।',
        '0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯',
    ];

    /** Whether a text was typed in Bijoy: the signs it needs almost never stand in English words. */
    public static function isBijoy(string $text): bool
    {
        return ! preg_match('/\p{Bengali}/u', $text) && (preg_match_all('/[†‡ˆ‰©ª«¨¬¯®°±³¶·¸¹»¼½¿ÀÁÂÃÄÅÆÇÈÉÊËÌÍÎÏ×ØÙÚÛÜÝÞß]/u', $text) >= 1 || preg_match('/(^|\s)[wx†‡]?[K-Zb-q][vwxyz~][a-zA-Z_`]/u', $text) === 1 && preg_match('/[a-z][A-Z]|[_`~]/', $text) === 1);
    }

    public static function fromBijoy(string $text): string
    {
        $text = str_replace(['Avq', 'Av'], ['আয়', 'আ'], $text);
        $out = strtr($text, self::BIJOY);
        $c = '(?:[ক-হড়ঢ়য়ৎ]়?)';
        $cluster = "(?:$c(?:্$c)*)";
        // Signs that stand before the letter in Bijoy stand after it in Unicode, and reph goes in front of its letter.
        $out = (string) preg_replace("/([িেৈ])($cluster(?:্[যরলবমন])*)/u", '$2$1', $out);
        $out = (string) preg_replace("/($cluster)([ািীুূৃেৈ]?)র্/u", 'র্$1$2', $out);

        return str_replace(['ো', 'ৌ', 'অা'], ['ো', 'ৌ', 'আ'], $out);
    }

    /** One cell, cleaned: Bijoy to Unicode, and nothing else changed. */
    public static function text(string $cell): string
    {
        return trim(self::isBijoy($cell) ? self::fromBijoy($cell) : $cell);
    }

    /** ১,২০০.৫০ or "Tk 1,200" to poisha. */
    public static function money(string $cell): ?int
    {
        $n = (string) preg_replace('/[^\d.\-]/', '', Calc::digits(str_replace(['৳', ','], '', self::number($cell))));

        return is_numeric($n) ? (int) round((float) $n * 100) : null;
    }

    public static function whole(string $cell): ?int
    {
        $n = (string) preg_replace('/[^\d.\-]/', '', Calc::digits(str_replace(',', '', self::number($cell))));

        return is_numeric($n) ? (int) round((float) $n) : null;
    }

    private static function number(string $cell): string
    {
        return preg_match('/^(tk|bdt|৳)?\s*\.?\s*/i', $cell, $m) ? substr($cell, strlen($m[0])) : $cell;
    }

    public static function date(string $cell): ?string
    {
        $t = trim(Calc::digits($cell));
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $t, $m) || (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})$#', $t, $d) && $m = [0, strlen($d[3]) === 2 ? "20$d[3]" : $d[3], $d[2], $d[1]])) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }

        // 2028-03 is a month, and a medicine is good until its last day.
        return Calc::expiryDay(preg_replace('/^(\d{4})[-\/](\d{1,2})$/', '$2/$1', $t));
    }
}
