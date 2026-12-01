<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Http\Controllers;

use App\Modules\Collaboration\Application\Actions\ProofPins;
use App\Modules\Collaboration\Application\Queries\FilePins;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * M6.6 E4 (Figma 145:24140): proofing pins on an image and their threads. Thin — the rules live in
 * ProofPins. The file (or pin) is looked up before the body is validated: an unseen one is 404.
 */
final class PinController
{
    public function index(string $slug, string $file, WorkspaceContext $context, FilePins $pins): JsonResponse
    {
        return new JsonResponse($pins->handle($context, $file), 200, ['Cache-Control' => 'no-store, private']);
    }

    public function store(Request $request, string $slug, string $file, WorkspaceContext $context, FilePins $pins, ProofPins $proof): JsonResponse
    {
        $pins->handle($context, $file);
        $input = $request->validate(['x' => ['required', 'numeric', 'between:0,1'], 'y' => ['required', 'numeric', 'between:0,1'], 'body' => ['required', 'array'], 'kind' => ['sometimes', 'string', Rule::in(ProofPins::KINDS)]]);
        try {
            $made = $proof->pin($context, $file, (float) $input['x'], (float) $input['y'], (array) $request->input('body'), (string) ($input['kind'] ?? 'note'));
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }

        return new JsonResponse(['data' => $made], 201);
    }

    public function reply(Request $request, string $slug, string $pin, WorkspaceContext $context, ProofPins $proof): JsonResponse
    {
        // The pin is found (404) before the body is judged (RichText → 422).
        $body = $request->input('body');
        try {
            $id = $proof->reply($context, $pin, is_array($body) ? $body : []);
        } catch (InvalidRichText $e) {
            throw $e->toValidation('body');
        }

        return new JsonResponse(['data' => ['id' => $id]], 201);
    }

    public function resolve(Request $request, string $slug, string $pin, WorkspaceContext $context, ProofPins $proof): JsonResponse
    {
        $proof->resolve($context, $pin, $request->isMethod('PUT'));

        return new JsonResponse(['data' => ['id' => $pin, 'resolved' => $request->isMethod('PUT')]]);
    }

    /** H66 (1): note / changes needed / question. The pin is found (404) and the right checked (403) before the body (422). */
    public function kind(Request $request, string $slug, string $pin, WorkspaceContext $context, ProofPins $proof): JsonResponse
    {
        $proof->mayMark($context, $pin);
        $input = $request->validate(['kind' => ['required', 'string', Rule::in(ProofPins::KINDS)]]);
        $proof->mark($context, $pin, (string) $input['kind']);

        return new JsonResponse(['data' => ['id' => $pin, 'kind' => $input['kind']]]);
    }

    public function subtask(string $slug, string $pin, WorkspaceContext $context, ProofPins $proof): JsonResponse
    {
        return new JsonResponse(['data' => $proof->subtask($context, $pin)], 201);
    }

    public function destroy(string $slug, string $pin, WorkspaceContext $context, ProofPins $proof): JsonResponse
    {
        $undo = $proof->delete($context, $pin);

        return new JsonResponse(['undo_token' => $undo->token, 'undo_expires_at' => $undo->expiresAt->format(DATE_ATOM)]);
    }
}
