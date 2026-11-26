<?php

declare(strict_types=1);

namespace Jengo\Base\Validation;

class Step
{
    public function __construct(
        public string $mode,
        public array $fields = [],
        public ?array $rules = null,
        public ?array $messages = null
    ) {
    }

    public static function only(array $fields, ?array $rules = null, ?array $messages = null): self
    {
        return new self('only', $fields, $rules, $messages);
    }

    public static function except(array $fields, ?array $rules = null, ?array $messages = null): self
    {
        return new self('except', $fields, $rules, $messages);
    }

    public function validateMode(): void
    {
        if (!in_array($this->mode, ['only', 'except'], true)) {
            throw new \RuntimeException(
                'The provided mode for step action is invalid.'
            );
        }
    }

    public function isOnly(): bool
    {
        return $this->mode === 'only';
    }

    public function isExcept(): bool
    {
        return $this->mode === 'except';
    }

    public function matchesField(string $ruleKey, string $targetField): bool
    {
        return $ruleKey === $targetField || str_starts_with($ruleKey, $targetField . '.');
    }

    public function matchesAnyField(string $ruleKey, array $fields): bool
    {
        foreach ($fields as $field) {
            if ($this->matchesField($ruleKey, $field)) {
                return true;
            }
        }

        return false;
    }

    public function getRules(array $rules): array
    {
        $this->validateMode();

        $mergedRules = array_merge(
            $rules,
            $this->rules ?? []
        );

        return array_filter($mergedRules, function ($k) {
            $matches = $this->matchesAnyField($k, $this->fields);

            return $this->isOnly() ? $matches : !$matches;
        }, ARRAY_FILTER_USE_KEY);
    }

    public function getMessages(?array $defaultMessages = null): array
    {
        return array_merge($defaultMessages ?? [], $this->messages ?? []);
    }
}
