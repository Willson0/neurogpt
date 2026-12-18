<?php

namespace App\Services\Generation;

use App\Exceptions\ContentFiltered;
use App\Exceptions\ProviderUnavailable;
use App\Models\AiModel;
use App\Models\Generation;
use App\Services\Telegram\Bot;
use App\Services\Admin\ProviderJournal;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * kie.ai jobs API (https://docs.kie.ai): video models, image-to-video, upscale and background removal.
 * Every model goes through the same two calls, POST /api/v1/jobs/createTask and
 * GET /api/v1/jobs/recordInfo; only the `input` object differs, picked by the `family` option.
 * Source pictures are uploaded to kie's file storage first, because the API takes links, not files.
 */
class KieProvider implements AsyncProvider, Provider
{
    private const MAX_RESULT_BYTES = 80 * 1024 * 1024;

    public function __construct(private readonly KieMusic $music) {}

    private function http(int $timeout = 60): PendingRequest
    {
        $key = config('neurogpt.providers.kie.api_key');
        if (! $key) {
            throw new ProviderUnavailable('KIE_API_KEY is not set');
        }

        return Http::withToken($key)->timeout($timeout)->connectTimeout(15)->acceptJson();
    }

    private function url(string $path): string
    {
        return rtrim(config('neurogpt.providers.kie.base_url'), '/').$path;
    }

    public function chat(AiModel $model, array $messages, ?int $timeout = null): string
    {
        throw new RuntimeException('The kie driver does not serve text');
    }

    /** Blocking variant for a synchronous queue: submit, then poll until the task ends. */
    public function media(Generation $generation, AiModel $model, ?string $inputPath): MediaResult
    {
        $generation->provider_task_id = $this->submit($generation, $model, $inputPath);
        $deadline = time() + (int) config('neurogpt.limits.generation_timeout');

        while (time() < $deadline) {
            sleep(5);
            if ($result = $this->fetch($generation, $model)) {
                return $result;
            }
        }

        throw new RuntimeException('Generation timed out');
    }

    public function submit(Generation $generation, AiModel $model, ?string $inputPath): string
    {
        if (isset($generation->params['music'])) {
            $payload = $this->musicRequest($generation, $inputPath);
        } else {
            $urls = [];
            $videoUrls = [];
            foreach (GenerationService::referencePaths($inputPath) as $path) {
                if (str_ends_with($path, '.mp4')) {
                    $videoUrls[] = $this->streamMediaFile($path, 'mp4', $generation);
                } else {
                    $urls[] = $this->upload($path, $generation);
                }
            }
            $input = $this->input($generation, $model, $urls, $videoUrls);
            if ($videoUrls) {
                $input['reference_video_urls'] = $videoUrls;
            }
            $payload = ['model' => $model->provider_model, 'input' => $input];
        }
        if ($model->isKieImage15()) {
            $payload['model'] = $inputPath ? 'gpt-image/1.5-image-to-image' : 'gpt-image/1.5-text-to-image';
        }

        return $this->taskId($this->create($payload, $generation));
    }

    private function musicRequest(Generation $generation, ?string $inputPath): array
    {
        $fields = $generation->params['music']['upload_fields'] ?? [];
        if (! $fields) {
            return $this->music->request($generation, $inputPath ? $this->uploadMusicFile($inputPath, $generation, audio: true) : null);
        }

        $payload = $this->music->request($generation, null);
        foreach ($fields as $field) {
            $files = $inputPath ? glob($inputPath.'/'.$field.'/*') : [];
            if (! $files) {
                throw new RuntimeException('Missing music references');
            }
            $payload['input'][$field] = array_map(fn ($file) => $this->uploadMusicFile($file, $generation, audio: in_array($field, ['audio_urls', 'upload_url_list'], true)), $files);
        }

        return $payload;
    }

    private function taskId(array $data): string
    {
        $taskId = $data['taskId'] ?? null;
        if ((! is_string($taskId) && ! is_int($taskId)) || (string) $taskId === '') {
            throw new RuntimeException('kie.ai returned no task ID');
        }

        return (string) $taskId;
    }

    public function musicMetadata(Generation $generation): string|MediaResult
    {
        $result = $this->create($this->music->request($generation, null), $generation);
        $music = $generation->params['music'];
        if ($music['operation'] === 'boost_style') {
            return ! empty($result['result']) ? $this->music->style($result['result']) : $this->taskId($result);
        }

        return $this->music->profile((string) ($result['persona_id'] ?? ''), 'style_persona', $music['name']);
    }

    private function create(array $payload, Generation $generation): array
    {
        $res = ProviderJournal::request('kie', 'submit',
            $this->http(), fn ($http) => $http->post($this->url('/api/v1/jobs/createTask'), $payload), generation: $generation);
        $body = $res->json() ?? [];
        $code = (int) ($body['code'] ?? $res->status());
        if (isset($generation->params['music']) && MusicFailure::kieCopyright($res, 'submit')) {
            throw new MusicFailure('copyright', 'Suno copyright restriction');
        }
        if ($code !== 200) {
            $this->refuse($code, (string) ($body['msg'] ?? 'createTask failed'), isset($generation->params['music']));
        }

        return $body['data'] ?? [];
    }

    public function fetch(Generation $generation, AiModel $model): ?MediaResult
    {
        $music = $generation->params['music'] ?? null;
        $taskId = $music ? $this->music->recordId($generation) : $generation->provider_task_id;
        try {
            $res = ProviderJournal::request('kie', 'poll',
                $this->http(30), fn ($http) => $http->get($this->url('/api/v1/jobs/recordInfo'), ['taskId' => $taskId]),
                $model, $generation);
        } catch (\Illuminate\Http\Client\ConnectionException $exception) {
            if ($music) {
                return null;
            }
            throw $exception;
        }
        $body = $res->json() ?? [];
        $code = (int) ($body['code'] ?? $res->status());

        if ($music && MusicFailure::kieCopyright($res, 'poll')) {
            throw new MusicFailure('copyright', 'Suno copyright restriction');
        }

        // Rate limit, maintenance or a hiccup on their side: the task itself is fine, ask again later.
        if ($code !== 200) {
            if (in_array($code, $music ? [400, 401, 402, 403, 404, 413, 422, 451] : [401, 404, 422], true)) {
                $this->refuse($code, (string) ($body['msg'] ?? 'recordInfo failed'), $music !== null);
            }

            return null;
        }

        $data = $body['data'] ?? [];
        $state = $data['state'] ?? '';

        $failedCode = (int) ($data['failCode'] ?? $data['errorCode'] ?? 501);
        if (in_array($state, ['fail', 'failed'], true) && (($music['operation'] ?? null) !== 'voice_retry' || $failedCode === 402)) {
            // Suno uses these terminal codes differently from HTTP upload responses.
            $reason = $music && $failedCode === 408 ? 'rate_limit' : null;
            $this->refuse($failedCode, (string) ($data['failMsg'] ?? $data['errorMessage'] ?? 'Generation failed'), $music !== null, $reason);
        }
        $result = $data['resultJson'] ?? null;
        $result = is_string($result) ? json_decode($result, true) : $result;
        if ($music) {
            return $this->music->finished($generation, $data, is_array($result) ? $result : []);
        }
        if ($state !== 'success') {
            return null;
        }

        $url = self::resultUrl(is_array($result) ? $result : []) ?? self::resultUrl(is_array($data['response'] ?? null) ? $data['response'] : []);
        if (! $url) {
            throw new RuntimeException('kie.ai returned no file');
        }

        return $this->download($url, $generation, $model);
    }

    /** The request body differs per model family; see the model pages under docs.kie.ai/market. */
    private function input(Generation $g, AiModel $model, array $imageUrls, array $videoUrls): array
    {
        $imageUrl = $imageUrls[0] ?? null;
        $opt = $model->options ?? [];
        $quality = isset($g->params['size']) ? null : ($g->params['quality'] ?? null);
        if ($quality !== null && $quality !== 'default') {
            $opt[($opt['family'] ?? '') === 'kling' ? 'mode' : 'resolution'] = $quality;
        }
        $prompt = Str::limit($g->providerPrompt(), 2400, '');
        $format = $g->params['format'] ?? '16:9';
        if ($model->isKieImage15()) {
            return array_filter([
                'prompt' => $prompt,
                'quality' => ($quality && $quality !== 'default') ? $quality : 'medium',
                'aspect_ratio' => match ($format) { '9:16' => '2:3', '16:9' => '3:2', default => $format },
                'input_urls' => $imageUrls ?: null,
            ]);
        }
        $duration = (int) ($g->params['duration'] ?? $opt['duration'] ?? array_key_first($model->durations()) ?? 5);
        $needsImage = fn () => $imageUrl ?? throw new RuntimeException('This model needs a source image');

        return match ($opt['family'] ?? '') {
            'veo' => array_filter([
                'prompt' => $prompt,
                'model' => $opt['tier'] ?? 'veo3_fast',
                'aspect_ratio' => $imageUrl && $g->kind === 'tool' ? 'Auto' : (in_array($format, ['16:9', '9:16'], true) ? $format : '16:9'),
                'resolution' => $opt['resolution'] ?? '720p',
                'duration' => $duration,
                'enable_translation' => true,
                'generation_type' => $imageUrl ? 'FIRST_AND_LAST_FRAMES_2_VIDEO' : 'TEXT_2_VIDEO',
                'image_urls' => $imageUrls ?: null,
            ], fn ($v) => $v !== null),
            'kling' => array_filter([
                'prompt' => $prompt,
                'sound' => true,
                'duration' => (string) $duration,
                'aspect_ratio' => $imageUrl ? null : $format,
                'mode' => $opt['mode'] ?? 'std',
                'multi_shots' => false,
                'image_urls' => $imageUrls ?: null,
            ], fn ($v) => $v !== null),
            'seedance' => array_filter([
                'prompt' => $prompt,
                'resolution' => $opt['resolution'] ?? '480p',
                'aspect_ratio' => $format,
                'duration' => $duration,
                'generate_audio' => true,
                'first_frame_url' => ! $videoUrls && count($imageUrls) === 1 ? $imageUrl : null,
                'reference_image_urls' => $videoUrls || count($imageUrls) > 1 ? ($imageUrls ?: null) : null,
            ], fn ($v) => $v !== null),
            'wan' => array_filter([
                'prompt' => $prompt,
                'resolution' => $opt['resolution'] ?? '720P',
                'aspect_ratio' => $imageUrl ? 'adaptive' : $format,
                'duration' => $duration,
                'audio' => true,
                'first_frame_url' => count($imageUrls) === 1 ? $imageUrl : null,
                'reference_image_urls' => count($imageUrls) > 1 ? $imageUrls : null,
            ], fn ($v) => $v !== null),
            'topaz' => ['image_url' => $needsImage(), 'upscale_factor' => (string) ($opt['factor'] ?? 2)],
            'recraft-bg' => ['image' => $needsImage()],
            default => throw new RuntimeException('Unknown kie model family for '.$model->slug),
        };
    }

    /** Uploads the source picture to kie's temporary storage (kept for 24 hours) and returns its link. */
    private function upload(string $path, Generation $generation): string
    {
        $mime = mime_content_type($path) ?: 'image/jpeg';
        $ext = match ($mime) { 'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg' };

        $res = ProviderJournal::request('kie', 'upload_image', $this->http(120), fn ($http) => $http->post(config('neurogpt.providers.kie.upload_url'), [
            'base64Data' => 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path)),
            'uploadPath' => 'neurogpt/inputs',
            'fileName' => Str::uuid().'.'.$ext,
        ]), generation: $generation);
        $body = $res->json() ?? [];
        $url = $body['data']['downloadUrl'] ?? null;

        if ((int) ($body['code'] ?? $res->status()) !== 200 || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            $this->refuse((int) ($body['code'] ?? $res->status()), 'file upload: '.($body['msg'] ?? 'no link'));
        }

        return $url;
    }

    private function uploadMusicFile(string $path, Generation $generation, bool $audio): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        if (! $audio || in_array($extension, ['mp3', 'wav'], true)) {
            return $this->streamMediaFile($path, $extension, $generation);
        }

        $format = match (mime_content_type($path)) {
            'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'video/mp4' => 'mov',
            'audio/aac' => 'aac',
            'audio/ogg' => 'ogg',
            'audio/flac', 'audio/x-flac' => 'flac',
            'audio/webm', 'video/webm' => 'matroska',
            'audio/mpeg' => 'mp3',
            'audio/x-wav', 'audio/wav' => 'wav',
            default => throw new MusicFailure('audio_format', 'Unsupported audio upload'),
        };
        $converted = tempnam(sys_get_temp_dir(), 'ng-audio-');
        if ($converted === false) {
            throw new RuntimeException('Cannot create temporary audio file');
        }

        try {
            $process = new Process([
                'ffmpeg', '-nostdin', '-loglevel', 'error', '-protocol_whitelist', 'file',
                '-f', $format, '-i', $path, '-map', '0:a:0', '-map_metadata', '-1', '-vn',
                '-c:a', 'libmp3lame', '-ac', '2', '-b:a', '128k', '-fs', '20971520', '-f', 'mp3', '-y', $converted,
            ], timeout: 45);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                throw new MusicFailure('timeout', 'Audio conversion timed out');
            }
            if ($process->getExitCode() === 127) {
                throw new MusicFailure('unavailable', 'Audio converter is unavailable');
            }
            if (! $process->isSuccessful() || ! filesize($converted)) {
                throw new MusicFailure('audio_format', 'Unable to decode audio upload');
            }
            if (filesize($converted) >= 20 * 1024 * 1024) {
                throw new MusicFailure('size', 'Converted audio exceeds the upload limit');
            }

            return $this->streamMediaFile($converted, 'mp3', $generation);
        } finally {
            unlink($converted);
        }
    }

    private function streamMediaFile(string $path, string $extension, Generation $generation): string
    {
        $music = isset($generation->params['music']);
        $stream = fopen($path, 'rb');
        if (! $stream) {
            throw new RuntimeException('Cannot read media upload');
        }
        try {
            $filename = Str::uuid().'.'.$extension;
            $response = ProviderJournal::request('kie', 'upload_media', $this->http(60), fn ($http) => $http->attach('file', $stream, $filename)
                ->post(config('neurogpt.providers.kie.stream_upload_url'), ['uploadPath' => $music ? 'neurogpt/music' : 'neurogpt/inputs', 'fileName' => $filename]), generation: $generation);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($music && MusicFailure::kieCopyright($response, 'upload_media')) {
            throw new MusicFailure('copyright', 'Suno copyright restriction');
        }
        $url = $response->json('data.downloadUrl');
        if ((int) ($response->json('code') ?? $response->status()) !== 200 || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            $this->refuse((int) ($response->json('code') ?? $response->status()), 'media file upload: '.($response->json('msg') ?? 'no download URL'), $music);
        }

        return $url;
    }

    private function download(string $url, Generation $g, AiModel $model): MediaResult
    {
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('kie.ai returned an unsafe link');
        }

        $res = ProviderJournal::request('kie', 'download', Http::timeout(300), fn ($http) => $http->connectTimeout(15)->get($url), $model, $g)->throw();
        $bytes = $res->body();
        if ($bytes === '' || strlen($bytes) > self::MAX_RESULT_BYTES) {
            throw new RuntimeException('The result file is empty or too large');
        }

        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $video = $model->kind === 'video' || config("neurogpt.tools.{$g->tool}.output") === 'video';

        if ($video) {
            return new MediaResult($bytes, in_array($ext, ['mp4', 'mov', 'webm'], true) ? $ext : 'mp4');
        }
        if (! @getimagesizefromstring($bytes)) {
            throw new RuntimeException('kie.ai returned data that is not an image');
        }

        if (isset($g->params['size'])) {
            return ImageNormalizer::export($bytes, $g->params['size']);
        }

        return ImageNormalizer::normalize($bytes, 4096, config("neurogpt.tools.{$g->tool}.output") === 'png');
    }

    /** First https link found under resultUrls / result_urls (at any depth), then originUrls, then any *url* key. */
    public static function resultUrl(array $result): ?string
    {
        $links = [];
        $walk = function (array $node, string $path) use (&$walk, &$links) {
            foreach ($node as $key => $value) {
                $here = is_string($key) ? $path.'/'.$key : $path;
                if (is_array($value)) {
                    $walk($value, $here);
                } elseif (is_string($value) && str_starts_with($value, 'https://')) {
                    $links[] = [$here, $value];
                }
            }
        };
        $walk($result, '');

        foreach (['/result_?urls?/i', '/origin_?urls?/i', '/url/i'] as $pattern) {
            foreach ($links as [$path, $link]) {
                if (preg_match($pattern, $path)) {
                    return $link;
                }
            }
        }

        return null;
    }

    /** @return never */
    private function refuse(int $code, string $message, bool $music = false, ?string $reason = null): never
    {
        $key = (string) config('neurogpt.providers.kie.api_key');
        if ($key !== '') {
            $message = str_replace($key, '<api-key>', $message);
        }
        $message = Str::limit((string) preg_replace('#https?://[^\s"\']+#', '<url>', Bot::scrub($message)), 300);
        if ($music) {
            throw new MusicFailure($reason ?? MusicFailure::providerReason($code, $message), "kie.ai error $code: ".$message);
        }
        if (ProviderJournal::isCopyright($message)) {
            throw new \RuntimeException("kie.ai copyright $code: ".$message);
        }
        if (preg_match('/polic|sensitive|nsfw|violat|prohibit|moderat|safety|flagged|inappropriate|celebrit|minor/i', $message)) {
            throw new ContentFiltered($message);
        }
        if ($code === 402 || preg_match('/insufficient|credits/i', $message)) {
            Log::critical('kie.ai: not enough credits, top up the account', ['message' => $message]);
            throw new ProviderUnavailable('kie.ai account has no credits');
        }
        if (in_array($code, [401, 455, 505], true)) {
            Log::critical('kie.ai refused the request', ['code' => $code, 'message' => $message]);
            throw new ProviderUnavailable("kie.ai is unavailable ($code)");
        }

        throw new RuntimeException("kie.ai error $code: ".Str::limit($message, 300));
    }
}
