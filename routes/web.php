<?php

use App\Http\Api\SiteApi;
use App\Http\PublicPages;
use App\Http\WebPages;
use Illuminate\Support\Facades\Route;

/*
| There is no session and no form token here. The forms below act for whoever holds the link, never for somebody signed in,
| and everything a signed-in person does goes through the API with its own header.
*/
Route::get('sw.js', [WebPages::class, 'worker']);
Route::get('app.webmanifest', [WebPages::class, 'manifest']);
Route::get('brand/{file}', [WebPages::class, 'brand']);
Route::get('mark/{colour}.svg', [WebPages::class, 'mark'])->where('colour', '[0-9a-fA-F]{6}');
Route::get('login', [WebPages::class, 'login'])->middleware('throttle:30,1');
Route::get('demo', [WebPages::class, 'demo'])->middleware('throttle:20,1');
Route::get('sso', [WebPages::class, 'sso'])->middleware('throttle:30,1');
Route::get('admin/login', [WebPages::class, 'adminLogin'])->middleware('throttle:30,1');

Route::post('site/{what}', SiteApi::class)->where('what', '[a-z/-]+')->middleware('throttle:300,1');

Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('l/{token}', [PublicPages::class, 'link']);
    Route::post('l/{token}', [PublicPages::class, 'photo']);
    Route::post('l/{token}/t', [PublicPages::class, 'degrees']);
    Route::get('o/f/{token}', [PublicPages::class, 'follow']);
    Route::post('o/f/{token}', [PublicPages::class, 'yes']);
    Route::get('o/{slug}', [PublicPages::class, 'shop']);
});
Route::post('o/{slug}', [PublicPages::class, 'request'])->middleware('throttle:6,10');

Route::fallback([WebPages::class, 'app']);
