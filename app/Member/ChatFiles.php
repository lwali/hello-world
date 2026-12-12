<?php

namespace App\Member;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The photos and PDFs sent in the chat between a member and the treasury
 * office (part 10). The file is kept on the "chat" disk (config/filesystems.php:
 * a private folder on the server today, object storage later by changing that
 * disk); the database keeps its key and details and decides who may see it.
 * A key always starts with the church's id, as the database requires.
 */
class ChatFiles
{
    public const DISK = 'chat';

    /** What the database accepts (member_message_attachments.content_type), and the ending each is kept under. */
    public const TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'application/pdf' => 'pdf',
    ];

    public const MAX_FILES = 5;

    public const MAX_KILOBYTES = 10240;

    /** Validation rules for a Livewire property holding the uploads. */
    public static function rules(string $property = 'files'): array
    {
        return [
            $property => 'array|max:'.self::MAX_FILES,
            $property.'.*' => 'file|max:'.self::MAX_KILOBYTES.'|mimetypes:image/jpeg,image/png,image/webp,image/heic,image/heif,application/pdf',
        ];
    }

    /**
     * Keep the uploaded files and describe them the way add_member_message() takes them.
     *
     * @param  array<int, UploadedFile>  $uploads
     * @return list<array{storage_key: string, file_name: string, content_type: string, size_bytes: int, sha256: string}>
     */
    public static function keep(array $uploads, string $churchId): array
    {
        $kept = [];

        foreach ($uploads as $upload) {
            $type = $upload->getMimeType() === 'image/heif' ? 'image/heic' : (string) $upload->getMimeType();
            $key = $churchId.'/chat/'.now()->format('Y/m').'/'.Str::uuid().'.'.self::TYPES[$type];

            Storage::disk(self::DISK)->put($key, file_get_contents($upload->getRealPath()));

            $kept[] = [
                'storage_key' => $key,
                'file_name' => mb_substr(basename((string) $upload->getClientOriginalName()), -120) ?: 'attachment.'.self::TYPES[$type],
                'content_type' => $type,
                'size_bytes' => (int) $upload->getSize(),
                'sha256' => hash_file('sha256', $upload->getRealPath()),
            ];
        }

        return $kept;
    }

    /** The database refused the message: its files are not kept. */
    public static function forget(array $kept): void
    {
        Storage::disk(self::DISK)->delete(array_column($kept, 'storage_key'));
    }

    /** Show a file to someone the database has just said may see it. */
    public static function respond(string $key, string $name, string $type): StreamedResponse
    {
        abort_unless(Storage::disk(self::DISK)->exists($key), 404);

        return Storage::disk(self::DISK)->response($key, $name, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ], 'inline');
    }
}
