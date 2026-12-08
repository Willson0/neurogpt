<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\Billing\Wallet;
use App\Services\Feedback\Feedback;
use Illuminate\Http\Request;

class FeedbackController extends Controller
{
    public function show(Request $request, Feedback $feedback)
    {
        return response()->json(['feedback' => $feedback->status($request->user())]);
    }

    public function store(Request $request, Feedback $feedback, Wallet $wallet)
    {
        $data = $request->validate([
            'round' => ['required', 'integer', 'min:1'],
            'expected_reward' => ['required', 'integer', 'min:0'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['required', 'string', 'max:2000'],
        ]);

        $result = $feedback->submit($request->user(), $data, $wallet);
        if (! array_key_exists('reward', $result)) {
            return response()->json($result + [
                'message' => $result['feedback']['submitted'] ? 'Вы уже оставили отзыв.' : 'Условия изменились. Проверьте награду и отправьте отзыв ещё раз.',
            ], 409);
        }

        return response()->json($result + ['user' => new UserResource($request->user()->refresh())], 201);
    }
}
