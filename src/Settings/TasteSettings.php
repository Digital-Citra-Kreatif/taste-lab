<?php

declare(strict_types=1);

namespace TasteLab\Settings;

use Closure;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\ListInput;
use Sunrice\Admin\Resources\Forms\NumberInput;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Resources\Forms\Select;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Forms\Toggle;
use Sunrice\Admin\Settings\Settings;

/**
 * DB-backed Taste Lab settings (AI tiers, Decisions/Embeddings, logging & budgets).
 * Unset (null) properties defer to config/taste.php and .env defaults.
 */
final class TasteSettings extends Settings
{
    public ?string $cheap_provider = null;

    public ?string $cheap_model = null;

    public ?string $cheap_fallbacks = null;

    public ?string $profile_provider = null;

    public ?string $profile_model = null;

    public ?string $profile_fallbacks = null;

    public ?string $create_provider = null;

    public ?string $create_model = null;

    public ?string $create_fallbacks = null;

    public ?string $image_provider = null;

    public ?string $image_model = null;

    public ?string $image_fallbacks = null;

    public ?string $decisions_model = null;

    public ?string $decisions_fallbacks = null;

    public ?int $decisions_timeout_seconds = null;

    public ?string $embeddings_model = null;

    public ?int $ai_timeout_seconds = null;

    public ?bool $ai_store_prompts = null;

    public ?int $ai_prompt_retention_days = null;

    public ?float $budget_curation_monthly_usd = null;

    public ?float $budget_project_create_usd = null;

    public ?float $budget_global_daily_usd = null;

    public static function key(): string
    {
        return 'taste';
    }

    public static function label(): string
    {
        return 'Taste Lab';
    }

    public static function description(): string
    {
        return 'Configure AI model tiers, failover chains, logging retention, and spend budgets. Saved values override config/taste.php and .env defaults.';
    }

    public static function form(Form $form): Form
    {
        $providers = self::providerOptions();

        return $form->schema([
            Section::make('Budgets')
                ->description('Spend caps in USD. Queued jobs pause and admins are notified when a cap is reached.')
                ->columns(3)
                ->schema([
                    NumberInput::make('budget_global_daily_usd')
                        ->label('Global daily cap (USD)')
                        ->min(0)
                        ->step(0.01)
                        ->required(),
                    NumberInput::make('budget_curation_monthly_usd')
                        ->label('Monthly curation cap (USD)')
                        ->min(0)
                        ->step(0.01)
                        ->required(),
                    NumberInput::make('budget_project_create_usd')
                        ->label('Per-project Create cap (USD)')
                        ->min(0)
                        ->step(0.01)
                        ->required(),
                ]),

            Section::make('Cheap tier')
                ->description('Used for design descriptions, round-break summaries, and Decisions last-resort fallback.')
                ->columns(2)
                ->schema([
                    Select::make('cheap_provider')->label('Primary provider')->options($providers)->required(),
                    TextInput::make('cheap_model')->label('Primary model')->maxLength(160)->required(),
                    ListInput::make('cheap_fallbacks')
                        ->label('Fallbacks (provider:model)')
                        ->addLabel('Add fallback')
                        ->help('One per line in provider:model format, e.g. openrouter:meta/muse-ember-1.1:free')
                        ->rules([self::tierFallbackRule($providers)])
                        ->span(2),
                ]),

            Section::make('Profile tier')
                ->description('Used for taste profile narrative and structured synthesis.')
                ->columns(2)
                ->schema([
                    Select::make('profile_provider')->label('Primary provider')->options($providers)->required(),
                    TextInput::make('profile_model')->label('Primary model')->maxLength(160)->required(),
                    ListInput::make('profile_fallbacks')
                        ->label('Fallbacks (provider:model)')
                        ->addLabel('Add fallback')
                        ->rules([self::tierFallbackRule($providers)])
                        ->span(2),
                ]),

            Section::make('Create tier')
                ->description('Used for Create briefs, design tokens, and HTML page directions.')
                ->columns(2)
                ->schema([
                    Select::make('create_provider')->label('Primary provider')->options($providers)->required(),
                    TextInput::make('create_model')->label('Primary model')->maxLength(160)->required(),
                    ListInput::make('create_fallbacks')
                        ->label('Fallbacks (provider:model)')
                        ->addLabel('Add fallback')
                        ->rules([self::tierFallbackRule($providers)])
                        ->span(2),
                ]),

            Section::make('Image tier')
                ->description('Used for generating hero and section imagery in Create runs.')
                ->columns(2)
                ->schema([
                    Select::make('image_provider')->label('Primary provider')->options($providers)->required(),
                    TextInput::make('image_model')->label('Primary model')->maxLength(160)->required(),
                    ListInput::make('image_fallbacks')
                        ->label('Fallbacks (provider:model)')
                        ->addLabel('Add fallback')
                        ->rules([self::tierFallbackRule($providers)])
                        ->span(2),
                ]),

            Section::make('Decisions & Embeddings')
                ->description('OpenRouter Decisions API chain and embedding model. Changing the embedding model requires re-embedding the design library.')
                ->columns(2)
                ->schema([
                    TextInput::make('decisions_model')->label('Decisions primary model')->maxLength(160)->required(),
                    NumberInput::make('decisions_timeout_seconds')->label('Decisions timeout (seconds)')->integer()->min(1)->max(300)->required(),
                    ListInput::make('decisions_fallbacks')
                        ->label('Decisions fallbacks')
                        ->addLabel('Add fallback model')
                        ->span(2),
                    TextInput::make('embeddings_model')
                        ->label('Embeddings model')
                        ->maxLength(160)
                        ->help('Never mix vectors from different models; switching requires re-embedding.')
                        ->required()
                        ->span(2),
                ]),

            Section::make('AI Call Logging & Timeouts')
                ->description('Request timeout and prompt body debugging retention.')
                ->columns(3)
                ->schema([
                    NumberInput::make('ai_timeout_seconds')->label('Default timeout (seconds)')->integer()->min(1)->max(600)->required(),
                    NumberInput::make('ai_prompt_retention_days')->label('Prompt retention (days)')->integer()->min(1)->max(365)->required(),
                    Toggle::make('ai_store_prompts')->label('Store prompt bodies for debugging'),
                ]),
        ]);
    }

    /**
     * Effective defaults from config('taste') for pre-filling unset form fields.
     *
     * @return array<string, string|int|float|bool>
     */
    public static function configDefaults(): array
    {
        return [
            'cheap_provider' => (string) config('taste.tiers.cheap.provider', 'meta'),
            'cheap_model' => (string) config('taste.tiers.cheap.model', 'muse-ember-1.1'),
            'cheap_fallbacks' => self::formatTierFallbacks((array) config('taste.tiers.cheap.fallbacks', [])),
            'profile_provider' => (string) config('taste.tiers.profile.provider', 'openrouter'),
            'profile_model' => (string) config('taste.tiers.profile.model', 'anthropic/claude-sonnet-5.5'),
            'profile_fallbacks' => self::formatTierFallbacks((array) config('taste.tiers.profile.fallbacks', [])),
            'create_provider' => (string) config('taste.tiers.create.provider', 'openrouter'),
            'create_model' => (string) config('taste.tiers.create.model', 'anthropic/claude-opus-5.5'),
            'create_fallbacks' => self::formatTierFallbacks((array) config('taste.tiers.create.fallbacks', [])),
            'image_provider' => (string) config('taste.tiers.image.provider', 'openrouter'),
            'image_model' => (string) config('taste.tiers.image.model', 'google/gemini-nano-banana-3'),
            'image_fallbacks' => self::formatTierFallbacks((array) config('taste.tiers.image.fallbacks', [])),
            'decisions_model' => (string) config('taste.decisions.model', 'typesafe/jev-1.14'),
            'decisions_fallbacks' => implode("\n", array_values(array_filter(array_map('strval', (array) config('taste.decisions.fallbacks', []))))),
            'decisions_timeout_seconds' => (int) config('taste.decisions.timeout_seconds', 20),
            'embeddings_model' => (string) config('taste.embeddings.model', 'google/gemini-embedding-2'),
            'ai_timeout_seconds' => (int) config('taste.ai.timeout_seconds', 60),
            'ai_store_prompts' => (bool) config('taste.ai.store_prompts', false),
            'ai_prompt_retention_days' => (int) config('taste.ai.prompt_retention_days', 14),
            'budget_curation_monthly_usd' => (float) config('taste.budgets.curation_monthly_usd', 50.0),
            'budget_project_create_usd' => (float) config('taste.budgets.project_create_usd', 10.0),
            'budget_global_daily_usd' => (float) config('taste.budgets.global_daily_usd', 20.0),
        ];
    }

    /**
     * @param  array<mixed>  $fallbacks
     */
    public static function formatTierFallbacks(array $fallbacks): string
    {
        $lines = [];
        foreach ($fallbacks as $entry) {
            if (is_array($entry) && is_string($entry['provider'] ?? null) && is_string($entry['model'] ?? null) && $entry['model'] !== '') {
                $lines[] = $entry['provider'].':'.$entry['model'];
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<array{provider: string, model: string}>
     */
    public static function parseTierFallbacks(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        $parsed = [];
        foreach (ListInput::items($value) as $line) {
            if (str_contains($line, ':')) {
                [$provider, $model] = explode(':', $line, 2);
                $provider = trim($provider);
                $model = trim($model);
                if ($provider !== '' && $model !== '') {
                    $parsed[] = ['provider' => $provider, 'model' => $model];
                }
            }
        }

        return $parsed;
    }

    /** @return array<string, string> */
    private static function providerOptions(): array
    {
        $options = [];
        foreach (array_keys((array) config('taste.providers', ['openrouter' => [], 'meta' => []])) as $key) {
            $options[(string) $key] = match ((string) $key) {
                'openrouter' => 'OpenRouter',
                'meta' => 'Meta API',
                default => ucfirst((string) $key),
            };
        }

        return $options;
    }

    /**
     * @param  array<string, string>  $providers
     * @return Closure(string, mixed, Closure): void
     */
    private static function tierFallbackRule(array $providers): Closure
    {
        $allowedProviders = array_keys($providers);

        return static function (string $attribute, mixed $value, Closure $fail) use ($allowedProviders): void {
            if ($value === null || $value === '') {
                return;
            }

            foreach (ListInput::items($value) as $line) {
                if (! str_contains($line, ':')) {
                    $fail("Fallback \"{$line}\" must use provider:model format.");

                    return;
                }

                [$provider, $model] = explode(':', $line, 2);
                if (! in_array(trim($provider), $allowedProviders, true) || trim($model) === '') {
                    $fail("Fallback \"{$line}\" must specify a valid provider (".implode(', ', $allowedProviders).') and a model name.');

                    return;
                }
            }
        };
    }
}
