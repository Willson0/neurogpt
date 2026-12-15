<?php

namespace Tests\Feature;

use App\Jobs\PollGeneration;
use App\Models\AiModel;
use App\Models\Generation;
use App\Models\User;
use App\Services\Generation\GenerationRunner;
use App\Services\Generation\KieProvider;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class KieTest extends TestCase
{
    private array $sent = [];

    private array $uploads = [];

    private function clip(int $seconds = 1, bool $audio = false): UploadedFile
    {
        $args = ['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=96x64:r=30000/1001'];
        if ($audio) {
            array_push($args, '-f', 'lavfi', '-i', 'sine=frequency=440');
        }
        $file = tempnam(sys_get_temp_dir(), 'test-video-');
        try {
            (new Process([...$args, '-t', (string) $seconds, '-c:v', 'libx264', '-f', 'mp4', '-y', $file]))->mustRun();

            return UploadedFile::fake()->createWithContent('ref.mp4', file_get_contents($file))->mimeType('video/mp4');
        } finally {
            unlink($file);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['neurogpt.providers.kie.api_key' => 'kie-test', 'neurogpt.providers.openai.api_key' => null]);
        AiModel::whereIn('kind', ['video'])->update(['driver' => 'kie']);
        AiModel::where('kind', 'tool')->whereIn('slug', ['upscale', 'remove_bg', 'animate'])->update(['driver' => 'kie']);
    }

    private function fakeKie(array $record, bool $identifyFrames = false): void
    {
        Http::fake([
            'api.kie.ai/api/v1/jobs/createTask' => function ($request) {
                $this->sent[] = $request->data();

                return Http::response(['code' => 200, 'msg' => 'success', 'data' => ['taskId' => 'task_1']]);
            },
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => $record]),
            'kieai.redpandaai.co/*' => function ($request) use ($identifyFrames) {
                if (str_ends_with($request->url(), '/file-stream-upload')) {
                    $part = collect($request->data())->firstWhere('name', 'file');
                    $this->uploads[] = (string) $part['contents'];

                    return Http::response(['code' => 200, 'data' => ['downloadUrl' => 'https://files.kie.test/ref.mp4']]);
                }
                $bytes = base64_decode(explode(',', $request['base64Data'], 2)[1]);
                $width = $identifyFrames ? getimagesizefromstring($bytes)[0] : 'in';

                return Http::response(['code' => 200, 'data' => ['downloadUrl' => "https://files.kie.test/$width.jpg"]]);
            },
            'cdn.kie.test/*' => Http::response('FAKE-MP4-BYTES'),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);
    }

    public function test_video_is_submitted_polled_and_stored(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])]);
        $this->user(1, 100);

        $res = $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'волны на закате', 'model' => 'veo-lite', 'format' => '9:16'])->assertCreated();
        $g = Generation::find($res->json('data.0.id'));

        // The sync test queue runs the submit job and the poll job right away.
        $this->assertSame('done', $g->status);
        $this->assertSame('task_1', $g->provider_task_id);
        $this->assertStringEndsWith('.mp4', $g->result_path);
        $this->assertSame('FAKE-MP4-BYTES', Storage::disk('public')->get($g->result_path));
        $this->assertSame(60, User::first()->balance);

        $this->assertSame('veo-3-1', $this->sent[0]['model']);
        $this->assertSame([
            'prompt' => 'волны на закате', 'model' => 'veo3_lite', 'aspect_ratio' => '9:16', 'resolution' => '720p',
            'duration' => 8, 'enable_translation' => true, 'generation_type' => 'TEXT_2_VIDEO',
        ], $this->sent[0]['input']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendVideo'));
    }

    public function test_uploaded_clips_are_limited_to_selected_seconds_with_optional_audio(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])]);
        $this->user(1, 1000);
        $model = AiModel::where('slug', 'seedance-mini')->firstOrFail();
        $model->update(['options' => ['video_reference_limit' => 3, 'video_seconds' => [5, 10]] + $model->options]);
        $this->as(1)->post('/api/generations', [
            'kind' => 'video', 'model' => $model->slug, 'prompt' => 'Animate', 'duration' => 10,
            'video_references' => [$this->clip(40, true), $this->clip(2), $this->clip(12)],
        ])->assertCreated();
        $this->assertCount(3, $this->uploads);
        foreach ([10, 2, 10] as $i => $seconds) {
            $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'format=duration:stream=codec_type,duration', '-of', 'json', 'pipe:0']);
            $probe->setInput($this->uploads[$i])->mustRun();
            $info = json_decode($probe->getOutput(), true);
            $this->assertSame($i ? ['video'] : ['video', 'audio'], array_column($info['streams'], 'codec_type'));
            $this->assertEqualsWithDelta($seconds, (float) $info['format']['duration'], 0.04);
            foreach ($info['streams'] as $stream) {
                $this->assertLessThanOrEqual(10, (float) $stream['duration']);
            }
        }
    }

    public function test_invalid_clip_prevents_all_uploads_and_refunds_generation(): void
    {
        $this->fakeKie([]);
        $this->user(1, 1000);
        $model = AiModel::where('slug', 'seedance-mini')->firstOrFail();
        $model->update(['options' => ['video_reference_limit' => 2] + $model->options]);
        $this->as(1)->post('/api/generations', [
            'kind' => 'video', 'model' => $model->slug, 'prompt' => 'Animate',
            'video_references' => [$this->clip(), UploadedFile::fake()->create('broken.mp4', 100, 'video/mp4')],
        ])->assertCreated();
        $this->assertSame([], $this->uploads);
        $this->assertSame([], $this->sent);
        $this->assertSame(1000, User::findOrFail(1)->balance);
        $this->assertSame([], Storage::disk('local')->allFiles('inputs'));
    }

    public function test_required_references_and_custom_duration_reach_provider(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])]);
        $this->user(1, 1000);
        $model = AiModel::where('slug', 'seedance-mini')->firstOrFail();
        $model->update(['options' => ['video_seconds' => [17], 'reference_min' => 1,
            'video_reference_min' => 1, 'video_reference_limit' => 1] + $model->options]);
        $params = ['kind' => 'video', 'model' => $model->slug, 'prompt' => 'Animate'];
        $photo = ['references' => [UploadedFile::fake()->image('photo.jpg', 96, 96)]];
        $video = ['video_references' => [$this->clip()]];
        foreach ([[], $photo, $video, $photo + $video + ['duration' => 5]] as $extra) {
            $this->as(1)->post('/api/generations', $params + $extra)->assertUnprocessable();
        }
        $this->assertSame(1000, User::findOrFail(1)->balance);
        $this->as(1)->post('/api/generations', $params + $photo + $video)->assertCreated();
        $this->assertSame(17, $this->sent[0]['input']['duration']);
    }

    public function test_single_video_reference_is_opt_in_and_sent_with_optional_photo(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])]);
        $this->user(1, 500);
        $model = AiModel::where('slug', 'seedance-mini')->firstOrFail();
        $params = ['kind' => 'video', 'model' => $model->slug, 'prompt' => 'Animate'];
        $video = $this->clip();
        $this->as(1)->post('/api/generations', $params + ['video_reference' => $video])->assertUnprocessable();
        $model->update(['options' => ['video_reference' => true] + $model->options]);
        $this->as(1)->post('/api/generations', $params + ['video_reference' => [$video, $video]])->assertUnprocessable();
        $this->assertSame(500, User::findOrFail(1)->balance);
        foreach ([[], ['references' => [UploadedFile::fake()->image('photo.jpg', 96, 96)]]] as $i => $extra) {
            $this->as(1)->post('/api/generations', $params + $extra + ['video_reference' => $video])->assertCreated();
            $input = $this->sent[$i]['input'];
            $this->assertSame(['https://files.kie.test/ref.mp4'], $input['reference_video_urls']);
            $this->assertSame($i ? ['https://files.kie.test/in.jpg'] : [], $input['reference_image_urls'] ?? []);
            $this->assertArrayNotHasKey('first_frame_url', $input);
            $this->assertSame([], Storage::disk('local')->allFiles('inputs'));
        }
    }

    public function test_video_limits_are_enforced_before_billing_and_all_clips_reach_kie(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])]);
        $this->user(1, 500);
        $model = AiModel::where('slug', 'seedance-mini')->firstOrFail();
        $model->update(['options' => ['reference_limit' => 0, 'video_reference_limit' => 2] + $model->options]);
        $params = ['kind' => 'video', 'model' => $model->slug, 'prompt' => 'Animate'];
        $videos = array_map(fn ($n) => $this->clip(), range(1, 3));
        $photo = UploadedFile::fake()->image('photo.jpg', 96, 96);
        foreach ([['file' => $photo], ['references' => [$photo]], ['video_references' => $videos]] as $extra) {
            $this->as(1)->post('/api/generations', $params + $extra)->assertUnprocessable();
        }
        $this->assertSame(500, User::findOrFail(1)->balance);
        $this->as(1)->post('/api/generations', $params + ['video_references' => array_slice($videos, 0, 2)])->assertCreated();
        $this->assertCount(2, $this->sent[0]['input']['reference_video_urls']);
        $this->assertSame([], Storage::disk('local')->allFiles('inputs'));
    }

    public function test_custom_counts_over_the_old_limits_keep_upload_order_and_only_allow_video_for_video_models(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])], true);
        $this->user(1, 500);
        $model = AiModel::where('slug', 'veo-lite')->firstOrFail();
        $model->update(['options' => ['reference_limit' => 12, 'video_reference_limit' => 5] + $model->options]);
        $photos = array_map(fn ($n) => UploadedFile::fake()->image("$n.jpg", 80 + $n, 80), range(1, 12));
        $clips = array_map(fn ($n) => $this->clip(), range(1, 5));
        foreach (['video_reference' => $clips[0], 'video_references' => $clips] as $key => $value) {
            $this->as(1)->post('/api/generations', ['kind' => 'image', 'prompt' => 'Sky', $key => $value])->assertUnprocessable();
        }
        $params = ['kind' => 'video', 'model' => $model->slug, 'prompt' => 'Sky', 'references' => $photos, 'video_references' => $clips];
        $this->as(1)->post('/api/generations', $params + ['attachment_count' => 18])->assertUnprocessable();
        $this->assertSame(500, User::findOrFail(1)->balance);
        $this->as(1)->post('/api/generations', $params + ['attachment_count' => 17])->assertCreated();
        $this->assertSame(array_map(fn ($w) => "https://files.kie.test/$w.jpg", range(81, 92)), $this->sent[0]['input']['image_urls']);
        $this->assertCount(5, $this->sent[0]['input']['reference_video_urls']);
    }

    public function test_multiple_references_are_validated_sent_and_cleaned_up(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])]);
        $this->user(1, 200);
        $files = array_map(fn ($i) => UploadedFile::fake()->image("ref-$i.jpg", 80 + $i, 80), range(1, 4));
        $params = ['kind' => 'video', 'prompt' => 'Animate', 'references' => $files];
        $this->as(1)->post('/api/generations', $params + ['model' => 'veo-lite'])->assertUnprocessable();
        $this->assertSame(200, User::findOrFail(1)->balance);
        $this->as(1)->post('/api/generations', $params + ['model' => 'seedance-mini'])->assertCreated();
        $this->assertCount(4, $this->sent[0]['input']['reference_image_urls']);
        $this->assertArrayNotHasKey('first_frame_url', $this->sent[0]['input']);
        $this->assertSame([], Storage::disk('local')->allFiles('inputs'));
    }

    public function test_video_models_receive_reordered_first_and_last_frames(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])], true);
        $this->user(1, 1000, 'pro');
        foreach (['veo-lite', 'kling'] as $index => $model) {
            $this->as(1)->post('/api/generations', [
                'kind' => 'video', 'model' => $model, 'prompt' => 'Transition',
                'references' => [UploadedFile::fake()->image('second.jpg', 96, 80), UploadedFile::fake()->image('first.jpg', 80, 80)],
            ])->assertCreated();
            $this->assertSame(['https://files.kie.test/96.jpg', 'https://files.kie.test/80.jpg'], $this->sent[$index]['input']['image_urls']);
        }
    }

    public function test_request_bodies_match_each_model_family(): void
    {
        $this->fakeKie(['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.mp4']])]);
        $this->user(1, 1000, 'pro');

        $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'a cat', 'model' => 'kling', 'quality' => 'pro', 'duration' => 10, 'format' => '1:1'])->assertCreated();
        $this->assertSame('kling-3.0/video', $this->sent[0]['model']);
        $this->assertSame(['prompt' => 'a cat', 'sound' => true, 'duration' => '10', 'aspect_ratio' => '1:1', 'mode' => 'pro', 'multi_shots' => false], $this->sent[0]['input']);

        $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'a cat', 'model' => 'seedance-mini'])->assertCreated();
        $this->assertSame('bytedance/seedance-2-mini', $this->sent[1]['model']);
        $this->assertSame(['prompt' => 'a cat', 'resolution' => '480p', 'aspect_ratio' => '16:9', 'duration' => 5, 'generate_audio' => true], $this->sent[1]['input']);

        // A photo in video mode becomes the first frame.
        $this->as(1)->post('/api/generations', ['kind' => 'video', 'prompt' => 'a cat', 'model' => 'veo', 'file' => UploadedFile::fake()->image('a.jpg', 640, 640)])->assertCreated();
        $this->assertSame('veo3', $this->sent[2]['input']['model']);
        $this->assertSame('1080p', $this->sent[2]['input']['resolution']);
        $this->assertSame('FIRST_AND_LAST_FRAMES_2_VIDEO', $this->sent[2]['input']['generation_type']);
        $this->assertSame(['https://files.kie.test/in.jpg'], $this->sent[2]['input']['image_urls']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'file-base64-upload') && str_starts_with($r['base64Data'], 'data:image/jpeg;base64,') && $r->hasHeader('Authorization', 'Bearer kie-test'));
    }

    public function test_image_quality_and_ratio_reach_kie(): void
    {
        $this->fakeKie(['state' => 'waiting']);
        $model = new AiModel(['kind' => 'image', 'price' => 8, 'driver' => 'kie', 'provider_model' => 'gpt-image/1.5-text-to-image']);
        $this->assertSame(['fhd', '2k', '4k'], array_keys($model->qualityRates()));
        $g = new Generation(['kind' => 'image', 'prompt' => 'Snow', 'params' => ['format' => '3:2', 'quality' => 'high']]);
        app(KieProvider::class)->submit($g, $model, null);
        $this->assertSame(['prompt' => 'Snow', 'quality' => 'high', 'aspect_ratio' => '3:2'], $this->sent[0]['input']);
        $g->params = ['format' => '16:9', 'quality' => '4k', 'size' => [3840, 2160]];
        app(KieProvider::class)->submit($g, $model, null);
        $this->assertSame('medium', $this->sent[1]['input']['quality']);
    }

    public function test_tools_use_dedicated_kie_models(): void
    {
        $png = (function () {
            $im = imagecreatetruecolor(8, 8);
            imagesavealpha($im, true);
            imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
            ob_start();
            imagepng($im);

            return ob_get_clean();
        })();
        Http::fake([
            'api.kie.ai/api/v1/jobs/createTask' => function ($request) {
                $this->sent[] = $request->data();

                return Http::response(['code' => 200, 'data' => ['taskId' => 'task_2']]);
            },
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => ['state' => 'success', 'resultJson' => json_encode(['resultUrls' => ['https://cdn.kie.test/out.png']])]]),
            'kieai.redpandaai.co/*' => Http::response(['code' => 200, 'data' => ['downloadUrl' => 'https://files.kie.test/in.jpg']]),
            'cdn.kie.test/*' => Http::response($png),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []]),
        ]);
        $this->user(1, 100);
        $photo = fn () => UploadedFile::fake()->image('me.jpg', 600, 800);

        $id = $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'remove_bg', 'file' => $photo()])->assertCreated()->json('data.0.id');
        $this->assertSame(['model' => 'recraft/remove-background', 'input' => ['image' => 'https://files.kie.test/in.jpg']], $this->sent[0]);
        $this->assertStringEndsWith('.png', Generation::find($id)->result_path, 'transparency is kept');

        $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'upscale', 'file' => $photo()])->assertCreated();
        $this->assertSame(['model' => 'topaz/image-upscale', 'input' => ['image_url' => 'https://files.kie.test/in.jpg', 'upscale_factor' => '2']], $this->sent[1]);

        // The transparent PNG made above can be fed into the next tool without a new upload.
        $this->as(1)->postJson('/api/generations', ['kind' => 'tool', 'tool' => 'upscale', 'source_generation_id' => $id])->assertCreated();
        $this->assertSame(100 - 3 - 10 - 10, User::first()->balance);
    }

    public function test_provider_failure_and_content_filter_refund_the_tokens(): void
    {
        $this->fakeKie(['state' => 'fail', 'failCode' => '501', 'failMsg' => 'Your prompt was flagged as violating content policies']);
        $this->user(1, 100);
        $id = $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'x y z', 'model' => 'veo-lite'])->assertCreated()->json('data.0.id');
        $this->assertSame('failed', Generation::find($id)->status);
        $this->assertSame('content_filtered', Generation::find($id)->error);
        $this->assertSame(100, User::first()->balance);

        Http::swap(new Factory);
        Http::fake(['api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 402, 'msg' => 'Insufficient credits'])]);
        $id = $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'x y z', 'model' => 'veo-lite'])->assertCreated()->json('data.0.id');
        $this->assertSame('unavailable', Generation::find($id)->error);
        $this->assertSame(100, User::first()->balance);
    }

    public function test_pending_task_keeps_polling_and_times_out_with_a_refund(): void
    {
        $this->fakeKie(['state' => 'generating']);
        $user = $this->user(1, 60);
        $model = AiModel::where('kind', 'video')->where('slug', 'veo-lite')->first();
        $g = Generation::create(['user_id' => $user->id, 'kind' => 'video', 'ai_model_id' => $model->id, 'prompt' => 'x', 'cost' => 40, 'status' => 'processing', 'started_at' => now(), 'provider_task_id' => 'task_1', 'params' => ['duration' => 8]]);
        $this->setBalance($user, 20);

        Bus::fake([PollGeneration::class]);
        (new PollGeneration($g->id))->handle(app(GenerationRunner::class));
        Bus::assertDispatched(PollGeneration::class, fn ($job) => $job->attempt === 2);
        $this->assertSame('processing', $g->refresh()->status);

        // Transient API errors do not fail the task either.
        Http::swap(new Factory);
        Http::fake(['api.kie.ai/*' => Http::response(['code' => 429, 'msg' => 'Too many requests'])]);
        $this->assertFalse(app(GenerationRunner::class)->poll($g->id));

        $g->update(['started_at' => now()->subSeconds(config('neurogpt.limits.generation_timeout') + 5)]);
        $this->assertTrue(app(GenerationRunner::class)->poll($g->id));
        $this->assertSame('failed', $g->refresh()->status);
        $this->assertSame(60, $user->refresh()->balance);
    }

    public function test_reaper_refunds_stuck_generations(): void
    {
        $user = $this->user(1, 0);
        $model = AiModel::where('kind', 'image')->first();
        $g = Generation::create(['user_id' => $user->id, 'kind' => 'image', 'ai_model_id' => $model->id, 'prompt' => 'x', 'cost' => 8, 'status' => 'processing', 'started_at' => now()->subHours(2)]);
        $fresh = Generation::create(['user_id' => $user->id, 'kind' => 'image', 'ai_model_id' => $model->id, 'prompt' => 'x', 'cost' => 8, 'status' => 'processing', 'started_at' => now()]);

        $this->artisan('generations:reap')->assertSuccessful();
        $this->assertSame('failed', $g->refresh()->status);
        $this->assertSame('processing', $fresh->refresh()->status);
        $this->assertSame(8, $user->refresh()->balance);
    }

    public function test_result_links_are_found_in_every_documented_shape(): void
    {
        $this->assertSame('https://a/1.mp4', KieProvider::resultUrl(['resultUrls' => ['https://a/1.mp4']]));
        $this->assertSame('https://a/2.mp4', KieProvider::resultUrl(['data' => ['result_urls' => ['https://a/2.mp4'], 'origin_urls' => ['https://a/o.mp4']]]));
        $this->assertSame('https://a/o.mp4', KieProvider::resultUrl(['originUrls' => ['https://a/o.mp4']]));
        $this->assertNull(KieProvider::resultUrl(['resultUrls' => ['http://insecure/1.mp4', 'file:///etc/passwd']]));
    }
}
