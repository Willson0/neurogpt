<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeedbackAndReferralsTest extends TestCase
{
    private const ADMIN = 1337592809;

    public function test_review_requires_rating_and_comment_and_rewards_once_per_round(): void
    {
        $user = $this->user(901, 5);
        $settings = ['reward' => 4, 'min_length' => 12, 'notification' => 'Бонус отозван.'];
        $this->as(self::ADMIN)->putJson('/api/admin/settings', ['values' => ['feedback' => $settings]])->assertOk();

        $payload = ['round' => 1, 'expected_reward' => 4, 'rating' => 2, 'comment' => 'Удобно создавать фото.'];
        $this->as(901)->getJson('/api/bootstrap')->assertJsonPath('feedback.reward', 4)
            ->assertJsonPath('feedback.min_length', 12)->assertJsonPath('feedback.submitted', false);
        $this->as(901)->postJson('/api/feedback', array_replace($payload, ['rating' => 6]))->assertJsonValidationErrors('rating');
        $this->as(901)->postJson('/api/feedback', array_replace($payload, ['comment' => 'Мало']))->assertJsonValidationErrors('comment');
        $this->as(901)->postJson('/api/feedback', array_replace($payload, ['expected_reward' => 3]))->assertConflict();
        $this->as(901)->postJson('/api/feedback', $payload)->assertCreated()->assertJsonPath('user.balance', 9);
        $this->as(901)->postJson('/api/feedback', $payload)->assertConflict()->assertJsonPath('feedback.submitted', true);
        $this->assertSame(9, $user->refresh()->balance);

        $this->as(self::ADMIN)->getJson('/api/admin/feedback?rating=5')->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('total', 1)->assertJsonPath('ratings.3.count', 1);
        $this->as(self::ADMIN)->postJson('/api/admin/feedback/reset', ['round' => 1])->assertOk()->assertJsonPath('round', 2);
        $this->as(self::ADMIN)->postJson('/api/admin/feedback/reset', ['round' => 1])->assertConflict();
        $this->as(901)->postJson('/api/feedback', $payload)->assertConflict()->assertJsonPath('feedback.round', 2);
        $this->as(901)->postJson('/api/feedback', array_replace($payload, ['round' => 2]))
            ->assertCreated()->assertJsonPath('user.balance', 13);
        $this->as(self::ADMIN)->getJson('/api/admin/feedback?round=1')->assertOk()->assertJsonPath('data.0.comment', $payload['comment']);
    }

    public function test_review_reward_can_be_revoked_once_with_a_custom_telegram_message(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

        $user = $this->user(901, 0);
        $this->as(901)->postJson('/api/feedback', [
            'round' => 1, 'expected_reward' => 10, 'rating' => 5, 'comment' => 'Всё работает быстро, но хотелось бы больше образцов.',
        ])->assertCreated();
        $id = $this->as(self::ADMIN)->getJson('/api/admin/feedback')->json('data.0.id');
        $url = "/api/admin/feedback/$id/revoke";
        $this->as(901)->postJson($url, ['notify' => false])->assertForbidden();
        $this->setBalance($user, 5);
        $this->as(self::ADMIN)->postJson($url, ['notify' => false])->assertJsonValidationErrors('reward');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendMessage'));
        $this->setBalance($user, 10);
        $this->as(self::ADMIN)->postJson($url, ['notify' => true, 'message' => 'Пользовательское сообщение'])
            ->assertOk()->assertJsonPath('notified', true);
        $this->as(self::ADMIN)->postJson($url, ['notify' => false])->assertConflict();
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 901 && $request['text'] === 'Пользовательское сообщение');
        $this->assertSame(0, $user->refresh()->balance);
        $this->as(self::ADMIN)->getJson('/api/admin/feedback')->assertJsonPath('total', 1)->assertJsonPath('revoked', 10);
    }

    public function test_link_statistics_include_historical_sources_and_filter_by_registration_date(): void
    {
        $this->travelTo(now()->startOfDay()->addHour());
        $this->user(901)->forceFill(['link' => 'summer', 'paid_money' => 80])->save();
        $this->user(902)->forceFill(['link' => 'summer', 'created_at' => today()->subDays(7)])->save();
        $this->user(903)->forceFill(['link' => 'archive', 'created_at' => today()->subDays(6)])->save();
        $this->user(904)->forceFill(['link' => '', 'paid_money' => 10])->save();

        $this->as(901)->getJson('/api/admin/links')->assertForbidden();
        $this->as(self::ADMIN)->getJson('/api/admin/links?days=7')->assertOk()
            ->assertJsonPath('sources', ['archive', 'summer'])->assertJsonCount(2, 'ranking')
            ->assertJsonPath('registrations', 2)->assertJsonPath('customers', 1)
            ->assertJsonCount(7, 'series')->assertJsonPath('series.0.registrations', 1)
            ->assertJsonPath('series.1.registrations', 0)->assertJsonPath('series.6.registrations', 1);
        $this->as(self::ADMIN)->getJson('/api/admin/links?days=30&source=summer')->assertOk()
            ->assertJsonPath('registrations', 2)->assertJsonPath('customers', 1)->assertJsonCount(1, 'ranking');
        $this->as(self::ADMIN)->getJson('/api/admin/links?source=unknown')->assertOk()
            ->assertJsonPath('registrations', 0)->assertJsonCount(0, 'ranking');
    }

    public function test_referrals_use_bot_attribution_and_the_selected_signup_cohort(): void
    {
        $this->user(901)->forceFill(['ref_balance' => 37])->save();
        $first = $this->user(902);
        $first->forceFill(['referal_user_from' => 901, 'paid_money' => 100, 'ref_paid' => true])->save();
        $first->updateProfile(['referral_rewarded_at' => now()]);
        $this->user(903)->forceFill(['referal_user_from' => 901, 'created_at' => now()->subDays(10)])->save();
        $this->user(904)->forceFill(['referal_user_from' => 904])->save();

        $this->as(self::ADMIN)->getJson('/api/admin/referrals?days=7')->assertOk()
            ->assertJsonPath('total_invited', 2)->assertJsonPath('total_referrers', 1)
            ->assertJsonPath('invited', 1)->assertJsonPath('customers', 1)
            ->assertJsonPath('bot_rewarded', 1)->assertJsonPath('web_rewarded', 1)
            ->assertJsonCount(7, 'series')->assertJsonPath('series.6.invited', 1)
            ->assertJsonPath('leaders.0.username', User::find(901)->username)->assertJsonPath('leaders.0.ref_balance', 37);
        $this->as(self::ADMIN)->getJson('/api/admin/referrals?days=30')->assertOk()->assertJsonPath('invited', 2);
    }
}
