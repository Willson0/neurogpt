<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\InsufficientBalance;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Billing\Wallet;
use App\Services\Feedback\Feedback;
use App\Services\Telegram\Bot;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeedbackController extends Controller
{
    public function index(Request $request)
    {
        $filter = $request->validate([
            'round' => ['nullable', 'integer', 'min:1'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
        ]);
        $current = Feedback::currentRound();
        $round = (int) ($filter['round'] ?? $current);
        abort_if($round > $current, 404);

        $query = Feedback::reviews()->where('round_id', $round);
        $ratings = (clone $query)->selectRaw('rating, count(*) as total')->groupBy('rating')->pluck('total', 'rating');
        $totals = (clone $query)->selectRaw('count(*) as total, avg(rating) as average, sum(reward) as awarded,
            sum(case when revoked_at is not null then reward else 0 end) as revoked')->first();
        if (isset($filter['rating'])) {
            $query->where('rating', $filter['rating']);
        }
        $page = $query->latest('id')->paginate(20);
        $rounds = Feedback::reviews()->distinct()->orderByDesc('round_id')->pluck('round_id')->push($current)->unique()->sortDesc()->values();

        return response()->json([
            'current_round' => $current,
            'round' => $round,
            'rounds' => $rounds,
            'ratings' => collect(range(5, 1))->map(fn ($rating) => ['rating' => $rating, 'count' => (int) ($ratings[$rating] ?? 0)]),
            'total' => (int) $totals->total,
            'average' => $totals->average === null ? null : round((float) $totals->average, 2),
            'awarded' => (int) $totals->awarded,
            'revoked' => (int) $totals->revoked,
            'data' => $page->getCollection()->map(fn ($row) => [
                ...((array) $row),
                'reward' => (int) $row->reward,
                'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
                'revoked_at' => $row->revoked_at ? Carbon::parse($row->revoked_at)->toIso8601String() : null,
            ]),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate(['round' => ['required', 'integer', 'min:1']]);
        $round = DB::transaction(function () use ($data) {
            $state = Feedback::state();
            $current = (int) $state->lockForUpdate()->first()->round;
            abort_if((int) $data['round'] !== $current, 409, 'Раунд уже сменился. Обновите страницу.');

            $state->increment('round');

            return $current + 1;
        }, 3);

        return response()->json(['round' => $round]);
    }

    public function revoke(Request $request, int $feedback, Wallet $wallet, Bot $bot)
    {
        $data = $request->validate([
            'notify' => ['required', 'boolean'],
            'message' => ['required_if:notify,true', 'nullable', 'string', 'max:1000'],
        ]);
        try {
            $review = DB::transaction(function () use ($request, $feedback, $wallet) {
                $row = Feedback::reviews()->where('id', $feedback)->lockForUpdate()->first();
                abort_if(! $row, 404);
                abort_if($row->revoked_at || ! $row->reward, 409, 'У этого отзыва нет бонуса для списания.');
                $user = User::find($row->user_id);
                abort_if(! $user, 404, 'Аккаунт пользователя удалён.');

                $wallet->debit($user, $row->reward, 'Отзыв: бонус отозван', [], 'Отзыв №'.$row->id);
                Feedback::reviews()->where('id', $row->id)->update([
                    'revoked_at' => now(),
                    'revoked_by' => $request->user()->id,
                ]);

                return $row;
            }, 3);
        } catch (InsufficientBalance) {
            throw ValidationException::withMessages(['reward' => 'На балансе пользователя меньше токенов, чем было начислено за отзыв.']);
        }

        $notified = $data['notify'] ? (bool) $bot->sendMessage($review->user_id, $data['message']) : null;

        return response()->json(['notified' => $notified]);
    }
}
