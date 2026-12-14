<?php

namespace App\Models;

use App\Models\Bot\BotModel;
use App\Services\Generation\ImageResolution;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A model of the app catalog (wa_models): how it is shown and which provider runs it.
 *
 * When bot_model_id points to a row of the bot table `models`, that row is the source of truth for
 * name (text_name), price and subscription access (only_sub): they are read from it, and a change made in the
 * admin panel is written back to it, so the bot and the app always charge the same. Tools and songs have no
 * bot counterpart and keep their own values.
 */
class AiModel extends Model
{
    protected $table = 'wa_models';

    protected $fillable = [
        'bot_model_id', 'slug', 'kind', 'name', 'hint', 'price', 'badge', 'is_fast', 'min_plan', 'driver',
        'provider_model', 'options', 'sort', 'is_active', 'edited_at',
    ];

    protected $with = ['bot'];

    protected function casts(): array
    {
        return ['price' => 'integer', 'is_fast' => 'boolean', 'is_active' => 'boolean', 'options' => 'array', 'bot_model_id' => 'integer'];
    }

    protected static function booted(): void
    {
        // Values changed through the linked fields go to the bot row in the same save.
        static::saved(function (AiModel $m) {
            $bot = $m->relationLoaded('bot') ? $m->getRelation('bot') : null;
            if ($bot && $bot->isDirty()) {
                $bot->save();
            }
        });
    }

    public function bot(): BelongsTo
    {
        return $this->belongsTo(BotModel::class, 'bot_model_id');
    }

    private function linked(): ?BotModel
    {
        if (! $this->bot_model_id) {
            return null;
        }

        return $this->getRelationValue('bot');
    }

    public function getNameAttribute($value): ?string
    {
        return ($bot = $this->linked()) ? ($bot->text_name ?: $bot->name) : $value;
    }

    public function setNameAttribute($value): void
    {
        $this->attributes['name'] = $value;
        if ($bot = $this->linked()) {
            $bot->text_name = Str::limit((string) $value, 100, '');
        }
    }

    public function getPriceAttribute($value): int
    {
        return ($bot = $this->linked()) ? (int) $bot->price : (int) $value;
    }

    public function setPriceAttribute($value): void
    {
        $this->attributes['price'] = (int) $value;
        if ($bot = $this->linked()) {
            $bot->price = (int) $value;
        }
    }

    public function getHintAttribute($value): ?string
    {
        $description = $this->linked()?->params['description'] ?? null;

        return is_string($description) && $description !== '' ? $description : $value;
    }

    public function setHintAttribute($value): void
    {
        $this->attributes['hint'] = $value;
        if ($bot = $this->linked()) {
            $params = $bot->params ?? [];
            if ($value === null || $value === '') {
                unset($params['description']);
            } else {
                $params['description'] = $value;
            }
            $bot->params = (object) $params;
        }
    }

    public function getBadgeAttribute($value): ?string
    {
        return $this->linked()?->tag ?: $value;
    }

    public function setBadgeAttribute($value): void
    {
        $this->attributes['badge'] = $value;
        if ($bot = $this->linked()) {
            $bot->tag = (string) $value;
        }
    }

    public function getProviderModelAttribute($value): ?string
    {
        // Video model names in the bot can be aliases. Their Kie mapping is configured in the web app.
        return (in_array($this->kind, ['image', 'text'], true) ? $this->linked()?->name : null) ?: $value;
    }

    public function getMinPlanAttribute($value): string
    {
        return $this->linked()?->minPlan() ?? (($value ?: 'free') === 'free' ? 'free' : 'sub');
    }

    public function setMinPlanAttribute($value): void
    {
        $requiresSubscription = ($value ?: 'free') !== 'free';
        $this->attributes['min_plan'] = $requiresSubscription ? 'sub' : 'free';
        if ($bot = $this->linked()) {
            $bot->only_sub = $requiresSubscription;
        }
    }

    public function scopeActive($q)
    {
        return $q->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('bot_model_id')->orWhereHas('bot'))
            ->orderBy('sort');
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    /** @return array<int, int|float> seconds => price multiplier */
    public function durations(): array
    {
        return $this->option('durations') ?: ($this->kind === 'video' ? [5 => 1, 10 => 2] : []);
    }

    public function referenceLimit(): int
    {
        $max = $this->photoCapacity();

        return max(0, min($max, (int) $this->option('reference_limit', min(4, $max))));
    }

    public function photoCapacity(): int
    {
        if ($this->kind === 'image' && (in_array($this->driver, ['openai', 'fake'], true) || $this->isKieImage15())) {
            return 4;
        }
        if ($this->kind === 'video' && in_array($this->driver, ['kie', 'fake'], true)) {
            return match ($this->option('family')) {
                'seedance' => 9,
                'veo', 'kling' => 2,
                default => 1,
            };
        }

        return 1;
    }

    public function isKieImage15(): bool
    {
        return $this->kind === 'image' && $this->driver === 'kie'
            && in_array($this->provider_model, ['gpt-image/1.5-text-to-image', 'gpt-image/1.5-image-to-image'], true);
    }

    public function videoCapacity(): int
    {
        return $this->kind === 'video' && in_array($this->driver, ['kie', 'fake'], true)
            && $this->option('family') === 'seedance' ? 3 : 0;
    }

    public function videoReferenceLimit(): int
    {
        $legacy = $this->option('video_reference') === true ? 1 : 0;

        return max(0, min($this->videoCapacity(), (int) $this->option('video_reference_limit', $legacy)));
    }

    public function acceptsVideoReference(): bool
    {
        return $this->videoReferenceLimit() > 0;
    }

    /** Keep existing prices when switching from detail levels to output resolutions. */
    public function imageRates(bool $overridesOnly = false): array
    {
        $prices = [];
        foreach ((array) $this->option('quality_rates') as $key => $price) {
            $prices[ImageResolution::key($key)] = $price;
        }
        if ($overridesOnly) {
            return array_intersect_key($prices, ImageResolution::PRESETS);
        }
        $weights = ['fhd' => 1, 'hd' => 0.5, '2k' => 1.5, 'qhd' => 1.75, '4k' => 2];
        $selected = array_map([ImageResolution::class, 'key'], (array) $this->option('quality_levels'));
        $keys = array_intersect($selected, array_keys($weights)) ?: ['fhd', '2k', '4k'];
        $rates = [];
        foreach ($keys as $key) {
            $rates[$key] = $prices[$key] ?? round($this->price * $weights[$key]);
        }

        return $rates;
    }

    /** Token prices per output image or per second of video. */
    public function qualityRates(): array
    {
        if (! in_array($this->kind, ['image', 'video'], true)) {
            return [];
        }
        if ($this->kind === 'image') {
            return $this->imageRates();
        }
        $levels = match (true) {
            $this->kind === 'video' && in_array($this->driver, ['kie', 'fake'], true) => match ($this->option('family')) {
                'seedance' => ['480p' => 1, '720p' => 2],
                'veo' => ['720p' => 1, '1080p' => 1.5, '4k' => 3],
                'kling' => ['std' => 1, 'pro' => 1.5, '4K' => 3.5],
                default => ['default' => 1],
            },
            default => ['default' => 1],
        };
        $default = $this->option('resolution', $this->option('mode'));
        if (isset($levels[$default])) {
            $levels = [$default => $levels[$default]] + $levels;
        }
        $base = $this->price;
        if ($this->kind === 'video') {
            $legacy = $this->durations();
            $first = array_key_first($legacy);
            $base = $base * $legacy[$first] / $first;
        }
        $factor = reset($levels);
        $prices = $this->option('quality_rates', []);
        foreach ($levels as $key => $weight) {
            $levels[$key] = $prices[$key] ?? round($base * $weight / $factor, $this->kind === 'video' ? 2 : 0);
        }

        // Explicit order survives MySQL JSON key sorting. Older price overrides remain partial.
        $selected = $this->option('quality_levels', []);
        if (is_array($selected) && $selected) {
            $rates = [];
            foreach ($selected as $key) {
                $rates[$key] = $prices[$key] ?? $levels[$key] ?? $base;
            }

            return $rates;
        }

        return $levels;
    }

    public function videoSeconds(): array
    {
        $supported = match ($this->option('family')) {
            'seedance' => range(4, 15),
            'kling' => range(3, 15),
            'veo' => [4, 6, 8],
            default => array_keys($this->durations()),
        };
        $configured = array_keys($this->durations());
        $original = config("neurogpt.video.{$this->slug}.durations");
        if ($original && $configured !== array_keys($original)) {
            return array_values(array_intersect($supported, $configured)) ?: $supported;
        }

        return $supported;
    }

    public function defaultSeconds(): int
    {
        $legacy = array_key_first($this->durations());

        return in_array($legacy, $this->videoSeconds(), true) ? $legacy : $this->videoSeconds()[0];
    }

    /** @return list<string> */
    public function formats(): array
    {
        if ($this->kind === 'image' && ($this->isKieImage15() || in_array($this->driver, ['openai', 'fake'], true))) {
            return ['1:1', '2:3', '3:2', '9:16', '16:9'];
        }

        return $this->option('formats') ?: ['1:1', '9:16', '16:9'];
    }
}
