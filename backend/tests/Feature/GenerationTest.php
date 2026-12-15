<?php

namespace Tests\Feature;

use App\Models\AiModel;
use App\Models\Generation;
use App\Models\Photoset;
use App\Models\User;
use App\Services\Generation\GenerationRunner;
use App\Services\Generation\MediaResult;
use App\Services\Generation\PromptBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GenerationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    public function test_image_is_generated_charged_and_delivered(): void
    {
        $this->user(1, 50);
        $res = $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'кот', 'style' => 'anime', 'count' => 2])
            ->assertCreated()->assertJsonPath('user.balance', 34)->assertJsonCount(2, 'data');

        $g = Generation::find($res->json('data.0.id'));
        $this->assertSame('done', $g->status);
        Storage::disk('public')->assertExists($g->result_path);
        $this->as(1)->getJson('/api/generations/'.$g->id)->assertJsonPath('data.status', 'done')->assertJsonPath('data.title', 'Картинка');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendDocument') || str_contains($r->url(), '/sendPhoto'));
    }

    public function test_image_minimum_accepts_only_enough_photos(): void
    {
        $this->user(1, 50);
        $model = AiModel::where('slug', 'quick')->firstOrFail();
        $model->update(['options' => ['reference_min' => 2, 'reference_limit' => 2] + ($model->options ?? [])]);
        $params = ['kind' => 'image', 'model' => 'quick', 'prompt' => 'Sky'];
        $photo = UploadedFile::fake()->image('first.jpg', 96, 96);
        $this->as(1)->post('/api/generations', $params + ['file' => $photo])->assertUnprocessable();
        $this->assertSame(50, User::findOrFail(1)->balance);
        $this->as(1)->post('/api/generations', $params + [
            'references' => [$photo, UploadedFile::fake()->image('second.jpg', 96, 96)],
        ])->assertCreated();
    }

    public function test_validation_and_limits(): void
    {
        $this->user(1, 10);
        $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => ''])->assertStatus(422);
        $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'x', 'model' => 'photo'])->assertStatus(403)->assertJsonPath('code', 'model_locked');
        $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'x', 'model' => '../etc'])->assertStatus(422);
        $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'x', 'model' => 'nope'])->assertStatus(404);
        $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'x', 'count' => 4])->assertStatus(402)->assertJsonPath('code', 'insufficient_balance');
        $this->as(1)->postJson('/api/generations', ['kind' => 'song', 'prompt' => 'x'])->assertStatus(422)->assertJsonPath('code', 'coming_soon');
        $this->assertSame(10, User::first()->balance);
        $this->assertSame(0, Generation::count());
    }

    public function test_another_users_generation_is_invisible(): void
    {
        $this->user(1, 50);
        $id = $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'кот'])->json('data.0.id');
        $this->user(2, 50);
        $this->as(2)->getJson("/api/generations/$id")->assertStatus(404);
        $this->as(2)->patchJson("/api/generations/$id", ['is_favorite' => true])->assertStatus(404);
        $this->as(2)->postJson("/api/generations/$id/cancel")->assertStatus(404);
        $this->as(2)->postJson('/api/generations', ['kind' => 'tool', 'tool' => 'retouch', 'source_generation_id' => $id])->assertStatus(422);
        $this->as(2)->getJson('/api/generations')->assertJsonCount(0, 'data');
    }

    public function test_video_price_follows_model_and_duration(): void
    {
        $this->user(1, 500, 'plus');
        $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'волны', 'model' => 'kling', 'duration' => 10, 'format' => '1:1'])
            ->assertCreated()->assertJsonPath('data.0.cost', 220)->assertJsonPath('data.0.params.duration', 10)->assertJsonPath('user.balance', 280);
        // Veo has no 10-second duration or square format.
        $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'волны', 'model' => 'veo-lite', 'duration' => 10])->assertStatus(422);
        $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'волны', 'model' => 'veo-lite', 'format' => '1:1'])
            ->assertCreated()->assertJsonPath('data.0.params.format', '16:9')->assertJsonPath('data.0.cost', 40);
        $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'волны', 'model' => 'veo'])
            ->assertStatus(402)->assertJsonPath('code', 'insufficient_balance');
        // No model named: the first one of the catalog.
        $this->as(1)->postJson('/api/generations', ['kind' => 'video', 'prompt' => 'волны'])->assertCreated()->assertJsonPath('data.0.cost', 20);
    }

    public function test_image_gateway_receives_four_references_in_selected_order(): void
    {
        $this->user(1, 100);
        $model = AiModel::where('kind', 'image')->where('slug', 'detail')->firstOrFail();
        $model->update(['driver' => 'openai']);
        config([
            'neurogpt.providers.openai.api_key' => 'test',
            'neurogpt.providers.openai.base_url' => 'https://gateway.example.test/v1',
            'neurogpt.providers.openai.image_edit' => 'image_url',
        ]);
        $files = array_map(fn ($w) => UploadedFile::fake()->image("ref-$w.jpg", $w, 80), range(81, 84));
        Http::fake(['gateway.example.test/*' => Http::response(['data' => [['b64_json' => base64_encode($files[0]->getContent())]]])]);
        $params = ['kind' => 'image', 'model' => 'detail', 'prompt' => 'Compose'];
        $this->as(1)->post('/api/generations', $params + ['references' => [...$files, $files[0]]])->assertUnprocessable();
        $this->as(1)->post('/api/generations', $params + ['references' => $files])->assertCreated();
        Http::assertSent(function ($request) {
            if (! str_ends_with($request->url(), '/images/generations')) {
                return false;
            }
            $widths = array_map(fn ($uri) => getimagesizefromstring(base64_decode(explode(',', $uri, 2)[1]))[0], $request['image_url']);

            return $widths === [81, 82, 83, 84];
        });
    }

    public function test_image_resolution_is_charged_per_result(): void
    {
        $this->user(1, 100);
        $this->as(1)->postJson('/api/generations', [
            'kind' => 'image', 'prompt' => 'Snow', 'quality' => '4k', 'format' => '3:2', 'count' => 2,
        ])->assertCreated()->assertJsonCount(2, 'data')->assertJsonPath('data.0.cost', 16)
            ->assertJsonPath('data.1.params.size', [3840, 2560])->assertJsonPath('user.balance', 68);
    }

    public function test_export_dimensions_and_provider_size_are_independent_of_quality(): void
    {
        $this->user(1, 200);
        $model = AiModel::where('kind', 'image')->where('slug', 'detail')->firstOrFail();
        $model->update(['bot_model_id' => null, 'driver' => 'openai', 'provider_model' => 'gpt-image-2']);
        config(['neurogpt.providers.openai.api_key' => 'test', 'neurogpt.providers.openai.image_size' => 'pixels',
            'neurogpt.providers.openai.base_url' => 'https://gateway.example.test/v1']);
        $source = UploadedFile::fake()->image('provider.jpg', 320, 240)->getContent();
        Http::fake(['gateway.example.test/*' => Http::response(['data' => [['b64_json' => base64_encode($source)]]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $request = ['kind' => 'image', 'model' => 'detail', 'prompt' => 'Snow'];
        $this->as(1)->postJson('/api/generations', $request + ['quality' => '8k'])->assertUnprocessable();
        foreach ([['4k', '16:9', 3840, 2160], ['2k', '1:1', 2048, 2048], ['fhd', '9:16', 1080, 1920]] as [$key, $ratio, $w, $h]) {
            $id = $this->as(1)->postJson('/api/generations', $request + ['quality' => $key, 'format' => $ratio])
                ->assertCreated()->assertJsonPath('data.0.params.size', [$w, $h])->json('data.0.id');
            $bytes = Storage::disk('public')->get(Generation::findOrFail($id)->result_path);
            $this->assertSame([$w, $h], array_slice(getimagesizefromstring($bytes), 0, 2));
        }
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/images/generations') && $r['size'] === '3840x2160' && ! isset($r['quality']));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendDocument'));
    }

    public function test_quality_rate_is_validated_and_charged_for_selected_seconds(): void
    {
        $this->user(1, 100);
        $model = AiModel::where('slug', 'seedance-mini')->firstOrFail();
        $options = $model->options;
        $options['quality_rates'] = ['720p' => 3.25];
        $this->as(1337592809)->patchJson("/api/admin/models/{$model->id}", ['options' => $options])->assertOk();
        $params = ['kind' => 'video', 'model' => $model->slug, 'prompt' => 'Snow', 'duration' => 7];
        $this->as(1)->postJson('/api/generations', $params + ['quality' => '4K'])->assertUnprocessable();
        $this->as(1)->postJson('/api/generations', $params + ['quality' => '720p'])
            ->assertCreated()->assertJsonPath('data.0.params.quality', '720p')
            ->assertJsonPath('data.0.cost', 23)->assertJsonPath('user.balance', 77);
    }

    public function test_video_preset_uses_video_pipeline_and_video_model_price(): void
    {
        $this->user(1, 300, 'plus');
        $setId = $this->as(1337592809)->postJson('/api/admin/photosets', [
            'kind' => 'video', 'name' => 'Прогулка', 'prompt' => 'Walk into the scene.',
            'category' => 'Праздник', 'subcategory' => 'Новый год',
            'cover_url' => 'https://media.example.test/example.mp4', 'is_active' => true,
        ])->assertCreated()->assertJsonPath('data.kind', 'video')->assertJsonPath('data.subcategory', 'Новый год')->json('data.id');
        $this->as(1)->getJson('/api/bootstrap')->assertJsonFragment(['category' => 'Праздник', 'subcategory' => 'Новый год']);
        $this->assertNull(Photoset::findOrFail($setId)->prompt_id);
        $model = AiModel::where('kind', 'video')->where('slug', 'kling')->firstOrFail();
        $model->update(['driver' => 'kie', 'provider_model' => 'kling-test', 'options' => ['family' => 'kling'] + ($model->options ?? [])]);
        config(['neurogpt.providers.kie.api_key' => 'video-tests']);
        Http::fake([
            config('neurogpt.providers.kie.upload_url') => Http::response(['code' => 200, 'data' => ['downloadUrl' => 'https://media.example.test/ref.jpg']]),
            'api.kie.ai/api/v1/jobs/createTask' => Http::response(['code' => 200, 'data' => ['taskId' => 'video-set']]),
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::response(['code' => 200, 'data' => [
                'state' => 'success', 'resultJson' => '{"resultUrls":["https://media.example.test/video.mp4"]}',
            ]]),
            'media.example.test/video.mp4' => Http::response('video'),
        ]);
        $photo = fn () => UploadedFile::fake()->image('me.jpg', 600, 800);
        $this->as(1)->post('/api/generations', ['kind' => 'image', 'photoset_id' => $setId, 'file' => $photo()])
            ->assertUnprocessable()->assertJsonValidationErrors('kind');
        $id = $this->as(1)->post('/api/generations', [
            'kind' => 'video', 'photoset_id' => $setId, 'file' => $photo(), 'model' => 'kling',
            'format' => '9:16', 'duration' => 10, 'prompt' => 'Slowly',
        ])->assertCreated()->assertJsonPath('data.0.kind', 'video')->assertJsonPath('data.0.cost', 220)->json('data.0.id');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/createTask')
            && $request['model'] === 'kling-test' && $request['input']['image_urls'] === ['https://media.example.test/ref.jpg']
            && str_starts_with($request['input']['prompt'], 'Walk into the scene.'));
        $generation = Generation::findOrFail($id);
        $this->assertSame('done', $generation->status);
        Storage::disk('public')->assertExists($generation->result_path);
    }

    public function test_tools_need_a_photo_and_their_inputs(): void
    {
        $this->user(1, 100);
        $photo = fn () => UploadedFile::fake()->image('me.jpg', 600, 800);

        $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'retouch'])->assertStatus(422);
        $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'replace_bg', 'file' => $photo()])->assertStatus(422);
        $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'stylize', 'option' => 'nope', 'file' => $photo()])->assertStatus(422);
        $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'hack', 'file' => $photo()])->assertStatus(422);
        $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'retouch', 'file' => UploadedFile::fake()->create('x.php', 10, 'text/x-php')])->assertStatus(422);
        $this->assertSame(100, User::first()->balance);

        $res = $this->as(1)->post('/api/generations', ['kind' => 'tool', 'tool' => 'stylize', 'option' => 'anime', 'file' => $photo()])
            ->assertCreated()->assertJsonPath('data.0.cost', 10)->assertJsonPath('data.0.title', 'Стилизация');
        $g = Generation::find($res->json('data.0.id'));
        $this->assertSame('done', $g->status);
        $this->assertSame([], Storage::disk('local')->allFiles('inputs'), 'the upload is removed after the job');

        // A finished picture can be the source of the next tool.
        $this->as(1)->postJson('/api/generations', ['kind' => 'tool', 'tool' => 'upscale', 'source_generation_id' => $g->id])->assertStatus(422); // svg from the fake driver is not a photo
    }

    public function test_prompts_are_built_from_presets(): void
    {
        $user = $this->user(1);
        $builder = app(PromptBuilder::class);
        $make = fn (array $a) => tap(new Generation($a + ['user_id' => $user->id, 'cost' => 1]), fn ($g) => $g->setRelation('photoset', isset($a['photoset_id']) ? Photoset::find($a['photoset_id']) : null));

        $p = $builder->for($make(['kind' => 'image', 'prompt' => 'кот', 'params' => ['style' => 'anime', 'negative' => 'текст']]));
        $this->assertStringContainsString('кот', $p);
        $this->assertStringContainsString('anime illustration', $p);
        $this->assertStringContainsString('текст', $p);

        $p = $builder->for($make(['kind' => 'tool', 'tool' => 'replace_bg', 'prompt' => 'пляж']));
        $this->assertStringContainsString('Replace only the background of this photo with: пляж', $p);

        $p = $builder->for($make(['kind' => 'tool', 'tool' => 'stylize', 'params' => ['option' => 'clay']]));
        $this->assertStringContainsString('claymation', $p);
        $this->assertStringNotContainsString('{', $p);

        $p = $builder->for($make(['kind' => 'tool', 'tool' => 'sticker', 'prompt' => '']));
        $this->assertStringNotContainsString('{input}', $p);
        $this->assertStringNotContainsString('Additional wish', $p);

        $set = Photoset::create(['name' => 'Портрет', 'prompt' => 'Keep the face fully recognizable.']);
        $p = $builder->for($make(['kind' => 'image', 'photoset_id' => $set->id, 'prompt' => 'в очках']));
        $this->assertStringContainsString('Keep the face fully recognizable', $p);
        $this->assertStringContainsString('в очках', $p);

        foreach (config('neurogpt.tools') as $id => $tool) {
            $this->assertNotEmpty($tool['prompt'], "tool $id has a prompt");
            $this->assertNotNull(AiModel::where('kind', 'tool')->where('slug', $id)->first(), "tool $id is seeded");
        }
    }

    public function test_failure_refunds_once_and_a_late_result_is_ignored(): void
    {
        $user = $this->user(1, 50);
        $model = AiModel::where('kind', 'image')->where('slug', 'auto')->first();
        $g = Generation::create(['user_id' => $user->id, 'kind' => 'image', 'ai_model_id' => $model->id, 'prompt' => 'x', 'cost' => 8, 'status' => 'processing', 'started_at' => now()]);
        $this->setBalance($user, 42);

        $runner = app(GenerationRunner::class);
        $runner->fail($g, new \RuntimeException('boom'));
        $runner->fail($g, new \RuntimeException('boom again'));
        $this->assertSame(50, $user->refresh()->balance);

        // The worker that was presumed dead finishes afterwards: the refunded job must not turn into a free result.
        $runner->complete($g, new MediaResult('data', 'jpg'));
        $this->assertSame('failed', $g->refresh()->status);
        $this->assertNull($g->result_path);
        $this->assertSame([], Storage::disk('public')->allFiles('generations'));
    }

    public function test_too_many_active_generations_are_refused(): void
    {
        config(['neurogpt.limits.active_generations' => 2]);
        $user = $this->user(1, 500);
        $model = AiModel::where('kind', 'image')->first();
        foreach ([1, 2] as $i) {
            Generation::create(['user_id' => $user->id, 'kind' => 'image', 'ai_model_id' => $model->id, 'prompt' => 'x', 'cost' => 8, 'status' => 'processing']);
        }
        $this->as(1)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'кот'])->assertStatus(429)->assertJsonPath('code', 'too_many_active');
        $this->assertSame(500, $user->refresh()->balance);
    }

    public function test_referral_bonus_after_first_generation_with_a_cap(): void
    {
        config(['neurogpt.limits.referral_rewards' => 1]);
        $inviter = $this->user(100, 0);
        foreach ([201, 202] as $id) {
            $this->as($id, 'friend_100')->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'кот'])->assertCreated();
            $this->as($id)->postJson('/api/generations', ['kind' => 'image', 'prompt' => 'кот'])->assertCreated();
        }
        // Each friend: 50 welcome + 50 gift - 2 x 8. The inviter is paid for the first friend only.
        $this->assertSame(84, User::find(201)->balance);
        $this->assertSame(84, User::find(202)->balance);
        $this->assertSame(50, $inviter->refresh()->balance);
    }

    public function test_improve_prompt_uses_free_attempts_then_an_accepted_price_and_refunds_failures(): void
    {
        config([
            'neurogpt.limits.improve_per_day' => 2,
            'neurogpt.limits.improve_price' => 3,
            'neurogpt.providers.openai.base_url' => 'https://api.hydraai.ru/v1',
            'neurogpt.providers.openai.api_key' => 'test-hydra-key',
        ]);
        $this->user(1, 5);
        $this->as(1337592809)->putJson('/api/admin/settings', ['values' => ['providers.openai.text_model' => 'gpt-test']])->assertOk();
        $answer = 'Кот-космонавт у иллюминатора, за которым виден восход над Землёй.';
        Http::fake([
            'api.hydraai.ru/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'Service unavailable']], 503)
                ->push(['choices' => [['message' => ['content' => $answer]]]])
                ->push(['choices' => [['message' => ['content' => $answer]]]])
                ->push(['error' => ['message' => 'Service unavailable']], 503)
                ->push(['choices' => [['message' => ['content' => $answer]]]]),
        ]);
        $this->as(1)->getJson('/api/bootstrap')->assertOk()->assertJsonPath('prompt_improvement.free_remaining', 2);
        $this->as(1)->postJson('/api/prompt/improve', ['prompt' => 'кот-космонавт'])->assertServiceUnavailable()
            ->assertJsonPath('code', 'improve_unavailable')->assertJsonPath('quote.free_remaining', 2);
        $this->as(1)->postJson('/api/prompt/improve', ['prompt' => 'кот-космонавт'])->assertOk()->assertJsonPath('prompt', $answer);
        $this->as(1)->postJson('/api/prompt/improve', ['prompt' => 'кот', 'kind' => 'video'])->assertOk();
        $request = ['prompt' => 'кот', 'kind' => 'video'];
        $this->as(1)->postJson('/api/prompt/improve', $request)->assertConflict()
            ->assertJsonPath('quote.free_remaining', 0)->assertJsonPath('quote.price', 3);
        $this->as(1)->postJson('/api/prompt/improve', $request + ['max_cost' => 3])->assertServiceUnavailable()
            ->assertJsonPath('user.balance', 5);
        $this->as(1)->postJson('/api/prompt/improve', $request + ['max_cost' => 3])->assertOk()
            ->assertJsonPath('user.balance', 2)->assertJsonPath('quote.free_remaining', 0);
        $this->as(1)->postJson('/api/prompt/improve', $request + ['max_cost' => 3])->assertStatus(402);
        $this->travel(1)->day();
        $this->as(1)->getJson('/api/prompt/improve')->assertOk()->assertJsonPath('quote.free_remaining', 2);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.hydraai.ru/v1/chat/completions'
            && $request['model'] === 'gpt-test' && $request['messages'][1]['content'] === 'кот-космонавт');
        $this->assertSame(2, User::findOrFail(1)->balance);
    }
}
