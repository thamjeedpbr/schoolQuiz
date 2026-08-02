<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * Which API an AiModel row speaks to.
 *
 * The enum is the only part of a model that is code; everything else (its id,
 * its key, whether it is the default) is a row an administrator edits.
 *
 * Most of these providers serve OpenAI's /chat/completions shape, so they share
 * one driver and differ only in the handful of facts below - the base URL, what
 * the token limit is called, and whether the endpoint honours JSON mode. Adding
 * another OpenAI-compatible provider is one case here and nothing else; a
 * provider with its own request shape (Anthropic, Gemini) also needs a driver.
 *
 * The URLs live here rather than in config/quiz.php on purpose: they are not
 * tunable knobs, they are part of what the provider *is*. Changing one is
 * changing which service you are talking to.
 */
enum AiProvider: string
{
    use HasEnumHelpers;

    case Anthropic = 'anthropic';
    case OpenAi = 'openai';
    case Gemini = 'gemini';
    case OpenRouter = 'openrouter';
    case Groq = 'groq';
    case DeepSeek = 'deepseek';
    case GitHubModels = 'github_models';

    public function label(): string
    {
        return match ($this) {
            self::Anthropic => 'Anthropic (Claude)',
            self::OpenAi => 'OpenAI (ChatGPT)',
            self::Gemini => 'Google (Gemini)',
            self::OpenRouter => 'OpenRouter (many models, one key)',
            self::Groq => 'Groq (fast, generous free tier)',
            self::DeepSeek => 'DeepSeek',
            self::GitHubModels => 'GitHub Models',
        };
    }

    /** True when this provider speaks OpenAI's /chat/completions dialect. */
    public function isOpenAiCompatible(): bool
    {
        return match ($this) {
            self::Anthropic, self::Gemini => false,
            default => true,
        };
    }

    /** Base URL for the OpenAI-compatible providers; unused by the others. */
    public function baseUrl(): string
    {
        return match ($this) {
            self::OpenAi => 'https://api.openai.com/v1',
            self::OpenRouter => 'https://openrouter.ai/api/v1',
            self::Groq => 'https://api.groq.com/openai/v1',
            self::DeepSeek => 'https://api.deepseek.com/v1',
            self::GitHubModels => 'https://models.github.ai/inference',
            self::Anthropic, self::Gemini => '',
        };
    }

    /**
     * OpenAI renamed the output cap to `max_completion_tokens`; every gateway
     * that copied the older API still wants `max_tokens`, and rejects the new
     * name outright.
     */
    public function maxTokensParam(): string
    {
        return $this === self::OpenAi ? 'max_completion_tokens' : 'max_tokens';
    }

    /**
     * Whether to ask for `response_format: json_object`.
     *
     * Only sent where every model on the platform honours it. On the gateways
     * it depends on which model is picked, and an unsupported request is a hard
     * 400 - so we skip it there and lean on the generator's own fence-stripping
     * parser, which handles a chatty reply anyway.
     */
    public function supportsJsonMode(): bool
    {
        return match ($this) {
            self::OpenAi, self::Groq, self::DeepSeek => true,
            default => false,
        };
    }

    /** Where an administrator gets a key. Shown on the model form. */
    public function keyUrl(): string
    {
        return match ($this) {
            self::Anthropic => 'https://console.anthropic.com/settings/keys',
            self::OpenAi => 'https://platform.openai.com/api-keys',
            self::Gemini => 'https://aistudio.google.com/apikey',
            self::OpenRouter => 'https://openrouter.ai/keys',
            self::Groq => 'https://console.groq.com/keys',
            self::DeepSeek => 'https://platform.deepseek.com/api_keys',
            self::GitHubModels => 'https://github.com/settings/tokens',
        };
    }

    /**
     * Whether the provider has a no-card free tier worth telling an
     * administrator about. Free tiers move constantly - this only decides
     * whether the form shows a "free tier" hint, never what is charged.
     */
    public function hasFreeTier(): bool
    {
        return match ($this) {
            self::Anthropic, self::OpenAi => false,
            default => true,
        };
    }

    /**
     * Model ids to offer as suggestions on the form.
     *
     * A hint in a datalist, never a validation list: providers add and retire
     * ids constantly, and the field stays free text so a new model can be typed
     * in the day it ships without waiting for a deploy.
     *
     * @return list<string>
     */
    public function suggestedModels(): array
    {
        return match ($this) {
            self::Anthropic => ['claude-sonnet-5', 'claude-haiku-4-5-20251001'],
            self::OpenAi => ['gpt-4o-mini', 'gpt-4o'],
            self::Gemini => ['gemini-2.5-flash-lite', 'gemini-2.5-flash'],
            self::OpenRouter => [
                'deepseek/deepseek-chat-v3-0324:free',
                'meta-llama/llama-3.3-70b-instruct:free',
                'qwen/qwen3-coder:free',
            ],
            self::Groq => ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant', 'gemma2-9b-it'],
            self::DeepSeek => ['deepseek-chat', 'deepseek-reasoner'],
            self::GitHubModels => ['openai/gpt-4o-mini', 'openai/gpt-4o'],
        };
    }
}
