<?php

namespace Tests\Feature;

use App\Models\AiModel;
use App\Models\Generation;
use App\Models\User;
use App\Services\Generation\FakeProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class MusicTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['neurogpt.features.songs' => true, 'neurogpt.providers.kie.api_key' => 'music-test']);
        AiModel::where('kind', 'song')->where('slug', 'like', 'suno-%')->update(['is_active' => true, 'driver' => 'kie']);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/*/getUserProfilePhotos' => Http::response(['ok' => true, 'result' => ['photos' => []]])]);
    }

    private function audio(): string
    {
        return app(FakeProvider::class)->media(new Generation(['kind' => 'song']), new AiModel, null)->bytes;
    }

    public function test_mashup_accepts_two_twenty_mib_files_in_small_requests(): void
    {
        $this->user(101, 1000);
        Queue::fake();
        $files = [];
        $size = 20 * 1024 * 1024;
        $audio = $this->audio();
        foreach (['a', 'b'] as $fill) {
            $id = (string) Str::uuid();
            for ($offset = 0; $offset < $size; $offset += 896 * 1024) {
                $part = str_pad($offset ? '' : $audio, min(896 * 1024, $size - $offset), $fill);
                $this->as(101)->post('/api/music/chunk', [
                    'id' => $id, 'offset' => $offset,
                    'chunk' => UploadedFile::fake()->createWithContent('part', $part),
                ])->assertNoContent();
            }
            $files[] = ['id' => $id, 'size' => $size, 'field' => 'mashup_files'];
        }
        $this->assertSame(1000, User::findOrFail(101)->balance);
        $payload = ['operation' => 'mashup', 'title' => 'Mix', 'style' => 'Pop', 'music_files' => $files];
        $id = $this->as(101)->postJson('/api/music', $payload)->assertCreated()->json('data.0.id');
        $disk = Storage::disk('local');
        $paths = $disk->allFiles(Generation::findOrFail($id)->input_path);
        $this->assertCount(2, $paths);
        foreach (['a', 'b'] as $index => $fill) {
            $this->assertSame($size, $disk->size($paths[$index]));
            $this->assertSame($fill, file_get_contents($disk->path($paths[$index]), false, null, -1));
        }
        $this->assertSame([], $disk->files('music-uploads'));
        $this->as(101)->postJson('/api/music', $payload)->assertUnprocessable();
        $this->assertSame(1, Generation::count());
    }

    public function test_music_chunks_are_private_retryable_and_checked_before_billing(): void
    {
        $this->user(101, 100);
        $this->user(102, 100);
        $id = (string) Str::uuid();
        $audio = $this->audio();
        for ($i = 0; $i < 2; $i++) {
            $this->as(101)->post('/api/music/chunk', [
                'id' => $id, 'offset' => 0, 'chunk' => UploadedFile::fake()->createWithContent('part', $audio),
            ])->assertNoContent();
        }
        $disk = Storage::disk('local');
        $this->assertSame(strlen($audio), $disk->size('music-uploads/101-'.$id));
        $payload = ['operation' => 'voice_phrase', 'music_files' => [
            ['id' => $id, 'size' => strlen($audio), 'field' => 'file'],
        ]];
        $this->as(102)->postJson('/api/music', $payload)->assertUnprocessable();
        $payload['music_files'][0]['size']++;
        $this->as(101)->postJson('/api/music', $payload)->assertUnprocessable();
        $this->assertSame([], $disk->files('music-uploads'));
        $this->assertSame(100, User::findOrFail(101)->balance);
        $this->assertSame(0, Generation::count());
    }

    public function test_missing_chunks_and_oversized_files_are_rejected_and_stale_parts_are_pruned(): void
    {
        $this->user(101, 100);
        $id = (string) Str::uuid();
        $chunk = fn () => UploadedFile::fake()->createWithContent('part', 'data');
        $this->as(101)->post('/api/music/chunk', [
            'id' => $id, 'offset' => 999, 'chunk' => $chunk(),
        ])->assertStatus(409);
        $this->as(101)->post('/api/music/chunk', [
            'id' => $id, 'offset' => 20 * 1024 * 1024 - 1, 'chunk' => $chunk(),
        ])->assertUnprocessable();
        $this->as(101)->post('/api/music/chunk', [
            'id' => $id, 'offset' => 0, 'chunk' => $chunk(),
        ])->assertNoContent();

        $disk = Storage::disk('local');
        $path = 'music-uploads/101-'.$id;
        $uploads = app(\App\Services\Generation\MusicUploads::class);
        $uploads->prune();
        $disk->assertExists($path);
        touch($disk->path($path), time() - 3700);
        clearstatcache();
        $uploads->prune();
        $disk->assertMissing($path);
    }

    public function test_chunked_voice_and_reference_uploads_keep_their_contents_and_mime_checks(): void
    {
        $this->user(101, 1000);
        Queue::fake();
        $disk = Storage::disk('local');
        $audio = $this->audio();
        $upload = function (string $field, string $bytes) {
            $id = (string) Str::uuid();
            $this->as(101)->post('/api/music/chunk', [
                'id' => $id, 'offset' => 0, 'chunk' => UploadedFile::fake()->createWithContent('part', $bytes),
            ])->assertNoContent();

            return ['id' => $id, 'field' => $field, 'size' => strlen($bytes)];
        };
        $voice = ['operation' => 'voice_phrase', 'start' => 0, 'end' => 5];
        $this->as(101)->postJson('/api/music', $voice + [
            'music_files' => [$upload('file', 'invalid audio')],
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        $id = $this->as(101)->postJson('/api/music', $voice + [
            'music_files' => [$upload('file', $audio)],
        ])->assertCreated()->json('data.0.id');
        $this->assertSame($audio, $disk->get(Generation::findOrFail($id)->input_path));
        $id = $this->as(101)->postJson('/api/music', [
            'operation' => 'generate', 'music_files' => [$upload('audio_urls', $audio)],
        ])->assertCreated()->json('data.0.id');
        $paths = $disk->files(Generation::findOrFail($id)->input_path.'/audio_urls');
        $this->assertSame($audio, $disk->get($paths[0]));
        $this->assertSame([], $disk->files('music-uploads'));
    }

    public function test_suno_variants_can_be_played_downloaded_and_sent_individually(): void
    {
        $this->user(101, 100);
        $audio = $this->audio();
        Http::fake([
            'api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 200, 'data' => ['taskId' => 'song-1']]),
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => [
                'state' => 'success', 'response' => ['data' => [
                    ['id' => 'take-1', 'title' => 'Ночной выезд', 'audio_url' => 'https://media.example.test/take-1.wav', 'duration' => 150],
                    ['id' => 'take-2', 'title' => 'Ночной выезд', 'audio_url' => 'https://media.example.test/take-2.wav', 'duration' => 144],
                ]],
            ]]),
            'media.example.test/*' => fn () => Http::response($audio, 200, ['Content-Type' => 'audio/wav']),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);
        $result = $this->as(101)->postJson('/api/music', [
            'operation' => 'generate', 'model' => 'suno-v6', 'custom_mode' => true, 'instrumental' => false,
            'title' => 'Ночной выезд', 'style' => 'Synthwave', 'lyrics' => "[Verse]\nТекст песни",
            'duration' => 150, 'variety' => 0, 'style_weight' => 0.75, 'vocal_gender' => 'f',
        ])->assertCreated();
        $id = $result->json('data.0.id');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/createTask') && $request['model'] === 'ai-music-api/generate' && $request['input'] === [
            'custom_mode' => true, 'instrumental' => false, 'title' => 'Ночной выезд', 'style' => 'Synthwave',
            'lyrics' => "[Verse]\nТекст песни", 'vocal_gender' => 'f', 'style_weight' => 0.75, 'variety' => 0,
            'duration' => 150, 'model' => 'V6',
        ]);
        $generation = Generation::findOrFail($id);
        $this->assertSame('done', $generation->status);
        $this->assertSame('take-2', $generation->music_result['tracks'][1]['id']);
        Storage::disk('public')->assertExists($generation->music_result['tracks'][1]['path']);
        $this->assertSame(70, User::findOrFail(101)->balance);
        $result = $this->as(101)->getJson('/api/generations/'.$id)->assertOk()
            ->assertJsonCount(2, 'data.music.tracks')->assertJsonPath('data.music.tracks.1.editable', true);
        $this->as(101)->get('/api/music/'.$id.'/tracks/1/download')->assertDownload('neurogpt-'.$id.'-2.wav');
        $this->get($result->json('data.music.tracks.1.download_url'))->assertDownload('neurogpt-'.$id.'-2.wav')
            ->assertHeader('Access-Control-Allow-Origin', 'https://web.telegram.org');
        $this->getJson('/api/music/download/'.$id.'/1')->assertForbidden();
        $this->as(102)->getJson('/api/music/'.$id.'/tracks/1/download')->assertNotFound();
        $this->as(102)->postJson('/api/music/'.$id.'/tracks/1/send')->assertNotFound();
        $this->as(102)->postJson('/api/music', ['operation' => 'extend', 'source_id' => $id])->assertNotFound();
        $beforeSend = Http::recorded()->count();
        $this->as(101)->postJson('/api/music/'.$id.'/tracks/1/send')->assertOk()->assertJsonPath('sent', true);
        [$intro, $document] = Http::recorded()->skip($beforeSend)->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertStringEndsWith('/sendMessage', $intro->url());
        $this->assertSame("Ваше аудио готово!\n\nВариант 2 — «Ночной выезд»", $intro['text']);
        $this->assertStringEndsWith('/sendDocument', $document->url());
        $this->assertStringContainsString('Вариант 2 — Ночной выезд.wav', $document->body());

        $beforeSend = Http::recorded()->count();
        $this->as(101)->postJson('/api/music', [
            'operation' => 'generate', 'prompt' => 'Ночь', 'auto_send' => true,
        ])->assertCreated();
        $telegram = Http::recorded()->skip($beforeSend)->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => str_ends_with($request->url(), '/sendMessage') || str_ends_with($request->url(), '/sendDocument'))
            ->values();
        $this->assertCount(3, $telegram);
        $this->assertStringEndsWith('/sendMessage', $telegram[0]->url());
        $this->assertSame("Ваше аудио готово!\n\nВариант 1 — «Ночной выезд»\nВариант 2 — «Ночной выезд»", $telegram[0]['text']);
        $this->assertStringContainsString('Вариант 1 — Ночной выезд.wav', $telegram[1]->body());
        $this->assertStringContainsString('Вариант 2 — Ночной выезд.wav', $telegram[2]->body());
    }

    public function test_lyrics_and_graphic_cover_are_priced_separately_and_failure_refunds(): void
    {
        $user = $this->user(101, 100);
        $song = Generation::create([
            'user_id' => $user->id, 'kind' => 'song', 'status' => 'done', 'cost' => 30,
            'result_path' => 'generations/song.wav',
        ]);
        Storage::disk('public')->put($song->result_path, $this->audio());
        $file = UploadedFile::fake()->image('cover.png');
        $image = file_get_contents($file->getPathname());
        config([
            'neurogpt.providers.openai.api_key' => 'hydra-test',
            'neurogpt.providers.openai.base_url' => 'https://api.hydraai.ru/v1',
            'neurogpt.providers.openai.image_size' => 'ratio',
        ]);
        Http::fake([
            'api.telegram.org/*/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 73]]),
            'api.telegram.org/*/sendDocument' => Http::response(['ok' => true, 'result' => ['message_id' => 74]]),
            'api.hydraai.ru/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => "[Verse]\nКуплет"]]]]),
            'api.hydraai.ru/v1/images/generations' => Http::sequence()
                ->push(['data' => [['b64_json' => base64_encode($image)]]])
                ->push(['error' => ['message' => 'Unavailable']], 503),
        ]);
        $lyric = $this->as(101)->postJson('/api/music', ['operation' => 'lyrics', 'prompt' => 'Песня о море'])
            ->assertCreated()->json('data.0.id');
        $this->as(101)->getJson('/api/generations/'.$lyric)->assertJsonPath('data.music.lyrics.0.text', "[Verse]\nКуплет");
        $cover = $this->as(101)->postJson('/api/music', ['operation' => 'cover', 'source_id' => $song->id, 'prompt' => 'Море ночью'])
            ->assertCreated()->json('data.0.id');
        $this->as(101)->getJson('/api/generations/'.$cover)->assertJsonPath('data.music.parent_id', $song->id);
        Storage::disk('public')->assertExists(Generation::findOrFail($cover)->result_path);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendPhoto') && str_contains($r->body(), 'Обложка'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendDocument')
            && str_contains($r->body(), '"message_id":73') && str_contains($r->body(), '.wav'));
        $failed = $this->as(101)->postJson('/api/music', ['operation' => 'cover', 'source_id' => $song->id, 'prompt' => 'Море ночью'])
            ->assertCreated()->json('data.0.id');
        $this->assertSame('failed', Generation::findOrFail($failed)->status);
        $this->assertSame(80, $user->refresh()->balance);
        Http::assertSent(fn ($r) => $r->url() === 'https://api.hydraai.ru/v1/images/generations' && $r['size'] === '1:1');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'api.kie.ai'));
    }

    public function test_cover_from_library_uses_owned_provider_ids_and_reports_copyright(): void
    {
        $user = $this->user(101, 100);
        $song = Generation::create([
            'user_id' => $user->id, 'kind' => 'song', 'status' => 'done', 'cost' => 30,
            'provider_task_id' => 'source-task',
            'music_result' => ['tracks' => [['path' => 'generations/source.wav', 'id' => 'source-track']]],
        ]);
        Http::fake([
            'api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 422, 'msg' => 'Copyright protected track']),
        ]);
        $payload = ['operation' => 'cover_audio', 'source_id' => $song->id, 'style' => 'Synthwave'];
        $this->as(102)->postJson('/api/music', $payload)->assertNotFound();
        $id = $this->as(101)->postJson('/api/music', $payload)->assertCreated()->json('data.0.id');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/createTask') && $request['model'] === 'ai-music-api/upload-and-cover-audio'
            && $request['input']['task_id'] === 'source-task' && $request['input']['audio_id'] === 'source-track'
            && ! isset($request['input']['upload_url']));
        $this->as(101)->getJson('/api/generations/'.$id)->assertJsonPath('data.error', 'copyright');
        $this->assertSame(100, $user->refresh()->balance);
    }

    public function test_custom_voice_becomes_a_reusable_profile_after_phrase_verification(): void
    {
        $this->user(101, 100);
        $audio = $this->audio();
        Http::fake([
            'kieai.redpandaai.co/api/file-stream-upload' => Http::response(['code' => 200, 'data' => ['downloadUrl' => 'https://media.example.test/input.wav']]),
            'api.kie.ai/api/v1/jobs/createTask' => fn ($request) => Http::response(['code' => 200, 'data' => ['taskId' => match ($request['model']) {
                'ai-music-api/validation-phrase' => 'phrase-id',
                'ai-music-api/create-voice' => 'verification-job',
                'ai-music-api/generate' => 'song-id',
            }]]),
            'api.kie.ai/api/v1/jobs/recordInfo?taskId=phrase-id' => Http::sequence()
                ->push(['code' => 200, 'data' => ['state' => 'generating', 'resultJson' => '{"data":{"verify_phrase_text":"Read these words"}}']])
                ->push(['code' => 200, 'data' => ['state' => 'success']]),
            'api.kie.ai/api/v1/jobs/recordInfo?taskId=song-id' => Http::response(['code' => 200, 'data' => [
                'state' => 'success', 'response' => ['data' => [['id' => 'audio', 'audio_url' => 'https://media.example.test/audio.wav']]],
            ]]),
            'media.example.test/audio.wav' => Http::response($audio),
        ]);
        $first = $this->as(101)->post('/api/music', [
            'operation' => 'voice_phrase', 'start' => '0', 'end' => '5',
            'file' => UploadedFile::fake()->createWithContent('voice.wav', $audio),
        ])->assertCreated()->json('data.0.id');
        $this->as(101)->getJson('/api/generations/'.$first)->assertJsonPath('data.music.phrase', 'Read these words');

        $voice = $this->as(101)->post('/api/music', [
            'operation' => 'voice_create', 'source_id' => $first, 'title' => 'Мой голос',
            'file' => UploadedFile::fake()->createWithContent('check.wav', $audio),
        ])->assertCreated()->json('data.0.id');
        $this->as(101)->getJson('/api/music/profiles')->assertJsonPath('data.0.id', $voice);
        $this->as(102)->getJson('/api/music/profiles')->assertJsonCount(0, 'data');
        $this->as(101)->postJson('/api/music', [
            'operation' => 'generate', 'profile_id' => $voice, 'custom_mode' => true,
            'title' => 'Новая песня', 'style' => 'Pop',
        ])->assertCreated();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/createTask') && $r['model'] === 'ai-music-api/generate'
            && ($r['input']['persona_id'] ?? '') === 'phrase-id' && $r['input']['persona_model'] === 'voice_persona');
        Storage::disk('local')->assertMissing(Generation::findOrFail($voice)->input_path);
    }

    public function test_uploaded_music_references_are_forwarded_as_provider_urls_then_removed(): void
    {
        $this->user(101, 100);
        $audio = $this->audio();
        $wav = fn () => UploadedFile::fake()->createWithContent('take.wav', $audio);
        Http::fake([
            'kieai.redpandaai.co/api/file-stream-upload' => Http::sequence()
                ->push(['code' => 200, 'data' => ['downloadUrl' => 'https://example.test/reference.png']])
                ->push(['code' => 200, 'data' => ['downloadUrl' => 'https://example.test/reference.wav']]),
            'api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 200, 'data' => ['taskId' => 'with-refs']]),
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => ['state' => 'fail', 'failMsg' => 'Test failure']]),
        ]);

        $id = $this->as(101)->post('/api/music', [
            'operation' => 'generate',
            'references' => ['image_urls' => [UploadedFile::fake()->image('ref.png')], 'audio_urls' => [$wav()]],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/createTask')
            && $request['input']['image_urls'] === ['https://example.test/reference.png']
            && $request['input']['audio_urls'] === ['https://example.test/reference.wav']);
        $g = Generation::findOrFail($id);
        $this->assertSame('failed', $g->status);
        Storage::disk('local')->assertMissing($g->input_path);
        $this->assertSame(100, User::findOrFail(101)->balance);
    }

    public function test_m4a_recordings_are_uploaded_to_suno_as_mp3(): void
    {
        if (! (new \Symfony\Component\Process\ExecutableFinder)->find('ffmpeg')) {
            $this->markTestSkipped('FFmpeg is required for audio conversion.');
        }
        $path = tempnam(sys_get_temp_dir(), 'ng-test-audio-');
        try {
            (new \Symfony\Component\Process\Process([
                'ffmpeg', '-loglevel', 'error', '-f', 'wav', '-i', 'pipe:0',
                '-c:a', 'aac', '-f', 'ipod', '-y', $path,
            ], input: $this->audio()))->mustRun();
            $file = new UploadedFile($path, 'voice.m4a', 'audio/mp4', null, true);
            $this->user(101, 100);
            $uploaded = null;
            Http::fake([
                'kieai.redpandaai.co/api/file-stream-upload' => function ($request) use (&$uploaded) {
                    $uploaded = $request->body();

                    return Http::response(['code' => 200, 'data' => ['downloadUrl' => 'https://example.test/voice.mp3']]);
                },
                'api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 200, 'data' => ['taskId' => 'apple-voice']]),
                'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => [
                    'state' => 'generating', 'resultJson' => '{"data":{"verify_phrase_text":"Проверка голоса"}}',
                ]]),
            ]);
            $id = $this->as(101)->post('/api/music', [
                'operation' => 'voice_phrase', 'start' => 0, 'end' => 1, 'file' => $file,
            ], ['Accept' => 'application/json'])->assertCreated()->json('data.0.id');
            $this->as(101)->getJson('/api/generations/'.$id)->assertJsonPath('data.music.phrase', 'Проверка голоса');
            $this->assertNotNull($uploaded);
            $this->assertStringContainsString('.mp3"', $uploaded);
            $this->assertStringContainsString('ID3', $uploaded);
            Http::assertSent(fn ($r) => str_ends_with($r->url(), '/createTask') && $r['input']['voice_url'] === 'https://example.test/voice.mp3');
        } finally {
            unlink($path);
        }
    }

    public function test_suno_copyright_signals_survive_submission_and_polling_without_masking_size_errors(): void
    {
        $user = $this->user(101, 1000);
        $task = ['code' => 200, 'data' => ['taskId' => 'song-task']];
        Http::fake([
            'api.kie.ai/api/v1/jobs/createTask' => Http::sequence()
                ->push(['code' => 422, 'msg' => 'Validation failed', 'error' => ['code' => 'COPYRIGHT_VIOLATION']])
                ->push(['code' => 413, 'msg' => 'Content conflict'])
                ->push('Payload Too Large', 413)
                ->push($task)->push($task)->push($task)->push($task)->push($task),
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::sequence()
                ->push(['code' => 200, 'data' => ['state' => 'fail', 'failCode' => '413']])
                ->push(['code' => 200, 'data' => ['state' => 'failed', 'failCode' => 408, 'failMsg' => 'Failed',
                    'errorMessage' => 'Audio is too similar to an existing recording']])
                ->push(['code' => 200, 'data' => ['state' => 'fail', 'errorCode' => 413, 'errorMessage' => 'File size exceeds 20 MB']])
                ->push(['code' => 200, 'data' => ['state' => 'fail', 'failCode' => 501,
                    'resultJson' => json_encode(['error' => ['message' => 'Uploaded audio matches existing work of art']])]])
                ->push(['code' => 400, 'data' => ['errorMessage' => 'Нарушение авторских прав']]),
        ]);
        foreach (['copyright', 'copyright', 'size', 'copyright', 'copyright', 'size', 'copyright', 'copyright'] as $i => $reason) {
            $id = $this->as(101)->postJson('/api/music', [
                'operation' => 'generate', 'prompt' => 'Test',
                'model' => ['suno-v6', 'suno-v6-mini', 'suno-v6-wild'][$i % 3],
            ])->assertCreated()->json('data.0.id');
            $this->as(101)->getJson('/api/generations/'.$id)->assertJsonPath('data.error', $reason);
            $this->assertDatabaseHas('wa_provider_events', [
                'generation_id' => $id, 'operation' => $i < 3 ? 'submit' : 'poll', 'reason' => $reason,
            ]);
            $this->assertSame(1000, $user->refresh()->balance);
        }
    }

    public function test_mashup_distinguishes_upload_size_from_a_suno_match(): void
    {
        $user = $this->user(101, 500);
        $uploaded = ['code' => 200, 'data' => ['downloadUrl' => 'https://example.test/take.wav']];
        Http::fake([
            'kieai.redpandaai.co/api/file-stream-upload' => Http::sequence()
                ->push(['code' => 413, 'msg' => 'Payload too large'], 413)
                ->push(['code' => 413, 'error' => ['message' => 'Copyrighted track']], 413)
                ->push($uploaded)->push($uploaded),
            'api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 200, 'data' => ['taskId' => 'mix']]),
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => [
                'state' => 'fail', 'errorCode' => '413', 'failMsg' => 'Conflict',
            ]]),
        ]);
        $wav = fn () => UploadedFile::fake()->createWithContent('take.wav', $this->audio());
        foreach (['size', 'copyright', 'copyright'] as $reason) {
            $id = $this->as(101)->post('/api/music', [
                'operation' => 'mashup', 'title' => 'Copyright', 'style' => 'Pop', 'mashup_files' => [$wav(), $wav()],
            ])->assertCreated()->json('data.0.id');
            $this->as(101)->getJson('/api/generations/'.$id)->assertJsonPath('data.error', $reason);
            $this->assertSame(500, $user->refresh()->balance);
        }
    }

    public function test_music_api_distinguishes_provider_errors_for_all_suno_models(): void
    {
        $user = $this->user(101, 100);
        Http::fake([
            'api.kie.ai/api/v1/jobs/createTask' => Http::sequence()
                ->push(['code' => 402, 'msg' => 'Insufficient credits'])
                ->push(['code' => 429, 'msg' => 'Rate limit exceeded'])
                ->push(['code' => 422, 'msg' => 'Uploaded audio is too short']),
        ]);
        foreach (['suno-v6' => 'credits', 'suno-v6-mini' => 'rate_limit', 'suno-v6-wild' => 'audio_duration'] as $model => $error) {
            $id = $this->as(101)->postJson('/api/music', [
                'operation' => 'generate', 'model' => $model, 'prompt' => 'Тест',
            ])->assertCreated()->json('data.0.id');
            $this->as(101)->getJson('/api/generations/'.$id)->assertJsonPath('data.error', $error);
            $this->assertSame(100, $user->refresh()->balance);
        }
        $this->setBalance($user, 0);
        $this->as(101)->postJson('/api/music', ['operation' => 'generate', 'prompt' => 'Тест'])
            ->assertStatus(402)->assertJsonPath('code', 'music_balance')
            ->assertJsonPath('message', 'Произошла неожиданная ошибка. Мы сообщили разработчикам.');
    }

    public function test_incompatible_inputs_are_rejected_before_billing(): void
    {
        $user = $this->user(101, 100);
        $this->as(101)->postJson('/api/music', [
            'operation' => 'generate', 'custom_mode' => true, 'title' => 'Без слов',
            'instrumental' => true, 'lyrics' => 'Текст должен быть исключён',
        ])->assertUnprocessable()->assertJsonValidationErrors('style');
        $this->as(101)->postJson('/api/music', [
            'operation' => 'generate', 'prompt' => 'Тема', 'references' => ['audio_urls' => ['file:///some/path']],
        ])->assertUnprocessable()->assertJsonValidationErrors('references.audio_urls.0');
        $this->assertSame(100, $user->refresh()->balance);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.kie.ai'));
    }

    public function test_editing_and_wav_use_the_selected_variant_and_its_model(): void
    {
        $user = $this->user(101, 100);
        $song = Generation::create([
            'user_id' => $user->id, 'kind' => 'song', 'status' => 'done', 'cost' => 50,
            'provider_task_id' => 'original-task',
            'params' => ['music' => ['operation' => 'generate', 'version' => 'V6_WILD']],
            'music_result' => ['tracks' => [
                ['id' => 'first', 'duration' => 80, 'path' => 'generations/first.wav', 'title' => 'First'],
                ['id' => 'second', 'duration' => 90, 'path' => 'generations/second.wav', 'title' => 'Second'],
            ]],
        ]);
        $audio = $this->audio();
        Http::fake([
            'api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 200, 'data' => ['taskId' => 'editor-job']]),
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => [
                'state' => 'success', 'resultJson' => '{"resultUrls":["https://media.example.test/processed.wav"]}',
            ]]),
            'media.example.test/processed.wav' => fn () => Http::response($audio),
        ]);

        $this->as(101)->postJson('/api/music', ['operation' => 'extend', 'source_id' => $song->id, 'track' => 1, 'start' => 30])->assertCreated();
        $this->as(101)->postJson('/api/music', ['operation' => 'wav', 'source_id' => $song->id, 'track' => 1])->assertCreated();
        $this->as(101)->postJson('/api/music', [
            'operation' => 'replace', 'source_id' => $song->id, 'track' => 1, 'start' => 10, 'end' => 12,
        ])->assertUnprocessable()->assertJsonValidationErrors('end');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/createTask') && $r['model'] === 'ai-music-api/extend'
            && $r['input']['audio_id'] === 'second' && $r['input']['model'] === 'V6_WILD');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/createTask') && $r['model'] === 'ai-music-api/convert-to-wav-format'
            && $r['input'] === ['task_id' => 'original-task', 'audio_id' => 'second']);
        $this->assertSame(45, $user->refresh()->balance);
    }
}
