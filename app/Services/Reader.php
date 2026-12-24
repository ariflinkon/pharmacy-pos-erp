<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Shop;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Turns an invoice or a prescription into lines that a person then goes through one by one (F042, F070, F073). Nothing that is
 * read here reaches the stock or a bill by itself. An Excel file is read on this server. A picture goes to the service that the
 * super admin has set up, only while the owner has switched it on, and without the name of the shop or the patient.
 */
final class Reader
{
    /** What the columns of an invoice are called. */
    private const HEADS = [
        'name' => '/product|medicine|item|brand|description|name|ওষুধ|পণ্য|নাম/iu', 'batch_no' => '/batch|lot|ব্যাচ/iu', 'exp' => '/exp|মেয়াদ|মেয়াদ/iu', 'free' => '/free|bonus|ফ্রি|বোনাস/iu',
        'per_pack' => '/pack\s*size|per\s*(pack|box)|প্যাকে/iu', 'packs' => '/qty|quantity|packs?|box|পরিমাণ|বাক্স/iu', 'mrp' => '/mrp|retail|খুচরা/iu', 'price' => '/tp\b|trade|unit\s*price|rate|price|দর|দাম/iu', 'vat' => '/vat|ভ্যাট/iu', 'discount_bp' => '/disc|ছাড়|ছাড়/iu',
    ];

    public static function on(): bool
    {
        return (bool) Shop::setting('reader_on') && filled(config('pharmacy.reader')) && (Platform::switches()['reader'] ?? false);
    }

    /** @return list<array<string, mixed>> */
    public static function table(string $path, string $name): array
    {
        $rows = Tables::read($path, $name, 2000);
        $map = [];
        foreach (array_slice($rows, 0, 15) as $at => $row) {
            $map = [];
            foreach ($row as $i => $cell) {
                foreach (self::HEADS as $field => $like) {
                    if (! isset($map[$field]) && preg_match($like, $cell)) {
                        $map[$field] = $i;
                        break;
                    }
                }
            }
            if (isset($map['name'], $map['packs']) || isset($map['name'], $map['batch_no'])) {
                $rows = array_slice($rows, $at + 1);
                break;
            }
            $map = [];
        }
        $map !== [] || throw new Fail('BAD_FILE', 'কোন কলামে কী আছে বোঝা গেল না। প্রথম লাইনে নাম, ব্যাচ, মেয়াদ, পরিমাণ, দাম ও MRP লিখে আবার দিন।', 'The columns were not understood. Write name, batch, expiry, quantity, price and MRP in the first line.');
        $out = [];
        foreach ($rows as $row) {
            $l = array_map(fn (int $i): string => trim($row[$i] ?? ''), $map);
            if (($l['name'] ?? '') !== '' && ! preg_match('/^(total|sub|মোট)/iu', $l['name'])) {
                $out[] = $l + ['sure' => null];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function picture(string $kind, string $bytes, string $mime): array
    {
        self::on() || throw new Fail('NOT_SET_UP', 'ছবি পড়ার সুবিধা চালু নেই। মালিক সেটিংস থেকে চালু করতে পারেন।', 'Reading pictures is off. The owner can switch it on in the settings.');
        try {
            $a = Http::timeout(60)->withToken((string) config('pharmacy.reader_key'))->acceptJson()->post((string) config('pharmacy.reader'), ['kind' => $kind, 'mime' => $mime, 'data' => base64_encode($bytes)])->throw()->json('lines');
        } catch (Throwable) {
            // Neither the picture nor the answer goes into the log.
            throw new Fail('READER', 'ছবি পড়া গেল না। হাতে লিখে তুলুন।', 'The picture could not be read. Write it by hand.', 502);
        }

        $out = [];
        foreach (array_slice(array_filter((array) $a, is_array(...)), 0, 200) as $l) {
            $line = [];
            foreach (array_intersect_key($l, array_flip([...array_keys(self::HEADS), 'strength', 'qty', 'dose', 'days', 'sure'])) as $k => $v) {
                // A batch 0012 and a dose 011 are words, not numbers.
                $word = in_array($k, ['name', 'batch_no', 'exp', 'strength', 'dose'], true);
                $line[$k] = ! is_scalar($v) ? null : ($word ? mb_substr((string) $v, 0, 200) : (is_numeric($v) ? (float) $v : null));
            }
            $out[] = $line;
        }

        return $out;
    }
}
