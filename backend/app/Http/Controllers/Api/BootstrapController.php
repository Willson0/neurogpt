<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\GenerationResource;
use App\Http\Resources\UserResource;
use App\Models\AiModel;
use App\Models\News;
use App\Models\Photoset;
use App\Services\Feedback\Feedback;
use App\Services\Generation\PromptImprovement;
use App\Services\Payments\PaymentService;
use App\Services\Payments\SubscriptionCatalog;
use Illuminate\Http\Request;

class BootstrapController extends Controller
{
    /** Everything the SPA needs to paint the first screen, in one request. */
    public function __invoke(Request $request, PromptImprovement $improvement, Feedback $feedback)
    {
        $user = $request->user();
        $methods = PaymentService::methods();
        $songs = (bool) config('neurogpt.features.songs');

        $models = AiModel::active()->whereIn('kind', $songs ? ['image', 'video', 'song'] : ['image', 'video'])->get()
            ->filter(fn (AiModel $m) => $m->kind !== 'song' || isset(\App\Services\Generation\MusicStudio::MODELS[$m->slug]));
        $activeTools = AiModel::active()->where('kind', 'tool')->pluck('slug')->all();

        return response()->json([
            'user' => new UserResource($user),
            'models' => $models->groupBy('kind')->map(fn ($list) => $list->map(fn (AiModel $m) => [
                'id' => $m->slug, 'catalog_id' => $m->id, 'name' => $m->name, 'hint' => $m->hint, 'price' => $m->price,
                'badge' => $m->badge, 'fast' => $m->is_fast, 'min_plan' => $m->min_plan, 'is_sub' => $m->min_plan !== 'free',
                'bot_model' => $m->bot_model_id !== null,
                'reference_min' => $m->option('reference_min', 0),
                'video_reference_min' => $m->option('video_reference_min', 0),
                'reference_limit' => $m->referenceLimit(),
                'video_reference' => $m->acceptsVideoReference(),
                'video_reference_limit' => $m->videoReferenceLimit(),
                'keyframes' => $m->kind === 'video' && in_array($m->option('family'), ['veo', 'kling'], true),
                'quality_rates' => $rates = $m->qualityRates(),
                ...($m->kind === 'image' ? ['resolutions' => \App\Services\Generation\ImageResolution::PRESETS] : []),
                'formats' => $m->formats(),
                ...($m->kind === 'video' ? [
                    'durations' => collect($m->videoSeconds())->map(fn ($sec) => ['seconds' => $sec, 'price' => (int) ceil(round(reset($rates) * $sec, 2))]),
                    'format_from_reference' => in_array($m->option('family'), ['kling', 'wan'], true),
                    'default_seconds' => $m->defaultSeconds(),
                ] : []),
            ])->values()),
            'selected_models' => [
                'image' => $models->first(fn (AiModel $model) => $model->kind === 'image' && $model->bot_model_id === (int) $user->photo_model_id)?->slug,
                'video' => $models->first(fn (AiModel $model) => $model->kind === 'video' && $model->bot_model_id === (int) $user->video_model_id)?->slug,
            ],
            'photosets' => Photoset::active()->get()->map(fn ($p) => [
                'id' => $p->id, 'kind' => $p->kind, 'name' => $p->name, 'description' => $p->description,
                'category' => $p->category, 'subcategory' => $p->subcategory,
                'cover_url' => $p->cover_url, 'seed' => $p->seed, 'palette' => $p->palette,
                'trending' => $p->is_trending, 'trend_hint' => $p->trend_hint,
                'model_id' => $p->model_id, 'price' => $p->price,
            ])->values(),
            'news' => News::visible()->get(['id', 'title', 'subtitle', 'sticker', 'style', 'action']),
            'packs' => PaymentService::tokenOffers(),
            'topup_subscription_discount' => PaymentService::TOPUP_SUBSCRIPTION_DISCOUNT,
            'subscription_offers' => SubscriptionCatalog::offers(),
            // Prompts and provider settings stay on the server: the app only gets what it shows.
            'tools' => collect(config('neurogpt.tools'))->only($activeTools)->map(fn ($t, $id) => [
                'id' => $id, 'name' => $t['name'], 'hint' => $t['hint'], 'cost' => $t['cost'], 'icon' => $t['icon'] ?? 'wand',
                'group' => $t['group'] ?? 'fix', 'input' => $t['input'] ?? 'none', 'placeholder' => $t['placeholder'] ?? null,
                'options' => collect($t['options'] ?? [])->map(fn ($o, $key) => ['id' => $key, 'name' => $o['name']])->values(),
                'output' => $t['output'] ?? 'image',
            ])->values(),
            'styles' => collect(config('neurogpt.styles'))->map(fn ($s, $id) => ['id' => $id, 'name' => $s['name']])->values(),
            'bonus' => config('neurogpt.bonus'),
            'prompt_improvement' => $improvement->quote($user),
            'feedback' => $feedback->status($user),
            'theme' => config('neurogpt.theme'),
            'features' => [
                'songs' => $songs,
                'photo_settings' => (bool) config('neurogpt.features.photo_settings', true),
                'video_trim_hint' => (bool) config('neurogpt.features.video_trim_hint', true),
            ],
            'music_prices' => $songs ? config('neurogpt.music.prices') : [],
            'payments' => $methods,
            'limits' => ['upload_mb' => (int) floor(config('neurogpt.upload_max_kb') / 1024)],
            'recent' => GenerationResource::collection(
                $user->generations()->with('photoset')->whereIn('status', ['done', 'queued', 'processing'])->latest('id')->limit(12)->get()
            ),
            'bot_username' => config('neurogpt.telegram.bot_username'),
            'invite_link' => $user->inviteLink(),
            'support_url' => config('neurogpt.telegram.support_url'),
        ]);
    }
}
