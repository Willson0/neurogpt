<?php

namespace Tests\Feature;

use App\Models\AiModel;
use App\Models\Bot\QueryLog;
use App\Models\Generation;
use App\Services\Generation\KieProvider;
use App\Services\Generation\OpenAiProvider;
use App\Services\Generation\ReplicateProvider;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProviderJournalTest extends TestCase
{
    public function test_admin_can_find_provider_errors_without_sensitive_payloads(): void
    {
        config([
            'neurogpt.providers.openai.base_url' => 'https://gateway.example.test/v1',
            'neurogpt.providers.openai.api_key' => 'private-key-1234',
            'neurogpt.providers.replicate.api_token' => 'replicate-token',
            'neurogpt.providers.kie.api_key' => 'kie-test-key',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/*/getUserProfilePhotos' => Http::response(['ok' => true, 'result' => ['photos' => []]]),
            'gateway.example.test/v1/chat/completions' => Http::response([
                'error' => ['code' => 'private-key-1234', 'message' => 'Invalid API key. Echoed text: private prompt'],
            ], 401, ['X-Request-Id' => 'req-chat-25']),
            'api.replicate.com/v1/predictions' => Http::response(['detail' => 'Too many requests'], 429),
            'api.kie.ai/api/v1/jobs/recordInfo*' => Http::sequence()
                ->push(['code' => 200, 'data' => ['state' => 'waiting']])
                ->push(['code' => 200, 'data' => ['state' => 'fail', 'failCode' => 402, 'failMsg' => 'Not enough credits']]),
        ]);
        $model = new AiModel(['slug' => 'custom-image', 'kind' => 'image']);
        $g = new Generation(['kind' => 'image', 'prompt' => 'private prompt', 'provider_task_id' => 'task-test-33']);
        $g->id = 57;
        foreach ([
            fn () => app(OpenAiProvider::class)->chat($model, [['role' => 'user', 'content' => 'private prompt']]),
            fn () => app(ReplicateProvider::class)->media($g, $model, null),
        ] as $send) {
            try {
                $send();
                $this->fail('Expected provider error');
            } catch (RequestException) {
                // The journal must not change the provider's actual response.
            }
        }
        $kie = app(KieProvider::class);
        $this->assertNull($kie->fetch($g, $model));
        $this->assertDatabaseCount('wa_provider_events', 2);
        try {
            $kie->fetch($g, $model);
            $this->fail('Expected provider error');
        } catch (\App\Exceptions\ProviderUnavailable) {
            // Kie uses an application-level error even when HTTP reports success.
        }
        $this->as(1)->getJson('/api/admin/provider-events')->assertForbidden();
        $admin = $this->as(1337592809);
        $admin->getJson('/api/admin/provider-events?provider=kie&q=task-test-33&outcome=error')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'credits')
            ->assertJsonPath('data.0.generation_id', 57)->assertJsonPath('data.0.http_status', 200)
            ->assertJsonPath('data.0.provider_code', '402');
        $admin->getJson('/api/admin/provider-events?q=req-chat-25')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reason', 'authorization')->assertJsonPath('data.0.provider_code', null)
            ->assertJsonPath('data.0.host', 'gateway.example.test')
            ->assertDontSee('private-key-1234')->assertDontSee('private prompt');
        $id = DB::table('wa_provider_events')->where('request_id', 'req-chat-25')->value('id');
        $this->as(1)->getJson("/api/admin/provider-events/api/$id")->assertForbidden();
        $detail = $this->as(1337592809)->getJson("/api/admin/provider-events/api/$id")->assertOk()->assertDontSee('private-key-1234')->json('data');
        $this->assertStringContainsString('private prompt', $detail['request_body']);
        $this->assertStringContainsString('Echoed text: private prompt', $detail['response_body']);
        $admin->getJson('/api/admin/provider-events?provider=replicate&q=429')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'rate_limit');
        $admin->getJson('/api/admin/provider-events?q=%25')->assertOk()->assertJsonCount(0, 'data');

        DB::table('wa_provider_events')->where('provider', 'replicate')->update(['created_at' => now()->subDays(15)]);
        $this->artisan('providers:prune-events')->assertSuccessful();
        $this->assertDatabaseCount('wa_provider_events', 2);
    }

    public function test_native_bot_text_is_listed_with_its_full_prompt_and_answer(): void
    {
        $this->user(42);
        $log = QueryLog::create([
            'user_id' => 42, 'model' => 'gpt-bot', 'type' => 'text', 'token_used' => 1,
            'prompt' => "Что почитать?\nХочу фантастику.", 'answer' => "Начните с «Соляриса».\nЕго написал Станислав Лем.",
        ]);
        $this->as(1337592809)->getJson('/api/admin/provider-events?q=42')->assertOk()
            ->assertJsonPath('data.0.provider', 'bot')->assertJsonPath('data.0.id', $log->id);
        $this->getJson("/api/admin/provider-events/bot/{$log->id}")->assertOk()
            ->assertJsonPath('data.request_body', $log->prompt)->assertJsonPath('data.response_body', $log->answer);
        $this->as(42)->getJson("/api/admin/provider-events/bot/{$log->id}")->assertForbidden();
    }
}
