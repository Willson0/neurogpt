<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InsufficientBalance;
use App\Exceptions\ModelLocked;
use App\Exceptions\ProviderUnavailable;
use App\Exceptions\TooManyActive;
use App\Http\Controllers\Controller;
use App\Http\Resources\GenerationResource;
use App\Http\Resources\UserResource;
use App\Models\Generation;
use App\Services\Generation\GenerationService;
use App\Services\Generation\MusicFailure;
use App\Services\Generation\PromptImprovement;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class GenerationController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'kind' => ['nullable', Rule::in(['image', 'video', 'tool', 'song'])],
            'favorites' => ['nullable', 'boolean'],
            'include_failed' => ['nullable', 'boolean'],
        ]);

        $q = Generation::with('photoset')->where('user_id', $request->user()->id)->latest('id');
        if ($request->boolean('favorites')) {
            $q->where('is_favorite', true);
        }
        if (! empty($filters['kind'])) {
            $q->where('kind', $filters['kind']);
        }
        // The gallery shows results; failed and cancelled rows live in the operations history.
        if (($filters['kind'] ?? null) !== 'song' || ! $request->boolean('include_failed')) {
            $q->whereIn('status', ['done', 'queued', 'processing']);
        }

        $active = ($filters['kind'] ?? null) === 'song' && $request->integer('page', 1) === 1
            ? GenerationResource::collection((clone $q)->whereIn('status', ['queued', 'processing'])->get())
            : null;
        $page = $q->paginate(30);

        return response()->json([
            'data' => GenerationResource::collection($page->items()),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
            ...($active !== null ? ['active' => $active] : []),
        ]);
    }

    public function store(Request $request, GenerationService $service)
    {
        $photoRules = [
            'file', 'max:'.config('neurogpt.upload_max_kb'), 'mimetypes:image/jpeg,image/png,image/webp',
            'dimensions:min_width=64,min_height=64,max_width=8192,max_height=8192',
        ];
        $data = $request->validate([
            'kind' => ['required', Rule::in(['image', 'video', 'song', 'tool'])],
            'model' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/'],
            'prompt' => ['nullable', 'string', 'max:4000'],
            'photoset_id' => ['nullable', 'integer', 'exists:wa_photosets,id'],
            'tool' => ['required_if:kind,tool', 'nullable', Rule::in(array_keys(config('neurogpt.tools')))],
            'option' => ['nullable', 'string', 'max:32'],
            'quality' => ['nullable', 'string', 'max:32'],
            'format' => ['nullable', Rule::in(['1:1', '9:16', '16:9', '2:3', '3:2'])],
            'duration' => ['nullable', 'integer', 'between:1,120'],
            'count' => ['nullable', 'integer', 'between:1,4'],
            'style' => ['nullable', 'string', 'max:32'],
            'negative' => ['nullable', 'string', 'max:500'],
            'source_generation_id' => ['nullable', 'integer'],
            'file' => ['nullable', ...$photoRules],
            'video_references' => ['sometimes', 'array', 'list', 'min:1', 'prohibited_unless:kind,video', 'prohibits:photoset_id,source_generation_id,video_reference'],
            'video_references.*' => ['required', 'file', 'mimetypes:video/mp4', 'max:10240'],
            'video_reference' => ['sometimes', 'required', 'file', 'mimetypes:video/mp4', 'max:10240', 'prohibited_unless:kind,video', 'prohibits:photoset_id,source_generation_id'],
            'attachment_count' => ['sometimes', 'integer', 'min:0'],
            'references' => ['sometimes', 'array', 'list', 'min:1', 'prohibits:file,photoset_id,source_generation_id', 'prohibited_unless:kind,image,video'],
            'references.*' => ['required', ...$photoRules],
        ], [
            'video_references.*.mimetypes' => 'Для видеореференса нужен MP4',
            'video_references.*.max' => 'Видео больше 10 МБ',
            'video_reference.mimetypes' => 'Для видеореференса нужен MP4',
            'video_reference.max' => 'Видео больше 10 МБ',
            'references.*.max' => 'Фото превышает допустимый размер',
            'references.*.mimetypes' => 'Подойдёт JPG, PNG или WebP',
            'references.*.dimensions' => 'Сторона фото должна быть от 64 до 8192 пикселей',
            'file.max' => 'Фото больше 10 МБ',
            'file.mimetypes' => 'Подойдёт JPG, PNG или WebP',
            'file.dimensions' => 'Фото слишком маленькое или слишком большое',
        ]);

        // PHP may truncate multipart uploads before validation when max_file_uploads is exceeded.
        if (isset($data['attachment_count']) && (int) $data['attachment_count'] !== count($data['references'] ?? []) + count($data['video_references'] ?? [])) {
            return response()->json(['message' => 'Сервер получил не все вложения. Уменьшите число файлов или обратитесь к администратору.'], 422);
        }

        if ($data['kind'] === 'song' && ! config('neurogpt.features.songs')) {
            return response()->json(['message' => 'Songs are coming soon', 'code' => 'coming_soon'], 422);
        }

        $isTool = $data['kind'] === 'tool';
        $needsPrompt = ! $isTool && empty($data['photoset_id']);
        if ($needsPrompt && trim((string) ($data['prompt'] ?? '')) === '') {
            return response()->json(['message' => 'Prompt is required', 'errors' => ['prompt' => ['Напишите запрос']]], 422);
        }
        if (($isTool || ! empty($data['photoset_id'])) && ! $request->hasFile('file') && empty($data['source_generation_id'])) {
            return response()->json(['message' => 'Photo is required', 'errors' => ['file' => ['Сначала выберите фото']]], 422);
        }
        // A reference picture makes sense for images and as the first frame of a video only.
        $file = in_array($data['kind'], ['image', 'video', 'tool'], true) ? $request->file('file') : null;

        return $this->queue($request, $service, $data, $file);
    }

    public function queue(Request $request, GenerationService $service, array $data, ?\Illuminate\Http\UploadedFile $file)
    {
        try {
            $items = $service->create($request->user(), $data, $file);
        } catch (ModelLocked $e) {
            return response()->json(['message' => 'Model requires a subscription', 'code' => 'model_locked', 'plan' => $e->plan], 403);
        } catch (InsufficientBalance $e) {
            if ($data['kind'] === 'song') {
                Log::warning('Music request rejected: insufficient balance', [
                    'user_id' => $request->user()->id, 'operation' => $data['music']['operation'] ?? 'generate',
                ]);

                return response()->json(['message' => MusicFailure::REPORTED, 'code' => 'music_balance'], 402);
            }
            return response()->json([
                'message' => 'Not enough tokens', 'code' => 'insufficient_balance',
                'required' => $e->required, 'balance' => $e->balance,
            ], 402);
        } catch (TooManyActive $e) {
            return response()->json(['message' => 'Too many generations in progress', 'code' => 'too_many_active', 'limit' => $e->limit], 429);
        }

        return response()->json([
            'data' => GenerationResource::collection(collect($items)),
            'user' => new UserResource($request->user()->refresh()),
        ], 201);
    }

    public function show(Request $request, Generation $generation)
    {
        abort_unless($generation->user_id === $request->user()->id, 404);

        return response()->json([
            'data' => new GenerationResource($generation),
            'user' => new UserResource($request->user()->refresh()),
        ]);
    }

    public function update(Request $request, Generation $generation)
    {
        abort_unless($generation->user_id === $request->user()->id, 404);
        $data = $request->validate([
            'is_favorite' => ['sometimes', 'boolean'],
            'rating' => ['sometimes', 'nullable', Rule::in([-1, 1])],
        ]);
        $generation->update($data);

        return response()->json(['data' => new GenerationResource($generation)]);
    }

    public function cancel(Request $request, Generation $generation, GenerationService $service)
    {
        abort_unless($generation->user_id === $request->user()->id, 404);
        $cancelled = $service->cancel($generation);

        return response()->json([
            'cancelled' => $cancelled,
            'data' => new GenerationResource($generation->refresh()),
            'user' => new UserResource($request->user()->refresh()),
        ]);
    }

    public function improvementQuote(Request $request, PromptImprovement $improvement)
    {
        return response()->json(['quote' => $improvement->quote($request->user())]);
    }

    public function improve(Request $request, PromptImprovement $improvement)
    {
        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:2', 'max:4000'],
            'kind' => ['nullable', Rule::in(['image', 'video'])],
            'max_cost' => ['sometimes', 'integer', 'between:0,1000000'],
        ]);

        $user = $request->user();
        try {
            $result = $improvement->improve($user, $data['prompt'], $data['kind'] ?? 'image', $data['max_cost'] ?? 0);
        } catch (InsufficientBalance $error) {
            return response()->json([
                'message' => 'Недостаточно токенов', 'code' => 'insufficient_balance',
                'required' => $error->required, 'balance' => $error->balance, 'quote' => $improvement->quote($user),
            ], 402);
        } catch (ProviderUnavailable $error) {
            return response()->json([
                'message' => $error->getMessage(), 'code' => 'improve_unavailable',
                'quote' => $improvement->quote($user), 'user' => new UserResource($user->refresh()),
            ], 503);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Попробуйте ещё раз через несколько секунд.', 'code' => 'improve_unavailable'], 503);
        }

        if (! isset($result['prompt'])) {
            return response()->json($result + [
                'message' => 'Стоимость изменилась. Проверьте цену и нажмите ещё раз.',
                'code' => 'improve_price_changed',
            ], 409);
        }

        return response()->json($result + ['user' => new UserResource($user->refresh())]);
    }
}
