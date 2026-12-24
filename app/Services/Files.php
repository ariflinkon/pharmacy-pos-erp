<?php

namespace App\Services;

use App\Support\Fail;
use App\Support\Shop;
use App\Support\Vault;

/** Pictures and PDFs of a shop. What concerns a patient is encrypted on disk and deletes itself after a time. */
final class Files
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public static function keep(string $subject, ?int $id, string $name, string $bytes, bool $private = false, ?int $months = null): int
    {
        strlen($bytes) > 0 && strlen($bytes) <= 8 * 1024 * 1024 || throw new Fail('BAD_FILE', 'ফাইল সর্বোচ্চ ৮ MB হতে পারবে।', 'A file can have 8 MB at most.');
        // The real kind counts, not the name or what the browser says.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        isset(self::TYPES[$mime]) || throw new Fail('BAD_FILE', 'শুধু ছবি (JPG, PNG, WebP) বা PDF দিন।', 'Only a picture (JPG, PNG, WebP) or a PDF.');
        $path = 'shops/'.Shop::id().'/'.bin2hex(random_bytes(16)).'.'.self::TYPES[$mime].($private ? '.enc' : '');
        $full = storage_path('app/'.$path);
        is_dir(dirname($full)) || mkdir(dirname($full), 0750, true);
        file_put_contents($full, $private ? Vault::lock(base64_encode($bytes)) : $bytes);

        return Shop::insert('files', ['subject' => $subject, 'subject_id' => $id, 'name' => mb_substr(basename($name), 0, 200), 'mime' => $mime, 'bytes' => strlen($bytes), 'path' => $path, 'private' => $private,
            'delete_after' => $months === null ? null : now()->addMonths($months), 'at' => now()]);
    }

    public static function read(object $file): string
    {
        $bytes = @file_get_contents(storage_path('app/'.$file->path));
        $bytes !== false || throw Fail::missing('files');

        return $file->private ? (string) base64_decode((string) Vault::open($bytes)) : $bytes;
    }

    public static function delete(object $file): void
    {
        @unlink(storage_path('app/'.$file->path));
        Shop::table('files')->where('id', $file->id)->delete();
    }

    /** @return list<array<string, mixed>> */
    public static function of(string $subject, int $id): array
    {
        return Shop::table('files')->where(['subject' => $subject, 'subject_id' => $id])->get(['id', 'name', 'mime', 'bytes', 'at'])->map(fn (object $f): array => (array) $f)->all();
    }
}
