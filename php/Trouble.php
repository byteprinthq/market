<?php

declare(strict_types=1);

namespace Market;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something a person can understand went wrong. The page has words for every code (trouble.* in resources/lang). */
final class Trouble extends RuntimeException
{
    /** @param array<string, string|int> $values */
    public function __construct(public readonly string $why, public readonly array $values = [], public readonly int $status = 422)
    {
        parent::__construct($why);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['trouble' => $this->why, 'values' => (object) $this->values, 'errors' => [['code' => 'Market', 'status' => (string) $this->status, 'detail' => $this->words()]]], $this->status);
    }

    /** A refusal is an answer, not a fault of the panel. */
    public function report(): bool
    {
        return true;
    }

    public function words(): string
    {
        $key = "ext-market::ui.trouble.{$this->why}";
        $one = ($this->values['count'] ?? $this->values['wait'] ?? null) === 1 && trans()->has("{$key}_one") ? '_one' : '';

        return (string) __($key.$one, $this->values, request()->user()?->language);
    }

    /** Worth another try by itself in a moment. */
    public function passes(): bool
    {
        return in_array($this->why, ['silent', 'busy', 'node'], true);
    }
}
