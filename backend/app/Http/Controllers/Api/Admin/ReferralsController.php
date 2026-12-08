<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReferralsController extends Controller
{
    public function __invoke(Request $request)
    {
        $filter = $request->validate(['days' => ['nullable', 'integer', Rule::in([7, 30, 90])]]);
        $days = (int) ($filter['days'] ?? 30);
        $today = now()->startOfDay();
        $since = $today->copy()->subDays($days - 1);

        $invited = DB::table('users')->where('referal_user_from', '>', 0)->whereColumn('referal_user_from', '<>', 'id');
        $cohort = (clone $invited)->where('users.created_at', '>=', $since)->where('users.created_at', '<', $today->copy()->addDay());
        $totals = (clone $invited)->selectRaw('count(*) as invited, count(distinct referal_user_from) as referrers')->first();
        $outcomes = (clone $cohort)->selectRaw('count(*) as invited,
            sum(case when paid_money > 0 then 1 else 0 end) as customers,
            sum(case when ref_paid then 1 else 0 end) as bot_rewarded')->first();
        $webActivated = (clone $cohort)->join('wa_user_profiles as p', 'p.user_id', '=', 'users.id')
            ->whereNotNull('p.referral_rewarded_at')->count();

        $daily = (clone $cohort)->selectRaw('date(created_at) as day, count(*) as total')->groupBy('day')->pluck('total', 'day');
        $series = [];
        for ($date = $since->copy(); $date <= $today; $date->addDay()) {
            $day = $date->toDateString();
            $series[] = ['day' => $day, 'invited' => (int) ($daily[$day] ?? 0)];
        }

        $leaders = (clone $cohort)->selectRaw('referal_user_from as user_id, count(*) as invited,
            sum(case when paid_money > 0 then 1 else 0 end) as customers')
            ->groupBy('referal_user_from')->orderByDesc('invited')->orderBy('user_id')->limit(20);
        $leaders = DB::query()->fromSub($leaders, 'leaders')->leftJoin('users as referrer', 'referrer.id', '=', 'leaders.user_id')
            ->select('leaders.*', 'referrer.username', 'referrer.ref_balance')->orderByDesc('invited')->orderBy('user_id')->get();

        return response()->json([
            'total_invited' => (int) $totals->invited,
            'total_referrers' => (int) $totals->referrers,
            'invited' => (int) $outcomes->invited,
            'customers' => (int) $outcomes->customers,
            'bot_rewarded' => (int) $outcomes->bot_rewarded,
            'web_rewarded' => $webActivated,
            'series' => $series,
            'leaders' => $leaders,
        ]);
    }
}
