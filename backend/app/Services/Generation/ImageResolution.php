<?php

namespace App\Services\Generation;

final class ImageResolution
{
    // Presets specify the longer edge. The selected aspect ratio determines the other one.
    public const PRESETS = ['hd' => 1280, 'fhd' => 1920, '2k' => 2048, 'qhd' => 2560, '4k' => 3840];

    public static function key(string $value): string
    {
        return match (strtolower($value)) {
            'low', '720p' => 'hd',
            'default', 'medium', '1080p', 'full hd', 'fullhd' => 'fhd',
            '1440p' => 'qhd',
            'high', '2160p' => '4k',
            default => strtolower($value),
        };
    }

    /** @return array{int,int} */
    public static function dimensions(string $key, string $format): array
    {
        $long = self::PRESETS[$key];
        [$w, $h] = array_map('intval', explode(':', $format));
        $short = (int) round($long * min($w, $h) / max($w, $h));

        return $w >= $h ? [$long, $short] : [$short, $long];
    }
}
