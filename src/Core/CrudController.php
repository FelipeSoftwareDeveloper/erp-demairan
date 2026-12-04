<?php

declare(strict_types=1);

namespace App\Core;

use PDOException;

/**
 * Generic list / create / edit / delete screens driven by field definitions.
 * Subclasses describe the table; workflow screens (proposals, invoices…) use their own controllers.
 *
 * Field definition keys: name, label, type (text|email|url|tel|int|money|date|select|textarea|checkbox),
 * required, rules (extra Validator rules), options (array or callable returning value => label),
 * span (full|half, default half), help, placeholder, default.
 *
 * Column definition: name => [label, format] where format is text|money|date|link|badge:<group>|bool.
 */
abstract class CrudController extends Controller
{
    abstract protected function table(): string;

    abstract protected function basePath(): string;

    /** @return array{0: string, 1: string} plural and singular titles */
    abstract protected function titles(): array;

    /** @return list<array<string, mixed>> */
    abstract protected function fields(): array;

    /** @return array<string, array{0: string, 1?: string}> */
    abstract protected function columns(): array;

    /** Base SELECT used by the list (no WHERE / ORDER BY). Main table alias must be "t". */
    protected function listSql(): string
    {
        return "SELECT t.* FROM {$this->table()} t";
    }

    /** @return list<string> */
    protected function searchColumns(): array
    {
        return ['t.name'];
    }

    /** @return array<string, array{label: string, column: string, options: array<string, string>}> */
    protected function filters(): array
    {
        return [];
    }

    protected function orderBy(): string
    {
        return 't.id DESC';
    }

    /** Ability needed to create, edit and delete (null = any signed-in user). */
    protected function writeAbility(): ?string
    {
        return null;
    }

    /** Link for a row's main column. Defaults to the edit screen. */
    protected function rowUrl(array $row): string
    {
        return $this->basePath() . '/' . $row['id'] . '/edit';
    }

    protected function description(): string
    {
        return '';
    }

    /**
     * Hook to adjust data before insert/update.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    protected function beforeSave(array $data, ?array $existing, Request $request): array
    {
        return $data;
    }

    /** Return an error message to block deletion. */
    protected function deleteBlocker(array $row): ?string
    {
        return null;
    }

    public function index(Request $request): Response
    {
        $where = [];
        $params = [];

        $search = $request->str('q');
        if ($search !== '' && $this->searchColumns()) {
            $parts = [];
            foreach ($this->searchColumns() as $column) {
                $parts[] = $this->db->like($column);
                $params[] = '%' . mb_strtolower($search) . '%';
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }

        $activeFilters = [];
        foreach ($this->filters() as $key => $filter) {
            $value = $request->str($key);
            if ($value !== '' && array_key_exists($value, $filter['options'])) {
                $where[] = "{$filter['column']} = ?";
                $params[] = $value;
                $activeFilters[$key] = $value;
            }
        }

        $sql = $this->listSql() . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $page = $this->db->paginate($sql, $params, $this->orderBy(), max(1, $request->int('page', 1)));

        [$plural, $singular] = $this->titles();
        return $this->view('crud/index', [
            'title' => $plural,
            'singular' => $singular,
            'description' => $this->description(),
            'basePath' => $this->basePath(),
            'columns' => $this->columns(),
            'filters' => $this->filters(),
            'activeFilters' => $activeFilters,
            'search' => $search,
            'page' => $page,
            'canWrite' => $this->writeAbility() === null || $this->auth->can($this->writeAbility()),
            'rowUrl' => fn (array $row) => $this->rowUrl($row),
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeWrite();
        $defaults = [];
        foreach ($this->fields() as $field) {
            $defaults[$field['name']] = $request->query[$field['name']] ?? ($field['default'] ?? null);
        }
        return $this->form($defaults, null);
    }

    public function store(Request $request): Response
    {
        $this->authorizeWrite();
        $data = $this->validated($request, $this->basePath() . '/create');
        $data = $this->beforeSave($data, null, $request);
        $data['created_at'] = $data['updated_at'] = $this->now();
        $id = $this->db->insert($this->table(), $data);
        return $this->redirect($this->afterSaveUrl($id), $this->titles()[1] . ' salvo.');
    }

    public function edit(Request $request, int $id): Response
    {
        $this->authorizeWrite();
        $row = $this->findOrFail($this->table(), $id);
        return $this->form($row, $row);
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorizeWrite();
        $row = $this->findOrFail($this->table(), $id);
        $data = $this->validated($request, $this->basePath() . "/$id/edit");
        $data = $this->beforeSave($data, $row, $request);
        $data['updated_at'] = $this->now();
        $this->db->update($this->table(), $data, 'id = ?', [$id]);
        return $this->redirect($this->afterSaveUrl($id), 'Alterações salvas.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $this->authorizeWrite();
        $row = $this->findOrFail($this->table(), $id);
        if ($blocker = $this->deleteBlocker($row)) {
            return $this->redirect($this->basePath(), $blocker, 'danger');
        }
        try {
            $this->db->delete($this->table(), 'id = ?', [$id]);
        } catch (PDOException) {
            return $this->redirect(
                $this->basePath() . "/$id/edit",
                'Não dá para excluir: há outros registros ligados a este. Arquive ou desative em vez de excluir.',
                'danger'
            );
        }
        return $this->redirect($this->basePath(), $this->titles()[1] . ' excluído.');
    }

    protected function afterSaveUrl(int $id): string
    {
        return $this->basePath();
    }

    /** @param array<string, mixed> $values */
    protected function form(array $values, ?array $row): Response
    {
        [$plural, $singular] = $this->titles();
        return $this->view('crud/form', [
            'title' => $row ? "Editar " . mb_strtolower($singular) : "Novo " . mb_strtolower($singular),
            'plural' => $plural,
            'basePath' => $this->basePath(),
            'fields' => $this->resolvedFields(),
            'values' => $values,
            'row' => $row,
        ]);
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, string $backTo): array
    {
        $rules = [];
        $labels = [];
        foreach ($this->resolvedFields() as $field) {
            $parts = [];
            if (!empty($field['required'])) {
                $parts[] = 'required';
            }
            $parts[] = match ($field['type']) {
                'email' => 'email|max:190',
                'url' => 'url|max:255',
                'int' => 'int',
                'money' => 'money|min:0',
                'date' => 'date',
                'checkbox' => 'bool',
                'select' => 'in:' . implode(',', array_keys($field['options'])),
                'textarea' => 'max:5000',
                default => 'max:255',
            };
            if (!empty($field['rules'])) {
                $parts[] = $field['rules'];
            }
            $rules[$field['name']] = implode('|', $parts);
            $labels[$field['name']] = $field['label'];
        }
        return $this->validate($request, $rules, $labels, $backTo);
    }

    /** Field definitions (options resolved), also used to describe MCP tools. */
    public function fieldDefinitions(): array
    {
        return $this->resolvedFields();
    }

    public function writeAbilityName(): ?string
    {
        return $this->writeAbility();
    }

    /** @return list<array<string, mixed>> fields with callable options resolved */
    protected function resolvedFields(): array
    {
        return array_map(static function (array $field): array {
            $field['type'] ??= 'text';
            if (isset($field['options']) && is_callable($field['options'])) {
                $field['options'] = ($field['options'])();
            }
            $field['options'] ??= [];
            return $field;
        }, $this->fields());
    }

    private function authorizeWrite(): void
    {
        if ($this->writeAbility() !== null) {
            $this->authorize($this->writeAbility());
        }
    }

    /** Registers the standard CRUD routes for a controller. */
    public static function routes(Router $router, string $path, string $class, bool $show = false): void
    {
        $router->get($path, [$class, 'index']);
        $router->get("$path/create", [$class, 'create']);
        $router->post($path, [$class, 'store']);
        if ($show) {
            $router->get("$path/{id}", [$class, 'show']);
        }
        $router->get("$path/{id}/edit", [$class, 'edit']);
        $router->post("$path/{id}", [$class, 'update']);
        $router->post("$path/{id}/delete", [$class, 'destroy']);
    }
}
