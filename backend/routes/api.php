<?php

use App\Http\Controllers\Api\Admin\CatalogController;
use App\Http\Controllers\Api\Admin\FeedbackController as AdminFeedbackController;
use App\Http\Controllers\Api\Admin\LinksController;
use App\Http\Controllers\Api\Admin\ReferralsController;
use App\Http\Controllers\Api\Admin\ContentController;
use App\Http\Controllers\Api\Admin\PaymentsController;
use App\Http\Controllers\Api\Admin\PromosController;
use App\Http\Controllers\Api\Admin\ProviderEventsController;
use App\Http\Controllers\Api\Admin\RenewalController;
use App\Http\Controllers\Api\Admin\SettingsController;
use App\Http\Controllers\Api\Admin\UsersController;
use App\Http\Controllers\Api\AnswerController;
use App\Http\Controllers\Api\BootstrapController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\GenerationController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\TelegramWebhookController;
use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\TelegramAuth;
use App\Http\Middleware\YooKassaIp;
use Illuminate\Support\Facades\Route;

// Called by Telegram / YooKassa, no user session. Telegram is checked by its secret header, YooKassa by IP.
Route::post('telegram/webhook', TelegramWebhookController::class)->middleware('throttle:webhook');
Route::post('payments/yookassa/webhook', [PaymentController::class, 'webhook'])->middleware(['throttle:webhook', YooKassaIp::class]);
Route::get('music/download/{generation}/{track}', [\App\Http\Controllers\Api\MusicController::class, 'signedDownload'])
    ->whereNumber(['generation', 'track'])->middleware(['throttle:guard', 'signed'])->name('music.download');
Route::get('answers/{id}/shared', [AnswerController::class, 'shared'])->where('id', '[0-9]{1,20}')->middleware('throttle:guard');
Route::get('pay/{item}', [PaymentController::class, 'link'])->where('item', '[0-9]{1,20}')->middleware('throttle:guard');

// What the app needs before sign-in: the bot for the browser login button and the color theme.
Route::get('config', fn () => response()->json([
    'bot_username' => config('neurogpt.telegram.bot_username'),
    'mini_app_short_name' => config('neurogpt.telegram.webapp_short_name'),
    'theme' => config('neurogpt.theme'),
]))->middleware('throttle:guard');

// throttle:guard counts by IP before the signature is checked, throttle:api counts by user after it.
Route::middleware(['throttle:guard', TelegramAuth::class, 'throttle:api'])->group(function () {
    Route::post('auth/telegram', [MeController::class, 'show']);
    Route::get('bootstrap', BootstrapController::class);
    Route::get('me', [MeController::class, 'show']);
    Route::patch('me/models', [MeController::class, 'selectModel']);
    Route::get('transactions', [MeController::class, 'transactions']);

    Route::get('generations', [GenerationController::class, 'index']);
    Route::post('generations', [GenerationController::class, 'store'])->middleware('throttle:generate');
    Route::get('generations/{generation}', [GenerationController::class, 'show'])->whereNumber('generation');
    Route::patch('generations/{generation}', [GenerationController::class, 'update'])->whereNumber('generation');
    Route::post('generations/{generation}/cancel', [GenerationController::class, 'cancel'])->whereNumber('generation');
    Route::post('music/chunk', [\App\Services\Generation\MusicUploads::class, 'append']);
    Route::post('music', [\App\Http\Controllers\Api\MusicController::class, 'store'])->middleware('throttle:generate');
    Route::get('music/profiles', [\App\Http\Controllers\Api\MusicController::class, 'profiles']);
    Route::get('music/{generation}/tracks/{track}/download', [\App\Http\Controllers\Api\MusicController::class, 'download'])->whereNumber(['generation', 'track']);
    Route::post('music/{generation}/tracks/{track}/send', [\App\Http\Controllers\Api\MusicController::class, 'send'])->whereNumber(['generation', 'track'])->middleware('throttle:generate');
    Route::get('prompt/improve', [GenerationController::class, 'improvementQuote']);
    Route::get('feedback', [FeedbackController::class, 'show']);
    Route::post('feedback', [FeedbackController::class, 'store']);
    Route::post('prompt/improve', [GenerationController::class, 'improve'])->middleware('throttle:improve');
    Route::get('answers/{id}', [AnswerController::class, 'show'])->where('id', '[0-9]{1,20}');

    Route::get('chats', [ChatController::class, 'index']);
    Route::get('chats/{chat}', [ChatController::class, 'show'])->whereNumber('chat');
    Route::post('chats/messages', [ChatController::class, 'send'])->middleware('throttle:generate');

    Route::post('payments/promo', [PaymentController::class, 'quote'])->middleware('throttle:pay');
    Route::delete('payments/renewal', [PaymentController::class, 'stopRenewal']);
    Route::post('payments/topup', [PaymentController::class, 'topup'])->middleware('throttle:pay');
    Route::post('payments/plan', [PaymentController::class, 'plan'])->middleware('throttle:pay');
    Route::get('payments/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
});

// The admin panel. AdminOnly checks the Telegram id on the server for every route below.
Route::middleware(['throttle:guard', TelegramAuth::class, AdminOnly::class, 'throttle:api'])->prefix('admin')->group(function () {
    Route::post('session', [\App\Http\Controllers\Api\Admin\SessionController::class, 'store']);
    Route::delete('session', [\App\Http\Controllers\Api\Admin\SessionController::class, 'destroy']);
    Route::get('shop', [\App\Http\Controllers\Api\Admin\ShopController::class, 'index']);
    Route::patch('shop/{offer}', [\App\Http\Controllers\Api\Admin\ShopController::class, 'update'])->whereNumber('offer');
    Route::get('provider-balance/{provider}', \App\Http\Controllers\Api\Admin\ProviderBalanceController::class)->whereIn('provider', ['hydra', 'kie']);

    Route::get('feedback', [AdminFeedbackController::class, 'index']);
    Route::post('feedback/reset', [AdminFeedbackController::class, 'reset']);
    Route::post('feedback/{feedback}/revoke', [AdminFeedbackController::class, 'revoke'])->whereNumber('feedback');
    Route::get('links', LinksController::class);
    Route::get('referrals', ReferralsController::class);
    Route::get('stats', [UsersController::class, 'stats']);
    Route::get('provider-events', [ProviderEventsController::class, 'index']);
    Route::get('provider-events/{source}/{id}', [ProviderEventsController::class, 'show'])->whereIn('source', ['api', 'bot'])->whereNumber('id');

    Route::get('settings', [SettingsController::class, 'show']);
    Route::put('settings', [SettingsController::class, 'update']);

    Route::get('models', [CatalogController::class, 'models']);
    Route::post('models', [CatalogController::class, 'storeModel']);
    Route::patch('models/{model}', [CatalogController::class, 'updateModel'])->whereNumber('model');
    Route::delete('models/{model}', [CatalogController::class, 'destroyModel'])->whereNumber('model');

    Route::get('tools', [CatalogController::class, 'tools']);
    Route::post('tools', [CatalogController::class, 'saveTool']);
    Route::put('tools/{slug}', [CatalogController::class, 'saveTool'])->where('slug', '[a-z0-9_]+');
    Route::delete('tools/{slug}', [CatalogController::class, 'destroyTool'])->where('slug', '[a-z0-9_]+');

    Route::get('photosets', [CatalogController::class, 'photosets']);
    Route::post('photosets', [CatalogController::class, 'savePhotoset']);
    Route::patch('photosets/{photoset}', [CatalogController::class, 'savePhotoset'])->whereNumber('photoset');
    Route::delete('photosets/{photoset}', [CatalogController::class, 'destroyPhotoset'])->whereNumber('photoset');
    Route::post('photosets/{photoset}/example', [CatalogController::class, 'photosetExample'])->whereNumber('photoset')->middleware('throttle:generate');
    Route::post('photosets/{photoset}/cover', [CatalogController::class, 'photosetCover'])->whereNumber('photoset');

    Route::get('news', [CatalogController::class, 'news']);
    Route::post('news', [CatalogController::class, 'saveNews']);
    Route::patch('news/{news}', [CatalogController::class, 'saveNews'])->whereNumber('news');
    Route::delete('news/{news}', [CatalogController::class, 'destroyNews'])->whereNumber('news');

    Route::post('upload', [CatalogController::class, 'upload']);

    Route::get('generations', [ContentController::class, 'generations']);
    Route::get('generations/{generation}', [ContentController::class, 'showGeneration'])->whereNumber('generation');
    Route::get('generations/{generation}/input', [ContentController::class, 'input'])->whereNumber('generation');
    Route::delete('generations/{generation}', [ContentController::class, 'destroyGeneration'])->whereNumber('generation');
    Route::get('messages', [ContentController::class, 'messages']);

    Route::get('users', [UsersController::class, 'index']);
    Route::patch('users/{user}', [UsersController::class, 'update'])->whereNumber('user');
    Route::post('users/{user}/balance', [UsersController::class, 'balance'])->whereNumber('user');
    Route::get('renewal', [RenewalController::class, 'show']);
    Route::put('renewal', [RenewalController::class, 'update']);
    Route::get('promos', [PromosController::class, 'index']);
    Route::post('promos', [PromosController::class, 'create']);
    Route::patch('promos/{type}/{id}', [PromosController::class, 'update'])->whereIn('type', ['percent', 'fixed'])->whereNumber('id');
    Route::get('payments', [PaymentsController::class, 'index']);
    Route::post('payments/{payment}/sync', [PaymentsController::class, 'sync'])->whereNumber('payment');
    // Reading is open to every admin (the secret key is never returned); changing is checked inside for the main admin.
    Route::get('yookassa', [PaymentsController::class, 'yookassa']);
    Route::put('yookassa', [PaymentsController::class, 'saveYookassa']);
    Route::post('yookassa/check', [PaymentsController::class, 'checkYookassa']);

    // Reading is open to every admin; adding and removing is checked inside for the main admin.
    Route::get('admins', [UsersController::class, 'admins']);
    Route::patch('admins/{telegramId}/generation-alerts', [UsersController::class, 'generationAlerts'])->whereNumber('telegramId');
    Route::post('admins', [UsersController::class, 'addAdmin']);
    Route::delete('admins/{telegramId}', [UsersController::class, 'removeAdmin'])->whereNumber('telegramId');
});
