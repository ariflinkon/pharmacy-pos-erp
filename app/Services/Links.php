<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Pages that open without a login: a memo, an order for a company, the camera for a prescription, and the order page. */
final class Links
{
    /** Opens the shop of a link and hands over what it stands for. */
    public static function open(string $token): object
    {
        $row = preg_match('/^[A-Za-z0-9_-]{32}$/', $token) ? DB::table('links')->where('hash', hash('sha256', $token))->first() : null;
        $row !== null && $row->revoked_at === null && $row->expires_at > now()->toDateTimeString() || throw new Fail('OLD_LINK', 'এই লিংকের মেয়াদ শেষ। দোকান থেকে নতুন লিংক নিন।', 'This link has ended. Ask the shop for a new one.', 410);
        Shop::enter(DB::table('shops')->find($row->shop_id));
        DB::table('links')->where('id', $row->id)->increment('opened');
        $row->data = json_decode($row->data ?? '{}', true) ?: [];

        return $row;
    }

    /** @param array<string, mixed> $in @return array{url: string} */
    public static function make(array $in): array
    {
        $id = (int) ($in['id'] ?? 0);

        return ['url' => match ($in['kind'] ?? '') {
            'memo' => Platform::link('memo', (int) Shop::get('bills', $id)->id, 30),
            // The phone sends the picture to the bill that waits on the screen.
            'camera' => Platform::link('camera', null, 1, ['by' => Shop::staff()->id, 'branch' => Shop::branch(), 'key' => mb_substr((string) ($in['key'] ?? ''), 0, 60)]),
            'sensor' => self::sensor($id),
            default => throw new Fail('BAD_KIND', 'এই ধরনের লিংক হয় না।', 'There is no such link.'),
        }];
    }

    // ------------------------------------------------------------------ a thermometer that writes by itself (F063)

    /** One address for one fridge, or for the room (0). A new one ends the old one. */
    private static function sensor(int $shelf): string
    {
        $shelf === 0 || Shop::get('shelves', $shelf)->kind === 'fridge' || throw new Fail('BAD_KIND', 'সেন্সর ফ্রিজে বা ঘরে বসে।', 'A sensor belongs in a fridge or in the room.');
        $place = $shelf === 0 ? ['subject_id' => null] : ['subject_id' => $shelf];
        Shop::table('links')->where('kind', 'sensor')->where($place)->where('data->branch', Shop::branch())->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Audit::add('sensor.link', 'shelves', $shelf ?: null);

        return Platform::link('sensor', $shelf ?: null, 3650, ['branch' => Shop::branch()]);
    }

    /** @return array{ok: bool, kept: bool} */
    public static function degrees(object $link, string $text): array
    {
        $link->kind === 'sensor' || throw Fail::missing('links');
        preg_match('/^-?\d{1,2}(\.\d{1,3})?$/', $text) === 1 || throw new Fail('BAD_DEGREES', 'তাপমাত্রা ঠিক করে লিখুন, যেমন ৪.৫।', 'Send the temperature in Celsius, such as 4.5.');

        return Shop::within((int) $link->shop_id, function () use ($link, $text): array {
            $shelf = $link->subject_id === null ? null : (int) $link->subject_id;
            $tenths = (int) round((float) $text * 10);
            $last = Shop::table('temperatures')->where(['branch_id' => Shop::branch(), 'shelf_id' => $shelf, 'source' => 'sensor'])->orderByDesc('id')->first();
            // A sensor speaks every minute. The book keeps a line each half hour, and each time the limit is crossed.
            if ($last !== null && $last->at > now()->subMinutes(30)->toDateTimeString() && Care::outside($shelf, $tenths) === (bool) $last->outside) {
                return ['ok' => true, 'kept' => false];
            }
            Care::temperature($shelf, $tenths, 'sensor', $last !== null && $last->outside);

            return ['ok' => true, 'kept' => true];
        }, (int) ($link->data['branch'] ?? Shop::branch()));
    }

    /** A memo for the buyer. The name of the page never tells what was bought. @return array<string, mixed> */
    public static function memo(object $link): array
    {
        $b = Shop::get('bills', $link->subject_id);
        $lines = Shop::table('bill_lines')->where('bill_id', $b->id)->orderBy('no')->get()->map(function (object $l): array {
            $was = json_decode($l->was, true);

            return ['name' => trim(($was['name'] ?? '').' '.($was['strength'] ?? '')), 'batch' => $was['batch'] ?? '', 'exp' => $was['exp'] ?? null, 'qty' => $l->qty, 'net' => $l->net + $l->share + $l->discount, 'back' => $l->returned];
        })->all();

        return ['bill' => $b, 'lines' => $lines, 'shop' => Shop::row(), 'identity' => json_decode(Shop::row()->identity ?? '{}', true) ?: []];
    }

    // ------------------------------------------------------------------ a prescription from the phone (F034)

    public static function photo(object $link, Request $r): void
    {
        $file = $r->file('photo') ?? throw new Fail('BAD_FILE', 'ছবি তুলুন।', 'Take a picture.');
        $id = Files::keep('camera', null, 'prescription', (string) $file->get(), true, (int) Shop::setting('rx_photo_months') ?: null);
        $data = json_decode((string) Shop::table('links')->where('id', $link->id)->value('data'), true);
        Shop::table('links')->where('id', $link->id)->update(['data' => json_encode(['files' => [...($data['files'] ?? []), $id]] + $data)]);
    }

    /** The screen asks every few seconds whether the phone has sent something. @return list<int> */
    public static function photos(string $key): array
    {
        $rows = Shop::table('links')->where('kind', 'camera')->where('expires_at', '>', now())->orderByDesc('id')->limit(50)->get(['data']);
        foreach ($rows as $row) {
            $d = json_decode($row->data, true);
            if (($d['key'] ?? '') === $key && (int) $d['by'] === (int) Shop::staff()->id) {
                return $d['files'] ?? [];
            }
        }

        return [];
    }

    /** The pictures of a bill become those of its prescription. @param list<int> $files */
    public static function attach(int $rx, array $files): void
    {
        Shop::get('prescriptions', $rx);
        Shop::table('files')->where('subject', 'camera')->whereIn('id', $files)->update(['subject' => 'prescription', 'subject_id' => $rx]);
    }

    // ------------------------------------------------------------------ the order page (F099)

    /** Off until the owner turns it on, and never without a valid drug licence. */
    public static function orderPage(string $slug): object
    {
        $shop = DB::table('shops')->whereRaw("json_unquote(json_extract(settings, '$.order_slug')) = ?", [$slug])->first() ?? throw Fail::missing('shops');
        Shop::enter($shop);
        Platform::needOn('order_page');
        Shop::setting('order_page') && self::licence() && Package::live() || throw Fail::missing('shops');

        return $shop;
    }

    public static function licence(): bool
    {
        return Shop::table('papers')->where('kind', 'drug')->where('number', '!=', '')->where('ends_on', '>=', Shop::today())->exists();
    }

    /** @return string the address to follow the answer */
    public static function request(Request $r): string
    {
        $name = trim((string) $r->input('name'));
        $phone = Vault::phone((string) $r->input('phone'));
        $list = trim((string) $r->input('list'));
        $name !== '' && preg_match('/^01\d{9}$/', $phone) || throw new Fail('BAD_PHONE', 'নাম ও ১১ সংখ্যার ফোন নম্বর লিখুন।', 'Write your name and a phone number of 11 digits.');
        $list !== '' || $r->hasFile('photo') || throw new Fail('EMPTY', 'ওষুধের তালিকা লিখুন বা প্রেসক্রিপশনের ছবি দিন।', 'Write the list or send a picture of the prescription.');
        Shop::table('requests')->where('at', '>', now()->subHour())->count() < 60 || throw new Fail('BUSY', 'এখন অনেক অর্ডার জমা। একটু পরে চেষ্টা করুন বা দোকানে ফোন করুন।', 'Too many orders at the moment. Try later or call the shop.', 429);
        $file = $r->hasFile('photo') ? Files::keep('request', null, 'prescription', (string) $r->file('photo')->get(), true, 3) : null;
        $follow = Platform::token();
        $id = Shop::insert('requests', ['branch_id' => Shop::branch(), 'data' => Vault::lock(['name' => mb_substr($name, 0, 100), 'phone' => $phone, 'address' => mb_substr((string) $r->input('address'), 0, 300), 'list' => mb_substr($list, 0, 2000), 'file' => $file]), 'follow' => hash('sha256', $follow), 'at' => now()]);
        Notices::add("request:$id", 1, 'অর্ডার পাতায় নতুন অর্ডার এসেছে।', 'A new order came from the order page.', 'counter/delivery', 0, ['owner', 'manager', 'pharmacist', 'seller']);

        return $follow;
    }

    public static function follow(string $token): object
    {
        $row = DB::table('requests')->where('follow', hash('sha256', $token))->first() ?? throw Fail::missing('requests');
        Shop::enter(DB::table('shops')->find($row->shop_id));

        return $row;
    }

    public static function accept(string $token): void
    {
        $q = self::follow($token);
        Shop::table('requests')->where(['id' => $q->id, 'state' => 'priced'])->update(['state' => 'accepted']) === 1 || throw Fail::flow($q->state, 'accepted');
        Notices::add("request:$q->id", 1, 'ক্রেতা অর্ডারের দামে রাজি হয়েছেন।', 'The customer agreed to the price of an order.', 'counter/delivery', 0, ['owner', 'manager', 'pharmacist', 'seller']);
    }

    /** @return list<array<string, mixed>> */
    public static function requests(): array
    {
        return Shop::table('requests')->where('branch_id', Shop::branch())->orderByRaw("state = 'new' desc")->orderByDesc('id')->limit(100)->get()->map(fn (object $q): array => Vault::openArray($q->data) + ['id' => $q->id, 'state' => $q->state, 'price' => $q->price, 'answer' => $q->answer, 'at' => $q->at])->all();
    }

    public static function answer(int $id, ?int $price, string $text, bool $refuse): void
    {
        $q = Shop::get('requests', $id);
        in_array($q->state, ['new', 'priced'], true) || throw Fail::flow($q->state, 'priced');
        $refuse || $price > 0 || throw new Fail('BAD_AMOUNT', 'মোট দাম লিখুন।', 'Write the price.');
        Shop::table('requests')->where('id', $id)->update(['state' => $refuse ? 'refused' : 'priced', 'price' => $refuse ? null : $price, 'answer' => mb_substr($text, 0, 500)]);
        Notices::done("request:$id");
    }

    /** The claim that something heals needs a permit, so the text of the order page is looked at (section 71). */
    public static function claims(string $text): bool
    {
        return (bool) preg_match('/(গ্যারান্টি|নিশ্চিত\s*(আরোগ্য|সুস্থ)|১০০\s*%|100\s*%|সারিয়ে|সারায়|নিরাময়|রোগমুক্ত|cure|heal|guarante)/iu', $text);
    }

    public static function clean(): void
    {
        DB::table('links')->where('expires_at', '<', now()->subDays(30))->delete();
    }
}
