<?php

namespace App\Console\Commands;

use App\Models\AiModel;
use App\Models\Photoset;
use App\Services\Generation\MusicStudio;
use App\Services\Payments\PaymentService;
use App\Services\Payments\SubscriptionCatalog;
use App\Services\Telegram\Bot;
use Illuminate\Console\Command;

/** Prints ready-made links that open the Mini App on a given screen, for the bot developer and for posts. */
class TelegramLinks extends Command
{
    protected $signature = 'telegram:links';

    protected $description = 'List links that open the Mini App on a given screen';

    public function handle(): int
    {
        $screens = [
            ['home', 'Главная'], ['gallery', 'Фотосеты'], ['profile', 'Профиль'], ['history', 'История операций'],
            ['image', 'Фото'], ['video', 'Видео'], ['tools', 'Ещё (инструменты)'],
            ['models', 'Выбор модели фото'], ['models-video', 'Выбор модели видео'], ['more', 'Настройки генерации'],
            ['invite', 'Пригласить друга'], ['topup', 'Пополнить токены'], ['plans', 'Подписки'],
            ['admin', 'Админка'],
        ];
        foreach (['dashboard', 'content', 'models', 'tools', 'showcase', 'pricing', 'settings', 'payments', 'theme', 'users'] as $section) {
            $screens[] = ["admin-{$section}", "Раздел админки {$section}"];
        }
        $packs = PaymentService::tokenOffers();
        foreach ($packs->unique('tokens') as $pack) {
            $screens[] = ["topup-{$pack['tokens']}", $pack['name']];
        }
        $offers = SubscriptionCatalog::offers();
        foreach ($offers as $offer) {
            $screens[] = ["plans-{$offer['id']}", "Подписка {$offer['name']}, {$offer['days']} дн."];
        }
        foreach ($offers->unique('plan') as $offer) {
            $screens[] = ["plans-{$offer['plan']}", "Подписка {$offer['name']}"];
        }
        foreach ($offers->where('days', 365)->unique('plan') as $offer) {
            $screens[] = ["plans-{$offer['plan']}-year", "Годовая подписка {$offer['name']}"];
        }
        $kinds = ['image' => 'Фото: ', 'video' => 'Видео: '];
        if (config('neurogpt.features.songs')) {
            $screens[] = ['song', 'Музыкальная студия'];
            $kinds['song'] = 'Песня: ';
        }
        foreach ($kinds as $kind => $label) {
            foreach (AiModel::active()->where('kind', $kind)->get() as $m) {
                if ($kind === 'song' && ! isset(MusicStudio::MODELS[$m->slug])) {
                    continue;
                }
                $screens[] = ["{$kind}-{$m->slug}", $label.$m->name];
            }
        }
        foreach (AiModel::active()->where('kind', 'tool')->get() as $t) {
            $screens[] = ["tool-{$t->slug}", 'Инструмент: '.$t->name];
        }
        foreach (Photoset::where('is_active', true)->orderBy('sort')->get() as $p) {
            $screens[] = ["photoset-{$p->id}", 'Фотосет: '.$p->name];
        }

        $bot = config('neurogpt.telegram.bot_username');
        $this->line('web_app кнопка: '.Bot::webAppUrl().'?startapp=<экран>');
        $direct = Bot::directLink('home');
        $this->line('прямая ссылка: '.($direct ? str_replace('=home', '=<экран>', $direct) : 'задайте TELEGRAM_BOT_USERNAME'));
        $this->line($bot ? "через /start:   https://t.me/{$bot}?start=<экран>" : '');
        $this->newLine();
        $this->table(['Экран', 'Что откроется', 'URL для web_app кнопки', 'Прямая ссылка t.me'],
            array_map(fn ($s) => [$s[0], $s[1], Bot::webAppUrl($s[0]), Bot::directLink($s[0]) ?? '—'], $screens));
        $this->line('Ответ из query_logs (web_app): '.Bot::webAppUrl().'answer?id=<id>');
        $this->line('Товар из shop (web_app): '.Bot::webAppUrl('shop').'&id=<id>');
        $this->line('Работа пользователя (web_app): '.Bot::webAppUrl().'?startapp=result-<id>');
        $products = $packs->concat($offers);
        if ($products->isNotEmpty()) {
            $this->newLine();
            $this->table(['Товар', 'URL для web_app кнопки', 'Прямая ссылка t.me', 'Ссылка оплаты'],
                $products->map(fn ($item) => [$item['name'], Bot::shopLink($item['id']), Bot::directLink('shop-'.$item['id']) ?? '—', Bot::payLink($item['id'])]));
        }

        return self::SUCCESS;
    }
}
