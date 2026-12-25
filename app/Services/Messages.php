<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Messages to customers. The text is made here from a fixed list and holds neither a medicine nor an illness, so no screen
 * can slip one in. Each channel uses the account that the super admin entered, never a number or SIM of ours.
 */
final class Messages
{
    /** @return array{bn: string, en: string} */
    public static function text(string $kind, array $data = []): array
    {
        $shop = Shop::row()->name;

        return match ($kind) {
            'memo' => ['bn' => "$shop থেকে আপনার মেমো: {$data['url']}", 'en' => "Your memo from $shop: {$data['url']}"],
            'refill' => ['bn' => "$shop: আপনার নিয়মিত কেনাকাটার সময় হয়েছে। দরকার হলে দোকানে আসুন বা ফোন করুন।", 'en' => "$shop: it is time for your regular purchase. Please visit or call us."],
            'arrived' => ['bn' => "$shop: আপনি যা চেয়েছিলেন তা এসেছে। দোকানে এসে নিতে পারেন।", 'en' => "$shop: what you asked for has arrived."],
            'due' => ['bn' => "$shop: আপনার কাছে ".Say::taka((int) $data['amount']).' বাকি আছে। সুবিধামতো দিয়ে দিলে উপকৃত হব। ধন্যবাদ।', 'en' => "$shop: ".Say::taka((int) $data['amount'], 'en').' is due. Please pay when convenient. Thank you.'],
            'recall' => ['bn' => "$shop: আপনার একটি কেনাকাটা নিয়ে জরুরি কথা আছে। অনুগ্রহ করে দোকানে ফোন করুন।", 'en' => "$shop: we need to talk to you about a purchase. Please call the shop."],
            'order' => ['bn' => "$shop: আপনার অর্ডারের উত্তর: {$data['url']}", 'en' => "$shop: the answer to your order: {$data['url']}"],
            default => throw new Fail('BAD_KIND', 'এই ধরনের বার্তা নেই।', 'There is no such message.'),
        };
    }

    /** SMS parts: 70 letters in Bangla, 67 each when it takes several. */
    public static function parts(string $text): int
    {
        [$one, $many] = mb_check_encoding($text, 'ASCII') ? [160, 153] : [70, 67];
        $n = mb_strlen($text);

        return $n <= $one ? 1 : (int) ceil($n / $many);
    }

    /** @return array<string, mixed> */
    public static function send(string $channel, string $kind, string $to, array $data = [], ?string $uuid = null): array
    {
        in_array($channel, ['sms', 'whatsapp', 'email'], true) && Platform::channelOn($channel) || throw Fail::missing('channels');
        $uuid ??= (string) Str::uuid();
        $old = Shop::table('messages')->where('uuid', $uuid)->first();
        if ($old !== null) {
            return ['id' => $old->id, 'state' => $old->state];
        }
        $one = Platform::channels()[$channel];
        $body = self::text($kind, $data)['bn'];
        $parts = $channel === 'sms' ? self::parts($body) : 1;
        $quota = $one['plans'][Package::of()->plan ?? 'pro']['quota'];
        $month = substr(Shop::day(), 0, 7);
        $used = (int) DB::table('channel_months')->where(['shop' => Shop::id(), 'month' => $month, 'channel' => $channel])->value('parts');
        $quota === null || $used + $parts <= $quota || throw new Fail('QUOTA', 'এই মাসের বার্তার সীমা শেষ। শেয়ার বাটন ব্যবহার করুন।', 'The messages of this month are used up. Use the share button.', 429);
        $id = Shop::insert('messages', ['uuid' => $uuid, 'channel' => $channel, 'kind' => $kind, 'to' => Vault::lock($to), 'body' => $body, 'state' => 'queued', 'parts' => $parts, 'at' => now()]);
        // A demo or practice shop, and a channel in test, never reach a real phone.
        $test = $one['mode'] === 'test' || Shop::row()->demo !== null || Shop::row()->training_of !== null;
        [$state, $problem] = $test ? ['test', null] : self::carry($channel, $to, $body);
        Shop::table('messages')->where('id', $id)->update(compact('state', 'problem'));
        if ($state === 'sent') {
            DB::table('channel_months')->insertOrIgnore(['shop' => Shop::id(), 'month' => $month, 'channel' => $channel]);
            DB::table('channel_months')->where(['shop' => Shop::id(), 'month' => $month, 'channel' => $channel])->update(['messages' => DB::raw('messages + 1'), 'parts' => DB::raw("parts + $parts"), 'cost' => DB::raw('cost + '.$parts * $one['cost'])]);
        }

        return ['id' => $id, 'state' => $state];
    }

    /** @return array{0: string, 1: ?string} */
    private static function carry(string $channel, string $to, string $body): array
    {
        $c = Platform::carriers();
        try {
            if ($channel === 'email') {
                Mail::raw($body, fn ($m) => $m->from(config('mail.from.address'), Platform::brand()['name'])->to($to)->subject(Shop::row()->name));

                return ['sent', null];
            }
            $phone = '88'.Vault::phone($to);
            if ($channel === 'sms') {
                $key = Crypt::decryptString((string) $c['sms']['key']);
                parse_str($c['sms']['fields'] ?: 'api_key={key}&senderid={sender}&number={to}&message={text}', $fields);
                $fields = array_map(fn ($v): string => strtr((string) $v, ['{key}' => $key, '{sender}' => (string) $c['sms']['sender'], '{to}' => $phone, '{text}' => $body]), $fields);
                $http = Http::timeout(12)->connectTimeout(4);
                $answer = strtoupper((string) $c['sms']['method']) === 'GET' ? $http->get($c['sms']['url'], $fields) : $http->asForm()->post($c['sms']['url'], $fields);

                return $answer->successful() && (blank($c['sms']['ok']) || str_contains($answer->body(), (string) $c['sms']['ok'])) ? ['sent', null] : ['refused', 'HTTP '.$answer->status()];
            }
            $answer = Http::timeout(12)->connectTimeout(4)->withToken(Crypt::decryptString((string) $c['whatsapp']['key']))->post('https://graph.facebook.com/v23.0/'.$c['whatsapp']['phone_id'].'/messages', ['messaging_product' => 'whatsapp', 'to' => $phone, 'type' => 'template',
                'template' => ['name' => $c['whatsapp']['template'], 'language' => ['code' => $c['whatsapp']['language']], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $body]]]]]]);

            return $answer->successful() ? ['sent', null] : ['refused', 'HTTP '.$answer->status()];
        } catch (Throwable $e) {
            // The class only: a message of an HTTP client can hold the phone number.
            return ['failed', class_basename($e)];
        }
    }
}
