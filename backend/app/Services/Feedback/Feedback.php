<?php

namespace App\Services\Feedback;

use App\Models\User;
use App\Services\Billing\Wallet;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Feedback
{
    public static function state(): Builder
    {
        return DB::table('wa_feedback_state')->where('id', 1);
    }

    public static function currentRound(): int
    {
        return (int) self::state()->value('round');
    }

    public static function reviews(): Builder
    {
        return DB::table('wa_feedback');
    }

    public function status(User $user, ?int $round = null): array
    {
        $round ??= self::currentRound();

        return $this->offer($round) + [
            'submitted' => self::reviews()->where('round_id', $round)->where('user_id', $user->id)->exists(),
        ];
    }

    private function offer(int $round): array
    {
        return [
            'round' => $round,
            'reward' => (int) config('neurogpt.feedback.reward'),
            'min_length' => (int) config('neurogpt.feedback.min_length'),
            'max_length' => 2000,
        ];
    }

    public function submit(User $user, array $data, Wallet $wallet): array
    {
        return DB::transaction(function () use ($user, $data, $wallet) {
            $round = (int) self::state()->sharedLock()->first()->round;
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $offer = $this->status($locked, $round);
            if ($offer['submitted'] || (int) $data['round'] !== $round || (int) $data['expected_reward'] !== $offer['reward']) {
                return ['feedback' => $offer];
            }

            $comment = preg_replace('/^\s+|\s+$/u', '', $data['comment']);
            if (mb_strlen($comment) < $offer['min_length']) {
                throw ValidationException::withMessages([
                    'comment' => 'Минимальная длина отзыва — '.$offer['min_length'].' симв.',
                ]);
            }

            self::reviews()->insert([
                'round_id' => $round,
                'user_id' => $locked->id,
                'username' => $locked->username,
                'rating' => $data['rating'],
                'comment' => $comment,
                'reward' => $offer['reward'],
                'created_at' => now(),
            ]);
            if ($offer['reward'] > 0) {
                $wallet->credit($locked, $offer['reward'], 'bonus', 'Бонус за отзыв');
            }

            return ['feedback' => array_replace($offer, ['submitted' => true]), 'reward' => $offer['reward']];
        }, 3);
    }
}
