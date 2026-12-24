<?php

namespace App\Support;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/** Encrypts what concerns the health and the phone of a patient, with a key that is not in the database. */
final class Vault
{
    private static ?Encrypter $box = null;

    public static function lock(null|string|array $value): ?string
    {
        return $value === null || $value === '' || $value === [] ? null : self::box()->encryptString(is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value);
    }

    public static function open(?string $value): ?string
    {
        return $value === null ? null : self::box()->decryptString($value);
    }

    /** @return array<string, mixed> */
    public static function openArray(?string $value): array
    {
        return $value === null ? [] : (json_decode((string) self::open($value), true) ?: []);
    }

    /** Finds a phone without keeping it readable. The shop is part of it, so the same person cannot be matched between shops. */
    public static function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', Shop::id().'|'.self::phone($phone), self::key());
    }

    /** 01712345678, however it was typed. */
    public static function phone(string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', \App\Domain\Calc::digits($phone));

        return preg_match('/^(?:88)?(01\d{9})$/', $digits, $m) ? $m[1] : $digits;
    }

    private static function box(): Encrypter
    {
        return self::$box ??= new Encrypter(self::key(), 'aes-256-gcm');
    }

    private static function key(): string
    {
        $key = base64_decode((string) config('pharmacy.patient_key'), true);

        return is_string($key) && strlen($key) === 32 ? $key : throw new RuntimeException('PATIENT_KEY is not set. Make one with: php artisan pharmacy:key');
    }
}
