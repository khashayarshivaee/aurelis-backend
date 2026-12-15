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
        $kind = match ($file->getMimeType()) {
            'image/jpeg' => 'image','video/mp4' => 'video',default => abort(422, 'Choose a JPEG or MP4.')
        };
        abort_if(($type === 'post' && $kind !== 'image') || ($type === 'reel' && $kind !== 'video'), 422, 'Choose the correct file for this format.');
        $limit = config("publishing.{$kind}_mb");
        abort_if($file->getSize() > 1048576 * ($kind === 'image' ? min(8, $limit) : $limit), 422, 'Upload exceeds the size limit.');
        if ($kind === 'image') {
            [$w,$h] = @getimagesize($file->getPathname()) ?: [0, 0];
            abort_unless($w >= 320 && $w <= 1440 && $h > 0 && $h <= 2560 && @imagecreatefromjpeg($file->getPathname()), 422, 'Use a valid JPEG, 320–1440 px wide.');
        } else {
            [$w,$h] = $this->probe($file, $type);
        }
        $ratio = $w / $h;
        abort_unless(in_array($type, ['reel', 'story']) ? abs($ratio - 9 / 16) < 0.005 : ($ratio >= 0.8 && $ratio <= 1.91), 422, 'Use 9:16 for Stories and Reels, or 4:5 to 1.91:1 for feed media.');

        return $kind;
    }

    private function probe(UploadedFile $file, string $type): array
    {
        try {
            $result = Process::timeout(12)->run([
                config('publishing.ffprobe'), '-v', 'error', '-protocol_whitelist', 'file',
                '-f', 'mov', '-enable_drefs', '0', '-use_absolute_path', '0',
                '-show_entries', 'stream=codec_type,codec_name,width,height,pix_fmt,field_order,bit_rate,avg_frame_rate,sample_rate,channels:format=duration',
                '-of', 'json', $file->getPathname(),
            ]);
        } catch (Throwable) {
            abort(503, 'Video inspection is unavailable. Check FFprobe.');
        }
        abort_if(in_array($result->exitCode(), [126, 127]), 503, 'Install FFprobe before uploading video.');
        $meta = json_decode($result->output(), true);
        $streams = collect($meta['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        $audio = $streams->firstWhere('codec_type', 'audio');
        $duration = (float) ($meta['format']['duration'] ?? 0);
        [$n,$d] = array_pad(explode('/', $video['avg_frame_rate'] ?? ''), 2, 0);
        $fps = (float) $d > 0 ? (float) $n / (float) $d : 0;
        $w = (int) ($video['width'] ?? 0);
        $h = (int) ($video['height'] ?? 0);
        $max = $type === 'reel' ? 900 : 60;
        $validAudio = ! $audio || (
            ($audio['codec_name'] ?? null) === 'aac'
            && in_array($audio['channels'] ?? null, [1, 2], true)
            && ($audio['sample_rate'] ?? null) === '48000'
        );
        $validVideo = ($video['codec_name'] ?? null) === 'h264'
            && ($video['pix_fmt'] ?? null) === 'yuv420p'
            && ($video['field_order'] ?? 'progressive') === 'progressive'
            && (int) ($video['bit_rate'] ?? 0) <= 25000000
            && $w >= 320 && $w <= 1920 && $h > 0 && $h <= 1920
            && $fps >= 23 && $fps <= 60 && $duration >= 3 && $duration <= $max;
        abort_unless(
            $result->successful() && $streams->count() === ($audio ? 2 : 1) && $validAudio && $validVideo,
            422, "Use H.264 MP4, 23–60 fps, optional AAC 48 kHz, 3–{$max} seconds."
        );

        return [$w, $h];
    }

    // Caller holds the primary account row lock until the attachment commits.
    public function store(InstagramPublication $p, UploadedFile $file, string $kind): void
    {
        $disk = Storage::disk('publishing');
        abort_if(PublicationAsset::whereNull('purged_at')->sum('bytes') + $file->getSize() > config('publishing.quota_mb') * 1048576, 422, 'Publishing storage is full. Remove unused drafts.');
        if (! is_dir($disk->path(''))) {
            $disk->makeDirectory('');
        }
        $free = disk_free_space($disk->path(''));
        abort_if($free === false || $free < $file->getSize() + 1073741824, 507, 'Low disk space.');
        $path = Str::uuid().($kind === 'image' ? '.jpg' : '.mp4');
        $disk->putFileAs('', $file, $path);
        $asset = new PublicationAsset;
        $asset->forceFill(['kind' => $kind, 'path' => $path, 'bytes' => $file->getSize(), 'position' => ($p->assets->max('position') ?? 0) + 1]);
        $p->assets()->save($asset);
    }

    public function response(PublicationAsset $asset): BinaryFileResponse
    {
        $disk = Storage::disk('publishing');
        abort_unless($disk->exists($asset->path), 404);

        return response()->file($disk->path($asset->path), ['Content-Type' => $asset->kind === 'image' ? 'image/jpeg' : 'video/mp4', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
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
            if (preg_match('/^[a-f0-9-]{36}\.(jpg|mp4)$/D', $path) && $disk->lastModified($path) < now()->subDay()->timestamp && ! PublicationAsset::where('path', $path)->exists()) {
                $disk->delete($path);
            }
        }
    }
}
