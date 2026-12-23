<?php

namespace App\Domain\Helpdesk;

use App\Domain\Identity\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class TicketAttachments
{
    public const MAX_BYTES = 5242880;

    private const TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'txt' => 'text/plain'];

    public static function store(int $organization, string $ticket, string $actor, string $visibility, ?string $messageId, string $originalName, string $bytes): object
    {
        $size = strlen($bytes);
        abort_if($size < 1 || $size > self::MAX_BYTES, 422, 'Ukuran lampiran harus antara 1 byte dan 5 MB.');
        $ext = strtolower(pathinfo(str_replace('\\', '/', $originalName), PATHINFO_EXTENSION));
        abort_unless(isset(self::TYPES[$ext]), 422, 'Tipe lampiran tidak diizinkan.');
        abort_unless(self::matchesMagic($ext, $bytes), 422, 'Isi file tidak sesuai dengan tipe lampiran.');
        $filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename(str_replace('\\', '/', $originalName)));
        $filename = substr(ltrim($filename, '.'), 0, 160);
        abort_if($filename === '', 422, 'Nama lampiran tidak valid.');
        $id = (string) Str::uuid();
        $key = 'ticket-attachments/'.$organization.'/'.$ticket.'/'.$id.'.'.$ext;
        abort_unless(Storage::disk('local')->put($key, $bytes), 500, 'Lampiran gagal disimpan.');
        DB::table('ticket_attachments')->insert([
            'id' => $id, 'organization_id' => $organization, 'ticket_id' => $ticket, 'message_id' => $messageId,
            'uploaded_by' => $actor, 'visibility' => $visibility, 'filename' => $filename,
            'content_type' => self::TYPES[$ext], 'byte_size' => $size, 'sha256' => hash('sha256', $bytes),
            'storage_key' => $key, 'created_at' => now(),
        ]);
        Audit::record('helpdesk.attachment_stored', $actor, $organization, $id, [
            'ticket_id' => $ticket, 'visibility' => $visibility, 'content_type' => self::TYPES[$ext], 'byte_size' => $size,
        ]);

        return DB::table('ticket_attachments')->where('organization_id', $organization)->where('id', $id)->first();
    }

    public static function contents(object $attachment): string
    {
        $bytes = Storage::disk('local')->get($attachment->storage_key);
        abort_unless(is_string($bytes) && $bytes !== '', 404);

        return $bytes;
    }

    private static function matchesMagic(string $ext, string $bytes): bool
    {
        return match ($ext) {
            'png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'jpg', 'jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
            'pdf' => str_starts_with($bytes, '%PDF-'),
            'txt' => ! str_contains($bytes, "\0") && mb_check_encoding($bytes, 'UTF-8'),
            default => false,
        };
    }
}
