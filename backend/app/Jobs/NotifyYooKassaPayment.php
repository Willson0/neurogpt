<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Services\Telegram\Bot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class NotifyYooKassaPayment implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $paymentId) {}

    public function handle(Bot $bot): void
    {
        $payment = Payment::with('user')->find($this->paymentId);
        $chatId = $payment?->user?->telegram_id;
        if (! $chatId || $payment->status !== 'succeeded' || ! $payment->credited_at) {
            return;
        }

        $amount = number_format((float) $payment->amount, 2, ',', ' ');
        $purchase = match (true) {
            $payment->purpose === 'topup' => "🪙 Начислено токенов: <b>{$payment->tokens}</b>.",
            $payment->renew_for_expiry !== null => '🔄 Подписка <b>'.e($payment->subscriptionName()).'</b> продлена.',
            default => '✨ Подписка <b>'.e($payment->subscriptionName()).'</b> активирована.',
        };
        $bot->sendMessage((int) $chatId, "✅ <b>Оплата прошла!</b>\n\n{$purchase}\n💳 Оплачено через ЮKassa: <b>{$amount} ₽</b>\n\n💜 Спасибо, что пользуетесь NeuroGPT!", [
            'parse_mode' => 'HTML',
        ] + $bot->openAppKeyboard($payment->purpose === 'topup' ? 'Проверить баланс' : 'Открыть профиль', 'profile'));
    }
}
