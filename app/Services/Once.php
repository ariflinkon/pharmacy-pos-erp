<?php

namespace App\Services;

use App\Support\Shop;
use App\Support\Vault;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/** A thing sent twice happens once. The counter gives every bill a UUID and may send it as often as it likes. */
final class Once
{
    /** @param callable(): array<string, mixed> $do @return array<string, mixed> */
    public static function run(?string $uuid, string $type, callable $do, ?int $deviceAt = null): array
    {
        $uuid = $uuid !== null && Str::isUuid($uuid) ? strtolower($uuid) : (string) Str::uuid();

        try {
            return Books::tx(function () use ($uuid, $type, $do, $deviceAt): array {
                $id = Shop::insert('ops', ['uuid' => $uuid, 'type' => $type, 'device_id' => Shop::device()->id ?? null, 'staff_id' => Shop::staffId(), 'device_at' => $deviceAt === null ? null : gmdate('Y-m-d H:i:s', $deviceAt), 'at' => now()]);
                $answer = $do();
                // An answer can hold the name of a patient, so it is kept locked like the name itself.
                Shop::table('ops')->where('id', $id)->update(['answer' => json_encode(Vault::lock(json_encode($answer, JSON_UNESCAPED_UNICODE)))]);

                return $answer;
            });
        } catch (UniqueConstraintViolationException $e) {
            $kept = Shop::table('ops')->where('uuid', $uuid)->value('answer');

            return $kept === null ? throw $e : Vault::openArray(json_decode($kept, true)) + ['again' => true];
        }
    }
}
