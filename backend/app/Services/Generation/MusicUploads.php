<?php

namespace App\Services\Generation;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MusicUploads
{
    private const MAX_FILE = 20 * 1024 * 1024;
    private const MAX_TOTAL = 50 * 1024 * 1024;

    private function path(Request $request, string $id): string
    {
        return 'music-uploads/'.$request->user()->id.'-'.$id;
    }

    public function append(Request $request)
    {
        abort_unless(config('neurogpt.features.songs'), 404);
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'offset' => ['required', 'integer', 'min:0', 'max:'.self::MAX_FILE],
            'chunk' => ['required', 'file', 'max:896'],
        ]);
        $offset = (int) $data['offset'];
        $size = $data['chunk']->getSize();
        if (! $size || $offset + $size > self::MAX_FILE) {
            throw ValidationException::withMessages(['chunk' => 'Загрузите непустой файл до 20 МБ.']);
        }

        $this->locked($request, function () use ($request, $data, $offset, $size) {
            $disk = Storage::disk('local');
            $disk->makeDirectory('music-uploads');
            $path = $disk->path($this->path($request, $data['id']));
            $length = is_file($path) ? filesize($path) : 0;
            // A retry after a lost response must not duplicate bytes.
            if ($length === $offset + $size) {
                abort_unless(file_get_contents($path, false, null, $offset) === $data['chunk']->get(), 409);

                return;
            }
            abort_unless($length === $offset, 409);
            $pending = glob($disk->path($this->path($request, '*')));
            abort_if(! $offset && count($pending) >= 30, 429);
            abort_if(array_sum(array_map('filesize', $pending)) + $size > 2 * self::MAX_TOTAL, 429);
            abort_unless(file_put_contents($path, $data['chunk']->get(), FILE_APPEND) === $size, 503);
        });

        return response()->noContent();
    }

    // Serialise append and claim for this user only. Never hold the lock during billing.
    private function locked(Request $request, callable $action): void
    {
        Cache::lock('music-uploads:'.$request->user()->id, 15)->block(5, $action);
    }

    public function withFiles(Request $request, callable $submit)
    {
        if (! $request->has('music_files')) {
            return $submit($request);
        }

        $items = $request->validate([
            'music_files' => ['required', 'array', 'list', 'max:10'],
            'music_files.*.id' => ['required', 'uuid', 'distinct'],
            'music_files.*.size' => ['required', 'integer', 'min:1', 'max:'.self::MAX_FILE],
            'music_files.*.field' => ['required', 'in:file,mashup_files,image_urls,video_urls,audio_urls'],
        ])['music_files'];
        if (array_sum(array_column($items, 'size')) > self::MAX_TOTAL) {
            throw ValidationException::withMessages(['music_files' => 'Общий размер файлов — до 50 МБ.']);
        }
        $disk = Storage::disk('local');
        $claimed = [];
        $files = [];
        try {
            $this->locked($request, function () use ($items, $request, $disk, &$claimed) {
                foreach ($items as $item) {
                    $path = $this->path($request, $item['id']);
                    $tmp = 'music-uploads/claimed-'.Str::uuid();
                    if (! $disk->exists($path) || ! $disk->move($path, $tmp)) {
                        throw ValidationException::withMessages(['music_files' => 'Загрузка устарела. Отправьте файлы ещё раз.']);
                    }
                    $claimed[] = $tmp;
                }
            });
            foreach ($items as $index => $item) {
                $file = new UploadedFile($disk->path($claimed[$index]), 'upload', null, null, true);
                if ($file->getSize() !== (int) $item['size']) {
                    throw ValidationException::withMessages(['music_files' => 'Файл загружен не полностью. Повторите отправку.']);
                }
                $field = $item['field'];
                if ($field === 'file') {
                    $files['file'] = $file;
                } elseif ($field === 'mashup_files') {
                    $files['mashup_files'][] = $file;
                } else {
                    $files['references'][$field][] = $file;
                }
            }

            // Use a fresh file bag so Laravel validates the assembled files, including MIME and size.
            $copy = Request::createFrom($request);
            $copy->files->replace($files);

            return $submit($copy);
        } finally {
            $disk->delete($claimed);
        }
    }

    public function prune(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files('music-uploads') as $path) {
            if ($disk->exists($path) && $disk->lastModified($path) < time() - 3600) {
                $disk->delete($path);
            }
        }
    }
}
