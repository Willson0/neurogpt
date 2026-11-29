<?php

namespace Database\Seeders;

use App\Models\AiModel;
use App\Models\Bot\BotModel;
use App\Models\News;
use App\Services\Bot\BotSync;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The catalog: models, tools, news. Safe to run on every start. It fills the app tables (wa_*) from
 * config/neurogpt.php and .env, but never overwrites a row the admin has edited in the panel (edited_at), a row
 * linked to the bot (bot_model_id / prompt_id: the bot's values win), and never brings back a row the admin deleted.
 *
 * Bot tables are written only on an empty local database: when `models` has no rows at all, the config models
 * are added there too, because models.py requires a text, photo and video model for every user.
 * Then the bot catalog (models, prompts) is pulled into the app (BotSync::pullCatalog).
 */
class DatabaseSeeder extends Seeder
{
    /** Creates or refreshes a catalog row unless the admin owns it by now. */
    private function sync(string $class, array $key, array $attrs, string $tag): void
    {
        if (in_array($tag, (array) config('neurogpt.deleted'), true)) {
            return;
        }
        $row = $class::where($key)->first();
        if ($row?->bot_model_id || $row?->prompt_id) {
            return;
        }
        if ($row?->edited_at) {
            // An edited row keeps its values. Only a placeholder driver follows .env, e.g. once KIE_API_KEY appears.
            if (isset($attrs['driver']) && in_array($row->driver, ['fake', 'unavailable'], true) && $row->driver !== $attrs['driver']) {
                $row->update(['driver' => $attrs['driver'], 'provider_model' => $attrs['provider_model'] ?? $row->provider_model]);
            }

            return;
        }
        $class::updateOrCreate($key, $attrs);
    }

    public function run(): void
    {
        $emptyBot = BotModel::query()->getConnection()->getDriverName() === 'sqlite' && ! BotModel::query()->exists();

        $driver = config('neurogpt.providers.default');
        $kieDriver = config('neurogpt.providers.kie_driver');
        $text = config('neurogpt.providers.openai.text_model');
        $image = config('neurogpt.providers.openai.image_model');

        // ---- text (the bot chat) and images: the OpenAI-compatible provider ----
        $models = [
            'text' => [
                ['auto', 'Авто', 'Сама выберет лучшую модель', 1, 'Советуем', true, 'free', $text],
                ['fast', 'Быстрая', 'Короткие ответы за секунду', 1, null, true, 'free', $text],
                ['smart', 'Умная', 'Сложные задачи, код, анализ', 3, null, false, 'free', $text],
                ['long', 'Документы', 'Читает PDF и длинные тексты', 5, null, false, 'sub', $text],
            ],
            'image' => [
                ['auto', 'Авто', 'Хороший результат для любой идеи', 8, 'Советуем', true, 'free', $image],
                ['quick', 'Быстрая', 'Черновик, чтобы проверить идею', 4, null, true, 'free', $image],
                ['detail', 'Детальная', 'Мелкие детали и текст на картинке', 12, null, false, 'free', $image],
                ['photo', 'Фотореализм', 'Как настоящая фотография', 16, null, false, 'sub', $image],
            ],
        ];
        foreach ($models as $kind => $list) {
            foreach ($list as $i => [$slug, $name, $hint, $price, $badge, $fast, $min, $remote]) {
                $this->sync(AiModel::class, ['kind' => $kind, 'slug' => $slug], [
                    'name' => $name, 'hint' => $hint, 'price' => $price, 'badge' => $badge, 'is_fast' => $fast,
                    'min_plan' => $min, 'driver' => $driver, 'provider_model' => $remote, 'sort' => $i, 'is_active' => true,
                ], "model:$kind:$slug");
            }
        }

        // ---- video: kie.ai ----
        $video = config('neurogpt.video');
        $sort = 0;
        foreach ($video as $slug => $m) {
            $this->sync(AiModel::class, ['kind' => 'video', 'slug' => $slug], [
                'name' => $m['name'], 'hint' => $m['hint'], 'price' => $m['price'], 'badge' => $m['badge'] ?? null,
                'is_fast' => $m['fast'] ?? false, 'min_plan' => $m['min_plan'], 'driver' => $kieDriver,
                'provider_model' => $m['provider_model'], 'sort' => $sort++, 'is_active' => true,
                'options' => array_intersect_key($m, array_flip(['family', 'tier', 'mode', 'resolution', 'durations', 'formats'])),
            ], "model:video:$slug");
        }
        // Models of the previous catalog are switched off, their history stays.
        AiModel::where('kind', 'video')->whereNull('edited_at')->whereNull('bot_model_id')->whereNotIn('slug', array_keys($video))->update(['is_active' => false]);

        // ---- songs: hidden behind "Coming soon" until FEATURE_SONGS=true and a music model is set ----
        $songModel = config('neurogpt.providers.song_model');
        foreach ([
            ['auto', 'Авто', 'Сама выберет лучшую модель', 30, 'Советуем', false, 'free'],
            ['quick', 'Быстрая', 'Набросок мелодии за минуту', 20, null, true, 'free'],
            ['studio', 'Студия', 'Богаче звук и аранжировка', 50, null, false, 'sub'],
        ] as $i => [$slug, $name, $hint, $price, $badge, $fast, $min]) {
            $this->sync(AiModel::class, ['kind' => 'song', 'slug' => $slug], [
                'name' => $name, 'hint' => $hint, 'price' => $price, 'badge' => $badge, 'is_fast' => $fast, 'min_plan' => $min,
                'driver' => $songModel ? 'replicate' : 'unavailable', 'provider_model' => $songModel, 'sort' => $i,
                'is_active' => (bool) config('neurogpt.features.songs'),
            ], "model:song:$slug");
        }

        foreach ([
            ['suno-v6', 'Suno V6', 'Основная модель для песен', 30],
            ['suno-v6-mini', 'Suno V6 Mini', 'Быстрые наброски', 20],
            ['suno-v6-wild', 'Suno V6 Wild', 'Экспериментальное звучание', 50],
        ] as $i => [$slug, $name, $hint, $price]) {
            $this->sync(AiModel::class, ['kind' => 'song', 'slug' => $slug], [
                'name' => $name, 'hint' => $hint, 'price' => $price,
                'is_fast' => $i === 1, 'min_plan' => 'free', 'driver' => $kieDriver,
                'provider_model' => 'ai-music-api/generate', 'sort' => $i + 10,
                'is_active' => (bool) config('neurogpt.features.songs'),
            ], "model:song:$slug");
        }

        // ---- tools of the "Ещё" tab ----
        $sort = 0;
        foreach (config('neurogpt.tools') as $slug => $t) {
            $viaKie = $t['driver'] === 'kie' && $kieDriver !== 'unavailable';
            $video = ($t['output'] ?? null) === 'video';
            $this->sync(AiModel::class, ['kind' => 'tool', 'slug' => $slug], [
                'name' => $t['name'], 'hint' => $t['hint'], 'price' => $t['cost'], 'sort' => $sort++,
                // Without a kie.ai key, upscale and background removal fall back to the image model and its prompt.
                'driver' => $viaKie ? $kieDriver : $driver,
                'provider_model' => $viaKie ? $t['provider_model'] : $image,
                'options' => $viaKie ? array_intersect_key($t, array_flip(['family', 'tier', 'resolution', 'duration', 'factor'])) : null,
                // A video tool cannot fall back to an image model.
                'is_active' => $viaKie || ! $video,
            ], "model:tool:$slug");
        }
        AiModel::where('kind', 'tool')->whereNull('edited_at')->whereNotIn('slug', array_keys(config('neurogpt.tools')))->update(['is_active' => false]);

        // ---- news cards on the home screen ----
        $news = [
            ['Видео из текста и фото', 'Veo 3.1, Kling 3.0 и Seedance уже здесь', 'rocket', 'ember', 'video'],
            ['Позовите друга', 'Обоим по '.config('neurogpt.bonus.referral').' токенов', 'gift', 'gold', 'invite'],
            ['1 500 токенов выгоднее', 'Скидка 20% на большой пакет', 'moneybag', 'ink', 'topup'],
        ];
        foreach ($news as $i => [$title, $sub, $stk, $style, $action]) {
            $this->sync(News::class, ['title' => $title], ['subtitle' => $sub, 'sticker' => $stk, 'style' => $style, 'action' => $action, 'sort' => $i, 'is_active' => true], "news:$title");
        }
        News::whereNotIn('title', array_column($news, 0))->whereNull('edited_at')->update(['is_active' => false]);

        if ($emptyBot) {
            $this->fillEmptyBotCatalog();
        }
        app(BotSync::class)->pullCatalog();
    }

    /** A fresh local database: the config models go to the bot table `models` too, already linked. */
    private function fillEmptyBotCatalog(): void
    {
        $rows = AiModel::whereIn('kind', ['text', 'image', 'video'])->whereNull('bot_model_id')->where('is_active', true)->orderBy('kind')->orderBy('sort')->get();
        foreach ($rows as $m) {
            $bot = BotModel::create([
                'type' => BotModel::typeOf($m->kind), 'can_image' => $m->kind !== 'text', 'price' => $m->price,
                'name' => Str::limit((string) ($m->provider_model ?: $m->slug), 100, ''), 'text_name' => Str::limit($m->name, 100, ''),
                'tag' => $m->badge ?? '', 'only_sub' => $m->min_plan !== 'free', 'params' => (object) [],
            ]);
            $m->forceFill(['bot_model_id' => $bot->id])->saveQuietly();
        }
    }
}
