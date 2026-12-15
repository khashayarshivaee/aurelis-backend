<?php

namespace App\Publishing;

use App\Models\InstagramPublication;
use App\Models\PublicationAsset;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class Uploads
{
    public function inspect(UploadedFile $file, string $type): string
    {
        abort_unless($file->isValid(), 422, 'The upload was interrupted. Try again.');
        $extension = match (mime_content_type($file->getPathname())) {
            'image/jpeg' => 'jpg',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            default => abort(422, 'Choose a JPEG, MP4 or MOV file.'),
        };
        $image = $extension === 'jpg';
        abort_if(($type === 'post' && ! $image) || ($type === 'reel' && $image), 422, 'Choose the correct file for this format.');
        $limit = $image ? min(8, config('publishing.image_mb')) : config('publishing.video_mb');
        abort_if($file->getSize() > 1048576 * $limit, 422, 'Upload exceeds the size limit.');

        if ($image) {
            $info = @getimagesize($file->getPathname());
            abort_unless(($info[2] ?? null) === IMAGETYPE_JPEG && $info[0] > 0 && $info[1] > 0, 422, 'Use a valid JPEG image.');
        } else {
            $this->verifyVideo($file);
        }

        return $extension;
    }

    private function verifyVideo(UploadedFile $file): void
    {
        try {
            // Require a video stream, excluding cover art. Meta determines publishing compatibility.
            $result = Process::timeout(12)->run([
                config('publishing.ffprobe'), '-v', 'error', '-protocol_whitelist', 'file',
                '-f', 'mov', '-enable_drefs', '0', '-use_absolute_path', '0',
                '-select_streams', 'V:0', '-show_entries', 'stream=codec_type',
                '-of', 'json', $file->getPathname(),
            ]);
        } catch (Throwable) {
            abort(503, 'Video inspection is unavailable. Check FFprobe.');
        }
        abort_if(in_array($result->exitCode(), [126, 127]), 503, 'Install FFprobe before uploading video.');
        $meta = json_decode($result->output(), true);
        abort_unless($result->successful() && ($meta['streams'][0]['codec_type'] ?? null) === 'video', 422, 'Choose an MP4 or MOV containing video.');
    }

    // Caller holds the primary account row lock until the attachment commits.
    public function store(InstagramPublication $p, UploadedFile $file, string $extension): void
    {
        $disk = Storage::disk('publishing');
        abort_if(PublicationAsset::whereNull('purged_at')->sum('bytes') + $file->getSize() > config('publishing.quota_mb') * 1048576, 422, 'Publishing storage is full. Remove unused drafts.');
        if (! is_dir($disk->path(''))) {
            $disk->makeDirectory('');
        }
        $free = disk_free_space($disk->path(''));
        abort_if($free === false || $free < $file->getSize() + 1073741824, 507, 'Low disk space.');
        $kind = match ($extension) {
            'jpg' => 'image',
            'mp4', 'mov' => 'video',
        };
        $path = Str::uuid().'.'.$extension;
        $disk->putFileAs('', $file, $path);
        $asset = new PublicationAsset;
        $asset->forceFill(['kind' => $kind, 'path' => $path, 'bytes' => $file->getSize(), 'position' => ($p->assets->max('position') ?? 0) + 1]);
        $p->assets()->save($asset);
    }

    public function response(PublicationAsset $asset): BinaryFileResponse
    {
        $disk = Storage::disk('publishing');
        abort_unless($disk->exists($asset->path), 404);

        $mime = match (pathinfo($asset->path, PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg',
            'mov' => 'video/quicktime',
            'mp4' => 'video/mp4',
            default => abort(404),
        };

        return response()->file($disk->path($asset->path), ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }

    public function cleanup(): void
    {
        $disk = Storage::disk('publishing');
        PublicationAsset::whereNull('purged_at')->whereHas('publication', fn ($q) => $q->withTrashed()->whereIn('status', ['published', 'cancelled'])->where('updated_at', '<', now()->subDays(7)))->eachById(function (PublicationAsset $asset) use ($disk): void {
            $disk->delete($asset->path);
            $asset->purged_at = now();
            $asset->saveOrFail();
        });
        foreach ($disk->files() as $path) {
            if (preg_match('/^[a-f0-9-]{36}\.(jpg|mp4|mov)$/D', $path) && $disk->lastModified($path) < now()->subDay()->timestamp && ! PublicationAsset::where('path', $path)->exists()) {
                $disk->delete($path);
            }
        }
    }
}
