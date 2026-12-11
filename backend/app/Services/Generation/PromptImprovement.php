<?php

namespace App\Services\Generation;

use App\Exceptions\ProviderUnavailable;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Billing\Wallet;
use Illuminate\Support\Facades\Cache;

class PromptImprovement
{
    public function __construct(private PromptService $prompts, private Wallet $wallet) {}

    public function quote(User $user): array
    {
        return $this->dailyQuote($this->key($user));
    }

    /** Returns the new quote without charging if the client displayed a lower price. */
    public function improve(User $user, string $prompt, string $kind, int $maxCost): array
    {
        $key = $this->key($user);
        $reservation = Cache::lock($key.':reserve', 15)->block(5, function () use ($key, $user, $maxCost): Transaction|int|null {
            $quote = $this->dailyQuote($key);
            $cost = $quote['free_remaining'] > 0 ? 0 : $quote['price'];
            if ($cost > $maxCost) {
                return null;
            }

            if ($cost === 0) {
                Cache::add($key, 0, now()->addDay()->startOfDay());
                Cache::increment($key);

                return 0;
            }

            return $this->wallet->debit($user, $cost, 'Улучшение промпта');
        });

        if ($reservation === null) {
            return ['quote' => $this->quote($user)];
        }

        try {
            $result = $this->prompts->improve($prompt, $kind);
        } catch (ProviderUnavailable $error) {
            $this->undo($user, $key, $reservation);
            throw $error;
        }

        if ($result === trim($prompt)) {
            $this->undo($user, $key, $reservation);
        }

        return ['prompt' => $result, 'quote' => $this->quote($user)];
    }

    private function undo(User $user, string $key, int|Transaction $spend): void
    {
        if ($spend !== 0) {
            $this->wallet->refund($user, abs($spend->amount), 'Возврат за улучшение промпта', spend: $spend);
        } else {
            Cache::lock($key.':reserve', 15)->block(5, function () use ($key) {
                if (Cache::get($key, 0) > 0) {
                    Cache::decrement($key);
                }
            });
        }
    }

    private function key(User $user): string
    {
        return 'improve:'.$user->id.':'.now()->toDateString();
    }

    private function dailyQuote(string $key): array
    {
        return [
            'daily_limit' => (int) config('neurogpt.limits.improve_per_day'),
            'free_remaining' => max(0, (int) config('neurogpt.limits.improve_per_day') - (int) Cache::get($key, 0)),
            'price' => (int) config('neurogpt.limits.improve_price'),
            'resets_at' => now()->addDay()->startOfDay()->toIso8601String(),
        ];
    }
}
