<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Platform\Domain\IfMatchRequired;
use App\Modules\Tasks\Application\Actions\ManageForms;
use App\Modules\Tasks\Application\Queries\FormEditor;
use App\Modules\Tasks\Http\Requests\FormSettingsRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M6.6 E3 (Figma 145:23561): a project's public forms, for who may manage them. Thin — the rules
 * live in ManageForms. The form is looked up (404 / 403) before the body is validated.
 */
final class FormController
{
    private const NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function index(string $slug, string $project, WorkspaceContext $context, FormEditor $forms): JsonResponse
    {
        return new JsonResponse($forms->list($context, $project), 200, self::NO_STORE);
    }

    public function store(Request $request, string $slug, string $project, WorkspaceContext $context, FormEditor $forms, ManageForms $manage): JsonResponse
    {
        $forms->list($context, $project); // 404 / 403 before the body
        $input = $request->validate(FormSettingsRequest::create());

        return new JsonResponse(['data' => $manage->create($context, $project, trim((string) $input['name']), app()->getLocale())], 201, self::NO_STORE);
    }

    public function show(string $slug, string $form, WorkspaceContext $context, FormEditor $forms): JsonResponse
    {
        $data = $forms->one($context, $form);

        return new JsonResponse(['data' => $data], 200, [...self::NO_STORE, 'ETag' => '"'.$data['version'].'"']);
    }

    public function update(Request $request, string $slug, string $form, WorkspaceContext $context, FormEditor $forms, ManageForms $manage): JsonResponse
    {
        $forms->one($context, $form);
        $version = IfMatchRequired::versionFrom($request->header('If-Match'));
        $input = $request->validate(FormSettingsRequest::update());
        if (array_key_exists('questions', $input)) {
            $input['questions'] = $request->input('questions'); // checked question by question in FormQuestions
        }
        if (array_key_exists('intro', $input)) {
            $input['intro'] = is_string($input['intro']) && trim($input['intro']) !== '' ? trim($input['intro']) : null;
        }
        if (array_key_exists('name', $input)) {
            $input['name'] = trim((string) $input['name']);
        }
        $data = $manage->update($context, $form, $version, $input);

        return new JsonResponse(['data' => $data], 200, [...self::NO_STORE, 'ETag' => '"'.$data['version'].'"']);
    }

    public function duplicate(Request $request, string $slug, string $form, WorkspaceContext $context, FormEditor $forms, ManageForms $manage): JsonResponse
    {
        $forms->one($context, $form); // 404 / 403 before the body
        $input = $request->validate(FormSettingsRequest::create());

        return new JsonResponse(['data' => $manage->duplicate($context, $form, trim((string) $input['name']))], 201, self::NO_STORE);
    }

    public function regenerate(string $slug, string $form, WorkspaceContext $context, ManageForms $manage): JsonResponse
    {
        return new JsonResponse(['data' => $manage->regenerate($context, $form)], 200, self::NO_STORE);
    }

    public function destroy(string $slug, string $form, WorkspaceContext $context, ManageForms $manage): JsonResponse
    {
        $undo = $manage->delete($context, $form);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}
