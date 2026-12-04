<?php

declare(strict_types=1);

namespace App\Core;

abstract class Controller
{
    protected Database $db;
    protected Auth $auth;

    public function __construct(protected App $app)
    {
        $this->db = $app->db;
        $this->auth = $app->auth;
    }

    /** @param array<string, mixed> $data */
    protected function view(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html($this->app->view->render($template, $data), $status);
    }

    protected function redirect(string $to, ?string $message = null, string $type = 'success'): Response
    {
        if ($message !== null) {
            Session::flash('message', ['type' => $type, 'text' => $message]);
        }
        return Response::redirect($to);
    }

    /**
     * Validates the request or throws ValidationException (handled in App, which redirects back with errors).
     *
     * @param array<string, string> $rules
     * @param array<string, string> $labels
     * @return array<string, mixed>
     */
    protected function validate(Request $request, array $rules, array $labels, string $backTo): array
    {
        $validator = new Validator($request->body, $rules, $labels);
        if (!$validator->passes()) {
            throw new ValidationException($validator->errors, $backTo);
        }
        return $validator->data;
    }

    /** @param array<string, string> $errors */
    protected function fail(array $errors, string $backTo, string $message = 'Revise os campos destacados.'): never
    {
        throw new ValidationException($errors, $backTo, $message);
    }

    protected function authorize(string $ability): void
    {
        if (!$this->auth->can($ability)) {
            throw new HttpException(403);
        }
    }

    /** @return array<string, mixed> */
    protected function findOrFail(string $table, int $id): array
    {
        return $this->db->find($table, $id) ?? throw new HttpException(404);
    }

    protected function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** Projects as id => "CODE · Name" for selects (built in PHP: string concatenation differs between databases). */
    protected function projectOptions(bool $openOnly = true): array
    {
        $rows = $this->db->all('SELECT id, code, name FROM projects' . ($openOnly ? " WHERE status <> 'done'" : '') . ' ORDER BY code');
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = $row['code'] . ' · ' . $row['name'];
        }
        return $out;
    }
}
