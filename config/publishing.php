<?php

return [
    'image_mb' => (int) env('PUBLISH_IMAGE_MB', 8),
    'video_mb' => (int) env('PUBLISH_VIDEO_MB', 64),
    'quota_mb' => (int) env('PUBLISH_QUOTA_MB', 2048),
    'ffprobe' => env('PUBLISH_FFPROBE', 'ffprobe'),
];
