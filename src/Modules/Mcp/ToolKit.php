<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\App;
use App\Core\CrudController;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\ValidationException;
use App\Support\Labels;
use Closure;

/**
 * Helpers shared by the tool definitions.
 *
 * Writes go through bridge(): it runs the same route the screen posts to, as the token's user,
 * so module switches, abilities, ownership checks, validation and business rules are exactly
 * the ones of the web app. Reads are dedicated queries that mirror each screen's visibility.
 */
final class ToolKit
{
    public readonly Database $db;

    public function __construct(public readonly App $app)
    {
        $this->db = $app->db;
    }

    public function userId(): int
    {
        return (int) $this->app->auth->id();
    }

    public function can(string $ability): bool
    {
        return $this->app->auth->can($ability);
    }

    public function moduleOn(string $key): bool
    {
        return $this->app->modules->enabled($key);
    }

    // ---------------------------------------------------------------- tool definition

    /**
     * @param array<string, array<string, mixed>> $properties JSON Schema properties
     * @param list<string> $required
     * @param Closure(array<string, mixed>): mixed $handler
     * @param string $kind read | write | delete
     * @return array<string, mixed>
     */
    public function tool(string $name, string $title, string $description, string $module, array $properties, array $required, Closure $handler, string $kind = 'read', ?string $can = null): array
    {
        return compact('name', 'title', 'description', 'module', 'properties', 'required', 'handler', 'kind', 'can');
    }

    // ---------------------------------------------------------------- schema helpers

    /** @return array<string, mixed> */
    public static function str(string $description, ?int $max = null): array
    {
        return array_filter(['type' => 'string', 'description' => $description, 'maxLength' => $max]);
    }

    /** @return array<string, mixed> */
    public static function int(string $description): array
    {
        return ['type' => 'integer', 'description' => $description];
    }

    /** @return array<string, mixed> */
    public static function money(string $description): array
    {
        return ['type' => 'number', 'description' => $description . ' (em reais, ponto como separador decimal).'];
    }

    /** @return array<string, mixed> */
    public static function date(string $description): array
    {
        return ['type' => 'string', 'format' => 'date', 'description' => $description . ' (AAAA-MM-DD).'];
    }

    /** @return array<string, mixed> */
    public static function datetime(string $description): array
    {
        return ['type' => 'string', 'description' => $description . ' (AAAA-MM-DD HH:MM, horário de Brasília).'];
    }

    /** @return array<string, mixed> */
    public static function bool(string $description): array
    {
        return ['type' => 'boolean', 'description' => $description];
    }

    /**
     * Enum from a Labels group; the description lists what each value means in Portuguese.
     *
     * @param list<string>|null $only restrict to these values
     * @return array<string, mixed>
     */
    public static function enum(string $group, string $description, ?array $only = null): array
    {
        $options = Labels::options($group);
        if ($only !== null) {
            $options = array_intersect_key($options, array_flip($only));
        }
        $legend = implode(', ', array_map(static fn ($k, $v) => "$k = $v", array_keys($options), $options));
        return ['type' => 'string', 'enum' => array_map('strval', array_keys($options)), 'description' => "$description ($legend)."];
    }

    /** @return array<string, array<string, mixed>> */
    public static function paging(): array
    {
        return [
            'page' => self::int('Página (começa em 1).'),
            'limit' => self::int('Itens por página, até 50 (padrão 20).'),
        ];
    }

    // ---------------------------------------------------------------- CRUD screens as tools

    public function crud(string $class): CrudController
    {
        return new $class($this->app);
    }

    /**
     * JSON Schema properties for a CRUD screen's form.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
     */
    public function crudSchema(string $class): array
    {
        $properties = [];
        $required = [];
        foreach ($this->crud($class)->fieldDefinitions() as $field) {
            $label = $field['label'] . (isset($field['help']) ? '. ' . $field['help'] : '');
            $max = preg_match('/max:(\d+)/', (string) ($field['rules'] ?? ''), $m) ? (int) $m[1] : null;
            $properties[$field['name']] = match (true) {
                $field['type'] === 'select' && str_ends_with($field['name'], '_id') => self::int("$label (id)"),
                $field['type'] === 'select' => [
                    'type' => 'string',
                    'enum' => array_map('strval', array_keys($field['options'])),
                    'description' => $label . ' (' . implode(', ', array_map(static fn ($k, $v) => "$k = $v", array_keys($field['options']), $field['options'])) . ').',
                ],
                $field['type'] === 'int' => self::int($label),
                $field['type'] === 'money' => self::money($label),
                $field['type'] === 'date' => self::date($label),
                $field['type'] === 'checkbox' => self::bool($label),
                $field['type'] === 'email' => ['type' => 'string', 'format' => 'email', 'description' => $label],
                $field['type'] === 'url' => ['type' => 'string', 'format' => 'uri', 'description' => $label . ' (http:// ou https://)'],
                default => self::str($label, $max ?? ($field['type'] === 'textarea' ? 5000 : 255)),
            };
            if (!empty($field['required'])) {
                $required[] = $field['name'];
            }
        }
        return [$properties, $required];
    }

    /**
     * Form body for an update: current values, overridden by the arguments the assistant sent,
     * so fields left out keep their value.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function mergeForm(string $class, array $row, array $args): array
    {
        $body = [];
        foreach ($this->crud($class)->fieldDefinitions() as $field) {
            $name = $field['name'];
            $body[$name] = array_key_exists($name, $args) ? $args[$name] : ($row[$name] ?? null);
            if ($field['type'] === 'checkbox' && !array_key_exists($name, $args)) {
                $body[$name] = !empty($row[$name]);
            }
        }
        return $body;
    }

    // ---------------------------------------------------------------- bridge

    /**
     * Runs a web route as the current user and turns the outcome into a tool result.
     *
     * @param array<string, mixed> $body
     * @param string|null $table table whose new id should be reported
     * @return array<string, mixed>
     */
    public function bridge(string $method, string $path, array $body = [], ?string $table = null): array
    {
        $route = $this->app->router->match($method, $path);
        if ($route === null) {
            throw new ToolError('Ação não encontrada.');
        }
        $_SESSION['_flash_next'] = [];
        $this->db->forgetInsertedIds();
        $request = new Request($method, $path, [], self::stringify($body), [], ['REQUEST_METHOD' => $method]);

        try {
            $response = $this->app->invoke($route, $request);
        } catch (ValidationException $e) {
            $details = array_values(array_unique(array_filter($e->errors)));
            $message = $details ? implode(' ', $details) : $e->getMessage();
            throw new ToolError($message, $e->errors);
        } catch (HttpException $e) {
            throw new ToolError(match ($e->status) {
                403 => 'Sem permissão: ' . $e->getMessage(),
                404 => 'Registro não encontrado (ou o módulo está desligado).',
                default => $e->getMessage(),
            });
        }

        $flash = $_SESSION['_flash_next']['message'] ?? null;
        $_SESSION['_flash_next'] = [];
        if (is_array($flash) && ($flash['type'] ?? '') === 'danger') {
            throw new ToolError((string) $flash['text']);
        }

        $result = ['ok' => true, 'message' => is_array($flash) ? (string) $flash['text'] : 'Feito.'];
        if ($table !== null && ($id = $this->db->lastInsertedId($table)) !== null) {
            $result['id'] = $id;
        }
        $location = $response->headers['Location'] ?? null;
        if (is_string($location) && str_starts_with($location, '/')) {
            $result['url'] = $this->app->url($location);
        }
        return $result;
    }

    /**
     * Form posts carry strings only; convert JSON values the same way a browser would send them.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function stringify(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[$key] = match (true) {
                is_array($value) => self::stringify($value),
                is_bool($value) => $value ? '1' : '0',
                $value === null => '',
                is_float($value) => rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.'),
                is_scalar($value) => (string) $value,
                default => '',
            };
        }
        return $out;
    }

    // ---------------------------------------------------------------- reads

    /**
     * Paginated query for list tools.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function page(string $sql, array $params, string $orderBy, array $args): array
    {
        $limit = min(50, max(1, (int) ($args['limit'] ?? 20)));
        $page = $this->db->paginate($sql, $params, $orderBy, max(1, (int) ($args['page'] ?? 1)), $limit);
        return [
            'total' => $page['total'],
            'page' => $page['page'],
            'pages' => $page['pages'],
            'items' => $page['rows'],
        ];
    }

    /**
     * Adds "(col1 LIKE ? OR col2 LIKE ?)" for a free-text search.
     *
     * @param list<string> $where
     * @param list<mixed> $params
     * @param list<string> $columns
     */
    public function search(array &$where, array &$params, mixed $q, array $columns): void
    {
        if (!is_string($q) || trim($q) === '') {
            return;
        }
        $parts = [];
        foreach ($columns as $column) {
            $parts[] = $this->db->like($column);
            $params[] = '%' . mb_strtolower(trim($q)) . '%';
        }
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Adds "col = ?" when the argument is set (and valid for an enum group, when given).
     *
     * @param list<string> $where
     * @param list<mixed> $params
     */
    public function filter(array &$where, array &$params, array $args, string $key, string $column, ?string $group = null): void
    {
        $value = $args[$key] ?? null;
        if ($value === null || $value === '') {
            return;
        }
        if ($group !== null && !array_key_exists((string) $value, Labels::GROUPS[$group])) {
            throw new ToolError("Valor inválido em $key.");
        }
        $where[] = "$column = ?";
        $params[] = is_int($value) ? $value : (string) $value;
    }

    public static function where(array $where): string
    {
        return $where ? ' WHERE ' . implode(' AND ', $where) : '';
    }

    /** @return array<string, mixed> */
    public function findOr404(string $sql, array $params): array
    {
        return $this->db->one($sql, $params) ?? throw new ToolError('Registro não encontrado.');
    }

    public static function validDate(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }

    public static function id(array $args, string $key = 'id'): int
    {
        $value = $args[$key] ?? null;
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new ToolError("Informe $key (número inteiro).");
        }
        return (int) $value;
    }
}
