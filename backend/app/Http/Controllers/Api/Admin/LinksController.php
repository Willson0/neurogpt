<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LinksController extends Controller
{
    public function __invoke(Request $request)
    {
        $filter = $request->validate([
            'days' => ['nullable', 'integer', Rule::in([7, 30, 90])],
            'source' => ['nullable', 'string', 'max:100'],
        ]);
        $today = now()->startOfDay();
        $since = $today->copy()->subDays(($filter['days'] ?? 30) - 1);
        $users = DB::table('users')->where('link', '<>', '');
        $sources = (clone $users)->select('link')->union(DB::table('links')->select('name')->where('name', '<>', ''))
            ->orderBy('link')->pluck('link');
        $users->where('created_at', '>=', $since)->where('created_at', '<', $today->copy()->addDay());
        if (isset($filter['source'])) {
            $users->where('link', $filter['source']);
        }

        $ranking = (clone $users)->selectRaw('link, count(*) as registrations,
            sum(case when paid_money > 0 then 1 else 0 end) as customers')
            ->groupBy('link')->orderByDesc('registrations')->orderBy('link')->get();
        $daily = $users->selectRaw('date(created_at) as day, count(*) as total')->groupBy('day')->pluck('total', 'day');
        $series = [];
        for ($date = $since->copy(); $date <= $today; $date->addDay()) {
            $day = $date->toDateString();
            $series[] = ['day' => $day, 'registrations' => (int) ($daily[$day] ?? 0)];
        }

        return response()->json([
            'sources' => $sources, 'ranking' => $ranking, 'series' => $series,
            'registrations' => $ranking->sum('registrations'), 'customers' => $ranking->sum('customers'),
        ]);
    }
}
