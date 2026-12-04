<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Session;
use App\Support\Labels;

/** Escapes any value for HTML output (text and attributes). */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** @param array<string, mixed> $query */
function url(string $path, array $query = []): string
{
    $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');
    return $path . ($query ? '?' . http_build_query($query) : '');
}

function asset(string $path): string
{
    $file = BASE_PATH . '/public/assets/' . ltrim($path, '/');
    $version = is_file($file) ? filemtime($file) : 0;
    return '/assets/' . ltrim($path, '/') . '?v=' . $version;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Session::csrfToken()) . '">';
}

function old(string $key, mixed $default = ''): mixed
{
    $old = Session::flashed('old', []);
    return array_key_exists($key, $old) ? $old[$key] : $default;
}

function has_old(): bool
{
    return Session::flashed('old', []) !== [];
}

function field_error(string $key): ?string
{
    return Session::flashed('errors', [])[$key] ?? null;
}

/** Parses "1.234,56", "1234.56" or "1234,5" into a normalized decimal string. */
function parse_decimal(string $value): ?string
{
    $value = str_replace(['R$', ' ', "\u{00A0}"], '', trim($value));
    if (str_contains($value, ',')) {
        $value = str_replace('.', '', $value);
        $value = str_replace(',', '.', $value);
    }
    if (!is_numeric($value)) {
        return null;
    }
    return number_format((float) $value, 2, '.', '');
}

function money(mixed $value): string
{
    return 'R$ ' . number_format((float) $value, 2, ',', '.');
}

function num(mixed $value, int $decimals = 0): string
{
    return number_format((float) $value, $decimals, ',', '.');
}

function pct(float $value): string
{
    return number_format($value, 1, ',', '.') . '%';
}

/** Value for <input type="number" step="0.01">. */
function decimal_input(mixed $value): string
{
    return $value === null || $value === '' ? '' : number_format((float) $value, 2, '.', '');
}

function date_br(?string $date): string
{
    if (!$date) {
        return '';
    }
    $ts = strtotime($date);
    return $ts ? date('d/m/Y', $ts) : '';
}

function datetime_br(?string $date): string
{
    if (!$date) {
        return '';
    }
    $ts = strtotime($date);
    return $ts ? date('d/m/Y H:i', $ts) : '';
}

function today(): string
{
    return date('Y-m-d');
}

function label(string $group, ?string $value): string
{
    return Labels::label($group, $value);
}

function badge(string $group, ?string $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    return '<span class="badge badge-' . e(Labels::tone($group, $value)) . '">' . e(Labels::label($group, $value)) . '</span>';
}

/** @return array<string, mixed>|null */
function auth_user(): ?array
{
    return App::get()->auth->user();
}

function can(string $ability): bool
{
    return App::get()->auth->can($ability);
}

function module_on(string $key): bool
{
    return App::get()->modules->enabled($key);
}

function selected(mixed $a, mixed $b): string
{
    return (string) $a === (string) $b ? ' selected' : '';
}

function checked(mixed $value): string
{
    return in_array($value, [1, '1', true, 'on'], true) ? ' checked' : '';
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = mb_substr($parts[0] ?? '', 0, 1);
    $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
    return mb_strtoupper($first . $last);
}

function icon(string $name): string
{
    return App::get()->view->partial('partials/icon', ['name' => $name]);
}

/** Business days between two dates, inclusive (Mon–Fri). */
function business_days(string $start, string $end): int
{
    $days = 0;
    $current = new DateTimeImmutable($start);
    $last = new DateTimeImmutable($end);
    while ($current <= $last) {
        if ((int) $current->format('N') < 6) {
            $days++;
        }
        $current = $current->modify('+1 day');
    }
    return $days;
}

const MONTHS_PT = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
const MONTHS_SHORT_PT = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
