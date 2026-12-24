<?php

namespace App\Http;

use App\Services\Links;
use App\Support\Fail;
use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Pages for a buyer or a company, without a login and without a script. None says in its title what was bought. */
final class PublicPages
{
    public function link(string $token): Response
    {
        $link = Links::open($token);

        return match ($link->kind) {
            'memo' => $this->page('memo', Links::memo($link)),
            'order' => $this->page('order', $this->order($link)),
            'camera' => $this->page('camera', ['token' => $token, 'sent' => count($link->data['files'] ?? [])]),
            default => throw Fail::missing('links'),
        };
    }

    /** The phone sends a picture of the prescription to the bill on the screen. */
    public function photo(Request $r, string $token)
    {
        $link = Links::open($token);
        $link->kind === 'camera' || throw Fail::missing('links');
        count($link->data['files'] ?? []) < 10 || throw new Fail('BUSY', 'এক বিলে ১০টির বেশি ছবি নেওয়া যায় না।', 'One bill takes 10 pictures at most.');
        Links::photo($link, $r);

        return redirect(url("l/$token"));
    }

    /** A temperature sensor: POST /l/{token}/t with temp=4.5. Any device that can open an address will do. @return array{ok: bool, kept: bool} */
    public function degrees(Request $r, string $token): array
    {
        return Links::degrees(Links::open($token), trim((string) $r->input('temp')));
    }

    /** @return array<string, mixed> an order for a company: what is wanted, and never what it cost before */
    private function order(object $link): array
    {
        $o = Shop::get('orders', $link->subject_id);

        return ['order' => $o, 'supplier' => Shop::get('suppliers', $o->supplier_id)->name, 'identity' => json_decode(Shop::row()->identity ?? '{}', true) ?: [],
            'lines' => Shop::table('order_lines')->join('products', 'products.id', '=', 'order_lines.product_id')->where('order_id', $o->id)->orderBy('order_lines.id')->get(['products.name', 'products.strength', 'order_lines.packs', 'order_lines.per_pack'])->all()];
    }

    // ------------------------------------------------------------------ the order page of a shop (F099)

    public function shop(string $slug): Response
    {
        $shop = Links::orderPage($slug);
        $paper = Shop::table('papers')->where('kind', 'drug')->where('ends_on', '>=', Shop::today())->orderByDesc('ends_on')->first();

        return $this->page('shop', ['slug' => $slug, 'identity' => json_decode($shop->identity ?? '{}', true) ?: [], 'licence' => $paper->number]);
    }

    public function request(Request $r, string $slug)
    {
        Links::orderPage($slug);

        return redirect(url('o/f/'.Links::request($r)));
    }

    public function follow(string $token): Response
    {
        $q = Links::follow($token);

        return $this->page('follow', ['token' => $token, 'state' => $q->state, 'price' => $q->price, 'answer' => $q->answer, 'name' => Vault::openArray($q->data)['name'] ?? '', 'identity' => json_decode(Shop::row()->identity ?? '{}', true) ?: []]);
    }

    /** The buyer says yes to the price. Only then does the shop pack anything. */
    public function yes(string $token)
    {
        Links::accept($token);

        return redirect(url("o/f/$token"));
    }

    /** @param array<string, mixed> $data */
    private function page(string $view, array $data): Response
    {
        $answer = response()->view("public.$view", $data + ['shop' => Shop::row()])->header('Cache-Control', 'private, no-store');
        Shop::leave();

        return $answer;
    }
}
