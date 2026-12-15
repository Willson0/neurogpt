<?php

namespace App\Services\Generation;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class VideoReferences
{
    /** Keep shared originals intact. Return the first local path in a job-specific .refs directory. */
    public static function prepare(string $first, int $seconds): ?string
    {
        $paths = GenerationService::referencePaths($first);
        if (! array_filter($paths, fn ($path) => str_ends_with($path, '.mp4'))) {
            return null;
        }
        if ($seconds < 1) {
            throw new RuntimeException('Invalid video duration');
        }

        $disk = Storage::disk('local');
        $dir = 'inputs/'.Str::uuid().'.refs';
        $disk->makeDirectory($dir);
        try {
            foreach ($paths as $path) {
                $target = $disk->path($dir.'/'.basename($path));
                if (! str_ends_with($path, '.mp4')) {
                    if (! copy($path, $target)) {
                        throw new RuntimeException('Cannot copy reference image');
                    }

                    continue;
                }

                // Re-encode on an integral frame grid so even non-keyframe cuts end at the limit.
                $process = new Process([
                    'ffmpeg', '-nostdin', '-loglevel', 'error', '-xerror', '-protocol_whitelist', 'file',
                    '-f', 'mov', '-threads', '2', '-i', $path, '-t', (string) $seconds,
                    '-map', '0:V:0', '-map', '0:a:0?', '-map_metadata', '-1', '-map_chapters', '-1',
                    '-vf', 'fps=30,pad=ceil(iw/2)*2:ceil(ih/2)*2', '-pix_fmt', 'yuv420p',
                    '-c:v', 'libx264', '-threads', '2', '-preset', 'veryfast', '-crf', '20',
                    '-c:a', 'aac', '-movflags', '+faststart', '-abort_on', 'empty_output_stream', $target,
                ], timeout: 120);
                $process->mustRun();
            }

            return $dir.'/'.basename($first);
        } catch (Throwable $e) {
            $disk->deleteDirectory($dir);
            throw $e;
        }
    }
}
