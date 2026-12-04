<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Validates and normalizes input. Rules per field, separated by "|":
 *   required, string (default), email, url, int, money, date, datetime, bool,
 *   in:a,b,c, min:n, max:n (length for strings, value for numbers), after_or_equal:field
 * Empty values become null. Money accepts "1.234,56" or "1234.56" and becomes "1234.56".
 */
final class Validator
{
    /** @var array<string, string> */
    public array $errors = [];
    /** @var array<string, mixed> */
    public array $data = [];

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $rules
     * @param array<string, string> $labels
     */
    public function __construct(private readonly array $input, private readonly array $rules, private readonly array $labels = [])
    {
    }

    public function passes(): bool
    {
        foreach ($this->rules as $field => $ruleString) {
            $rules = $this->parse($ruleString);
            $label = $this->labels[$field] ?? $field;
            $raw = $this->input[$field] ?? null;

            if (isset($rules['bool'])) {
                $this->data[$field] = in_array($raw, ['1', 1, 'on', 'true', true], true) ? 1 : 0;
                continue;
            }
            if (is_array($raw)) {
                $this->errors[$field] = "$label tem um formato inválido.";
                continue;
            }

            $value = $raw === null ? '' : trim((string) $raw);
            if ($value === '') {
                if (isset($rules['required'])) {
                    $this->errors[$field] = "Preencha $label.";
                }
                $this->data[$field] = null;
                continue;
            }

            $error = $this->check($value, $rules, $label, $normalized);
            if ($error !== null) {
                $this->errors[$field] = $error;
                continue;
            }
            $this->data[$field] = $normalized;
        }

        // Cross-field rules run after every field has been normalized.
        foreach ($this->rules as $field => $ruleString) {
            $rules = $this->parse($ruleString);
            if (isset($rules['after_or_equal'], $this->data[$field]) && !isset($this->errors[$field])) {
                $other = $rules['after_or_equal'];
                if (!empty($this->data[$other]) && $this->data[$field] < $this->data[$other]) {
                    $this->errors[$field] = sprintf('%s deve ser igual ou posterior a %s.', $this->labels[$field] ?? $field, $this->labels[$other] ?? $other);
                }
            }
        }

        return $this->errors === [];
    }

    /** @param array<string, string|true> $rules */
    private function check(string $value, array $rules, string $label, mixed &$normalized): ?string
    {
        $normalized = $value;

        if (isset($rules['email'])) {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                return "Informe um e-mail válido em $label.";
            }
            $normalized = mb_strtolower($value);
        }
        if (isset($rules['url']) && !preg_match('~^https?://[^\s]+$~i', $value)) {
            return "Informe um endereço começando com http:// ou https:// em $label.";
        }
        if (isset($rules['int'])) {
            if (!preg_match('/^-?\d+$/', $value)) {
                return "$label deve ser um número inteiro.";
            }
            $normalized = (int) $value;
        }
        if (isset($rules['money'])) {
            $number = parse_decimal($value);
            if ($number === null) {
                return "$label deve ser um valor numérico.";
            }
            $normalized = $number;
        }
        if (isset($rules['date'])) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) {
                return "Informe uma data válida em $label.";
            }
        }
        if (isset($rules['datetime'])) {
            $value = str_replace('T', ' ', $value);
            $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i', substr($value, 0, 16));
            if (!$date) {
                return "Informe data e hora válidas em $label.";
            }
            $normalized = $date->format('Y-m-d H:i:00');
        }
        if (isset($rules['in'])) {
            $allowed = explode(',', (string) $rules['in']);
            if (!in_array($value, $allowed, true)) {
                return "Escolha uma opção válida em $label.";
            }
        }

        $isNumber = isset($rules['int']) || isset($rules['money']);
        if (isset($rules['min'])) {
            $min = (float) $rules['min'];
            if ($isNumber ? (float) $normalized < $min : mb_strlen($value) < $min) {
                return $isNumber ? "$label deve ser no mínimo {$rules['min']}." : "$label deve ter pelo menos {$rules['min']} caracteres.";
            }
        }
        if (isset($rules['max'])) {
            $max = (float) $rules['max'];
            if ($isNumber ? (float) $normalized > $max : mb_strlen($value) > $max) {
                return $isNumber ? "$label deve ser no máximo {$rules['max']}." : "$label deve ter no máximo {$rules['max']} caracteres.";
            }
        }
        return null;
    }

    /** @return array<string, string|true> */
    private function parse(string $rules): array
    {
        $out = [];
        foreach (explode('|', $rules) as $rule) {
            if ($rule === '') {
                continue;
            }
            [$name, $arg] = array_pad(explode(':', $rule, 2), 2, true);
            $out[$name] = $arg;
        }
        return $out;
    }
}
