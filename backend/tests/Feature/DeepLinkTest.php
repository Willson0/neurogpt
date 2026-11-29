<?php

namespace Tests\Feature;

use App\Models\AiModel;
use App\Models\Bot\BotModel;
use App\Models\Bot\QueryLog;
use App\Models\Bot\ShopItem;
use App\Models\User;
use App\Services\Telegram\Bot;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeepLinkTest extends TestCase
{
    private function start(string $text, int $id = 501): array
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => 'whsecret'])->postJson('/api/telegram/webhook', ['message' => [
            'message_id' => 1, 'text' => $text, 'chat' => ['id' => $id, 'type' => 'private'], 'from' => ['id' => $id, 'first_name' => 'Ник'],
        ]])->assertOk();

        $sent = collect(Http::recorded())->first(fn ($pair) => str_ends_with($pair[0]->url(), '/sendMessage'));
        $this->assertNotNull($sent);

        return $sent[0]->data();
    }

    public function test_start_with_a_screen_gives_a_button_to_that_screen(): void
    {
        config(['neurogpt.telegram.webapp_url' => 'https://app.test']);
        $data = $this->start('/start plans-pro');

        $this->assertSame('https://app.test/?startapp=plans-pro', $data['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
    }

    public function test_referral_start_keeps_the_plain_button_and_registers_the_inviter(): void
    {
        config(['neurogpt.telegram.webapp_url' => 'https://app.test/']);
        $inviter = $this->user(777);
        $data = $this->start('/start friend_777');

        $this->assertSame('https://app.test/', $data['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
        $this->assertSame($inviter->id, User::whereKey(501)->value('referal_user_from'));
    }

    public function test_links_are_built_from_the_config(): void
    {
        config(['neurogpt.telegram.webapp_url' => 'https://app.test', 'neurogpt.telegram.webapp_short_name' => 'app']);
        $this->assertSame('https://t.me/neuroai_gptbot/app?startapp=video-kling', Bot::directLink('video-kling'));
        $this->assertSame('https://app.test/', Bot::webAppUrl('bad value!'));

        config(['neurogpt.telegram.webapp_short_name' => '']);
        $this->assertSame('https://t.me/neuroai_gptbot?startapp=profile', Bot::directLink('profile'));
        config(['neurogpt.features.songs' => true]);
        AiModel::where('kind', 'song')->where('slug', 'suno-v6-mini')->update(['is_active' => true]);
        $this->artisan('telegram:links')
            ->expectsOutputToContain('https://app.test/?startapp=song-suno-v6-mini')
            ->expectsOutputToContain('https://app.test/?startapp=models-video')
            ->expectsOutputToContain('https://app.test/?startapp=admin-settings')
            ->expectsOutput('Ответ из query_logs (web_app): https://app.test/answer?id=<id>')
            ->assertSuccessful();
    }

    public function test_answer_link_reads_a_bot_answer_with_telegram_or_a_matching_signature(): void
    {
        config(['neurogpt.telegram.webapp_url' => 'https://app.test', 'neurogpt.admin_ids' => [503]]);
        $this->user(501);
        BotModel::create(['name' => 'text-model', 'text_name' => 'Text model', 'type' => 'text']);
        $log = QueryLog::create([
            'user_id' => 501, 'model' => 'text-model', 'type' => 'text', 'token_used' => 1,
            'prompt' => 'Вопрос', 'answer' => '**Ответ**',
        ]);
        $url = "/api/answers/{$log->id}";

        $this->flushHeaders()->getJson($url)->assertUnauthorized();
        $this->as(502)->getJson($url)->assertNotFound();
        $this->as(503)->getJson($url)->assertOk();
        $response = $this->as(501)->getJson($url)->assertOk()
            ->assertJsonPath('data.model', 'Text model')
            ->assertJsonPath('data.prompt', 'Вопрос')
            ->assertJsonPath('data.answer', '**Ответ**');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->assertSame("https://app.test/answer?id={$log->id}", Bot::answerLink($log->id, signed: false));
        $sig = substr(hash_hmac('sha256', "answer:{$log->id}", self::TOKEN), 0, 32);
        $this->assertSame("https://app.test/answer?id={$log->id}&sig=$sig", Bot::answerLink($log->id));
        $this->flushHeaders();
        $this->getJson("$url/shared?sig=$sig")->assertOk()->assertJsonPath('data.id', $log->id);
        $this->getJson("$url/shared?sig=invalid")->assertNotFound();
        $this->getJson('/api/answers/'.($log->id + 1)."/shared?sig=$sig")->assertNotFound();
    }

    public function test_shop_links_show_the_exact_token_pack_or_subscription(): void
    {
        config(['neurogpt.telegram.webapp_url' => 'https://app.test', 'neurogpt.telegram.webapp_short_name' => 'app']);
        $pack = ShopItem::create(['category' => 'token', 'item' => 'tokens', 'amount' => 500, 'price' => 249, 'active' => true, 'text_name' => 'Пакет 500']);
        ShopItem::create(['category' => 'token', 'item' => 'tokens', 'amount' => 500, 'price' => 129, 'active' => true, 'text_name' => 'Другой пакет 500']);
        $plan = ShopItem::create(['category' => 'sub', 'item' => 'pro', 'amount' => 365, 'price' => 1499, 'active' => true, 'text_name' => 'Pro на год']);
        $hidden = ShopItem::create(['category' => 'sub', 'item' => 'plus', 'amount' => 30, 'price' => 399, 'active' => false, 'text_name' => 'Plus на месяц']);

        $this->getJson("/api/pay/{$pack->id}")->assertOk()
            ->assertJsonPath('data.kind', 'tokens')->assertJsonPath('data.tokens', 500)
            ->assertJsonPath('data.name', 'Пакет 500')->assertJsonPath('data.price', 249)
            ->assertJsonPath('data.telegram_link', "https://t.me/neuroai_gptbot/app?startapp=pay-{$pack->id}");
        $this->getJson("/api/pay/{$plan->id}")->assertOk()
            ->assertJsonPath('data.kind', 'plan')->assertJsonPath('data.days', 365)
            ->assertJsonPath('data.name', 'Pro на год')->assertJsonPath('data.price', 1499);
        $this->getJson("/api/pay/{$hidden->id}")->assertOk()
            ->assertJsonPath('data.available', false)->assertJsonPath('data.telegram_link', null);
        $this->getJson('/api/pay/999999')->assertNotFound();
        $this->artisan('telegram:links')
            ->expectsOutputToContain("https://app.test/?startapp=shop&id={$pack->id}")
            ->expectsOutputToContain("https://app.test/?startapp=shop&id={$plan->id}")
            ->assertSuccessful();
    }
}
