<?php

namespace App\Services\Instagram;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ReplyMedia
{
    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/ogg' => 'ogg', 'video/x-msvideo' => 'avi'];

    public static function valid(UploadedFile $file): bool
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        if (! isset(self::TYPES[$mime]) || $mime !== $file->getMimeType()) {
            return false;
        }
        if (str_starts_with($mime, 'image/')) {
            return $file->getSize() <= 8000000 && (@getimagesize($file->getRealPath())['mime'] ?? null) === $mime;
        }

        return $file->getSize() <= 25000000;
    }

    public function prepare(UploadedFile $file): array
    {
        $mime = $file->getMimeType();
        $name = Str::uuid().'.'.self::TYPES[$mime];
        $url = URL::temporarySignedRoute('reply.media', now()->addMinutes(10), ['name' => $name]);
        // Never send a URL derived from an arbitrary incoming Host header.
        $base = rtrim(config('app.url'), '/');
        if (! str_starts_with($base, 'https://') || ! str_starts_with($url, $base.'/') ||
            ! $file->storeAs('instagram-replies', $name, 'local')) {
            throw new RuntimeException('Media unavailable');
        }

        return ['attachment' => ['type' => explode('/', $mime)[0], 'payload' => ['url' => $url]]];
    }

    public function download(Request $request, string $name): BinaryFileResponse
    {
        $mime = array_search(pathinfo($name, PATHINFO_EXTENSION), self::TYPES, true);
        $disk = Storage::disk('local');
        $path = 'instagram-replies/'.$name;
        abort_unless($request->isSecure() && $mime && $disk->exists($path), 404);

        return response()->file($disk->path($path), ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"])->setPrivate();
    }

    public function cleanup(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files('instagram-replies') as $path) {
            if ($disk->lastModified($path) < now()->subMinutes(12)->timestamp) {
                $disk->delete($path);
            }
        }
    }
}
