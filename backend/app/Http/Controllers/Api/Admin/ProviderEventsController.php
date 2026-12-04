<?php

namespace App\Http\Controllers\Api\Admin;

use App\Services\Admin\ProviderJournal;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProviderEventsController
{
    private const COLUMNS = [
        'id', 'provider', 'host', 'operation', 'outcome', 'reason', 'model', 'feature',
        'http_status', 'provider_code', 'task_id', 'request_id', 'generation_id', 'duration_ms', 'created_at',
    ];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'provider' => ['nullable', Rule::in([...ProviderJournal::PROVIDERS, 'bot'])],
            'outcome' => ['nullable', 'in:ok,error'],
            'q' => ['nullable', 'string', 'max:128'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $providerEvents = DB::table('wa_provider_events')->select(self::COLUMNS)->selectRaw('NULL AS user_id');
        $botEvents = $this->botQueries()->selectRaw("id, 'bot' AS provider, NULL AS host, 'chat' AS operation,
            'ok' AS outcome, NULL AS reason, model, NULL AS feature, NULL AS http_status, NULL AS provider_code,
            NULL AS task_id, NULL AS request_id, NULL AS generation_id, NULL AS duration_ms, created_at, user_id");
        $provider = $filters['provider'] ?? null;
        if ($provider === 'bot') {
            $source = $botEvents;
        } elseif ($provider || ($filters['outcome'] ?? null) === 'error') {
            $source = $providerEvents;
        } else {
            $source = $providerEvents->unionAll($botEvents);
        }
        $events = DB::query()->fromSub($source, 'events')->orderByDesc('created_at')->orderByDesc('id')->orderBy('provider');
        foreach (['provider', 'outcome'] as $key) {
            if (filled($filters[$key] ?? null)) {
                $events->where($key, $filters[$key]);
            }
        }
        $text = trim($filters['q'] ?? '');
        if ($text !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text)).'%';
            $events->where(function ($query) use ($pattern, $text) {
                foreach (['host', 'operation', 'model', 'feature', 'reason', 'task_id', 'request_id', 'provider_code'] as $column) {
                    $query->orWhereRaw("LOWER($column) LIKE ? ESCAPE '!'", [$pattern]);
                }
                if (ctype_digit($text) && strlen($text) <= 18) {
                    $query->orWhere('generation_id', (int) $text)->orWhere('http_status', (int) $text)
                        ->orWhere('user_id', (int) $text);
                }
            });
        }
        $page = $events->simplePaginate(40);

        return response()->json([
            'data' => array_map(function ($row) {
                $row->created_at = Carbon::parse($row->created_at, config('app.timezone'))->toIso8601String();

                return $row;
            }, $page->items()),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }

    public function show(string $source, int $id)
    {
        $row = $source === 'bot'
            ? $this->botQueries()->selectRaw('prompt AS request_body, answer AS response_body')->where('id', $id)->first()
            : DB::table('wa_provider_events')->select('request_body', 'response_body')->where('id', $id)->first();
        abort_if($row === null, 404);

        return response()->json(['data' => $row])->header('Cache-Control', 'private, no-store');
    }

    private function botQueries(): Builder
    {
        return DB::table('query_logs')->where('type', 'text')
            ->whereNotExists(fn ($q) => $q->from('wa_chat_messages')->whereColumn('wa_chat_messages.query_log_id', 'query_logs.id'));
    }
}
