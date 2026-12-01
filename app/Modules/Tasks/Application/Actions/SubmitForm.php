<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Fields\Domain\Contracts\FieldImports;
use App\Modules\Files\Domain\Contracts\FormUploads;
use App\Modules\Localization\Domain\SupportedLocale;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Tasks\Application\Jobs\SendFormReceipt;
use App\Modules\Tasks\Application\Queries\PublicForm;
use App\Modules\Tasks\Domain\Events\FormSubmitted;
use App\Modules\Tasks\Domain\FormQuestions;
use App\Modules\Tasks\Domain\FormRefused;
use App\Modules\Tasks\Domain\TaskRules;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M6.6 E3 (dev notes 2–3, Figma 145:24047): a response to a public form becomes a task in the
 * chosen section. The submitter gets no access to anything: the task is created by the form's own
 * system actor ("form:{id}") in the form's workspace scope; their name and e-mail are kept on the
 * response row (shown with the task), never as a member.
 *
 * Guards, in this order: the per-address limit (counted before the token is even looked up, so
 * probing links costs the same as sending), the token (one 404 for unknown / rotated / deleted),
 * paused, the per-form limit, the answers (422 keyed by question), then the honeypot and the
 * too-fast check (a bot is answered as if accepted, nothing is stored). A repeated submit of the
 * same page (its client key) returns the first reference. Files go to presigned URLs; the page
 * completes each with a one-time upload ticket, and ventSec scans them before anyone can open one.
 */
final class SubmitForm
{
    public const HONEYPOT = 'website';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly PublicForm $forms,
        private readonly CreateTask $tasks,
        private readonly FieldImports $fields,
        private readonly FormUploads $uploads,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * A token the page carries, to see how fast it was filled in (sealed: it cannot be forged). It is
     * bound to its form and expires (venttask.forms.stamp_max_age_hours; re-review N-2), so one page's
     * stamp cannot be reused for another form or forever.
     */
    public static function stamp(string $formId): string
    {
        return Crypt::encryptString($formId.'|'.time());
    }

    /**
     * @param  array<string, mixed>  $input  answers (key → value), files (name, mime, bytes), client_key, started, website, locale
     * @return array{reference: string, uploads: list<array{id: string, url: string, method: string, headers: array<string, string>}>, ticket: string|null}
     */
    public function submit(string $token, array $input, string $ip): array
    {
        $this->limit('form-submit:ip:'.hash('sha256', $ip), (int) config('venttask.forms.per_ip_hour'));
        $found = $this->forms->resolve($token);
        if (! $found['enabled']) {
            throw FormRefused::paused();
        }
        $this->limit('form-submit:form:'.$found['form_id'], (int) config('venttask.forms.per_form_hour'));
        $context = PublicForm::context($found['form_id'], $found['workspace_id']);

        $result = $this->scope->run($context, fn (): array => $this->accept($context, $found['form_id'], $input));
        if ($result['receipt'] !== null) {
            SendFormReceipt::dispatch(...$result['receipt']);
        }
        unset($result['receipt']);

        return $result;
    }

    /** The page's PUT is done: check and scan the file (the ticket names this response's files only). */
    public function completeUpload(string $token, string $fileId, string $ticket, string $ip): void
    {
        $this->limit('form-upload:ip:'.hash('sha256', $ip), (int) config('venttask.forms.per_ip_hour') * (int) config('venttask.forms.max_files') * 2);
        $found = $this->forms->resolve($token);
        $grant = preg_match('/^[A-Za-z0-9_-]{43}$/', $ticket) === 1 ? Cache::get('form-upload:'.hash('sha256', $ticket)) : null;
        if (! is_array($grant) || $grant['form_id'] !== $found['form_id'] || ! in_array($fileId, (array) $grant['files'], true)) {
            throw new ResourceNotFound;
        }
        $context = PublicForm::context($found['form_id'], $found['workspace_id']);
        $this->scope->run($context, fn () => $this->uploads->complete($context, (string) $grant['task_id'], $fileId));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{reference: string, uploads: list<array<string, mixed>>, ticket: string|null, receipt: array{0: string, 1: string, 2: string, 3: string, 4: string}|null}
     */
    private function accept(WorkspaceContext $context, string $formId, array $input): array
    {
        $form = $this->db->table('forms as f')->join('projects as p', 'p.id', '=', 'f.project_id')
            ->where('f.id', $formId)->whereNull('f.deleted_at')
            ->first(['f.*', 'p.archived_at as project_archived_at']);
        if ($form === null) {
            throw FormRefused::notFound();
        }
        if ($form->project_archived_at !== null) {
            throw FormRefused::paused(); // an archived project takes no new tasks
        }
        $clientKey = is_string($input['client_key'] ?? null) && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $input['client_key']) === 1 ? $input['client_key'] : null;
        if ($clientKey === null) {
            throw ValidationException::withMessages(['client_key' => ['form_page_expired']]);
        }
        // One response per page: the same client key sent twice (a double click, a retry) waits here.
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:form:'.$formId.':'.$clientKey]);
        $done = $this->db->table('form_submissions')->where('form_id', $formId)->where('client_key', $clientKey)->value('reference');
        if (is_string($done)) {
            return ['reference' => $done, 'uploads' => [], 'ticket' => null, 'receipt' => null]; // the same page sent twice
        }

        $page = $this->forms->page(['form_id' => $formId, 'workspace_id' => (string) $context->workspaceId, 'enabled' => true]);
        $answers = $this->answers($page['questions'], is_array($input['answers'] ?? null) ? $input['answers'] : []);
        $files = $this->files((bool) $form->allow_files, $input['files'] ?? []);
        // A bot (the honeypot filled, or sent faster than a person can type) is answered as if
        // accepted — after the checks, so a person who pressed Send too early still sees what is missing.
        if ($this->looksAutomated($input, $formId)) {
            Log::info('form_honeypot', ['event' => 'form_honeypot', 'workspace_id' => (string) $context->workspaceId, 'form_id' => $formId]);

            return ['reference' => self::reference((string) Str::ulid()), 'uploads' => [], 'ticket' => null, 'receipt' => null];
        }
        $projectId = trim((string) $form->project_id);

        $assignee = $form->assignee_sub;
        try {
            $this->tasks->checkAssignee($context, $assignee, [$projectId]);
        } catch (TaskRules) {
            $assignee = null; // left the workspace or the project since: the task is unassigned
        }
        $task = $this->tasks->handle($context, [
            'project_id' => $projectId,
            'section_id' => $form->section_id === null ? null : trim((string) $form->section_id),
            'title' => $answers['title'],
            'due_on' => $answers['due'],
            'assignee_sub' => $assignee,
        ]);
        if ($answers['description'] !== []) {
            $clean = RichText::clean(['type' => 'doc', 'content' => $answers['description']], null, true, $context->workspaceId);
            $this->db->table('tasks')->where('id', $task->id)->update(['description' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'description_text' => $clean->text]);
        }
        foreach ($answers['fields'] as [$field, $value]) {
            $this->fields->value($context, $task->id, $field['id'], $field['type'], $value, array_combine(array_column($field['options'], 'id'), array_column($field['options'], 'id')) ?: []);
        }

        $id = (string) Str::ulid();
        $reference = self::reference($id);
        $this->db->table('form_submissions')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'form_id' => $formId, 'task_id' => $task->id,
            'client_key' => $clientKey, 'reference' => $reference,
            'submitter_name' => $answers['name'], 'submitter_email' => $answers['email'], 'created_at' => now(),
        ]);

        $uploads = [];
        $ticket = null;
        if ($files !== []) {
            foreach ($files as $file) {
                [$fileId, $upload] = $this->uploads->start($context, $task->id, $formId, $file);
                $uploads[] = ['id' => $fileId, 'url' => $upload->url, 'method' => 'PUT', 'headers' => $upload->headers];
            }
            $ticket = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            Cache::put('form-upload:'.hash('sha256', $ticket), ['form_id' => $formId, 'task_id' => $task->id, 'files' => array_column($uploads, 'id')], (int) config('venttask.files.presign_seconds') + 300);
        }

        // Ids only: the submitter's name and e-mail are personal data and stay out of audit and logs.
        $this->audit->record('form.submitted', $context->workspaceId, 'form', $formId, null, ['task_id' => $task->id, 'submission_id' => $id, 'files' => count($uploads)], $context->sub);
        $this->outbox->record(new FormSubmitted((string) $context->workspaceId, $projectId, $formId, $task->id, (bool) $form->notify_followers));

        $locale = (SupportedLocale::tryFrom(is_string($input['locale'] ?? null) ? $input['locale'] : '') ?? SupportedLocale::English)->value;
        $receipt = $form->send_receipt && config('venttask.forms.receipt_enabled') ? [$id, (string) $answers['email'], $locale, $answers['title'], $reference] : null;

        return ['reference' => $reference, 'uploads' => $uploads, 'ticket' => $ticket, 'receipt' => $receipt];
    }

    /**
     * Checks every answer against its question; field errors are keyed "answers.{key}".
     *
     * @param  list<array<string, mixed>>  $questions
     * @param  array<mixed>  $raw
     * @return array{title: string, email: string, name: string|null, due: string|null, description: list<array<string, mixed>>, fields: list<array{0: array<string, mixed>, 1: string|list<string>|null}>}
     */
    private function answers(array $questions, array $raw): array
    {
        $errors = [];
        $out = ['title' => '', 'email' => '', 'name' => null, 'due' => null, 'description' => [], 'fields' => []];
        $blocks = [];
        foreach ($questions as $q) {
            $key = (string) $q['key'];
            $value = $raw[$key] ?? null;
            $text = is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : '';
            $list = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
            $empty = in_array($q['kind'], ['multi_select'], true) ? $list === [] : ($q['kind'] === 'checkbox' ? ! in_array($text, ['1', 'on', 'true'], true) : $text === '');
            if ($empty) {
                if ($q['required']) {
                    $errors["answers.{$key}"] = ['form_answer_required'];
                }

                continue;
            }
            $max = match ($q['target']) {
                'title' => 200, 'name' => 120, 'email' => 254, default => 5000
            };
            if (mb_strlen($text) > $max) {
                $errors["answers.{$key}"] = ['form_answer_too_long'];

                continue;
            }
            switch ($q['target']) {
                case 'title':
                    $out['title'] = preg_replace('/\s+/u', ' ', $text) ?? $text;
                    break;
                case 'name':
                    $out['name'] = preg_replace('/\s+/u', ' ', $text) ?? $text;
                    break;
                case 'email':
                    if (filter_var($text, FILTER_VALIDATE_EMAIL) === false) {
                        $errors["answers.{$key}"] = ['form_answer_email'];
                    }
                    $out['email'] = mb_strtolower($text);
                    break;
                case 'due':
                    if (! self::isDate($text)) {
                        $errors["answers.{$key}"] = ['form_answer_date'];
                    }
                    $out['due'] = $text;
                    break;
                case 'description':
                    array_unshift($blocks, ...self::paragraphs($text));
                    break;
                case 'text':
                    if ($q['options'] !== []) {
                        // A choice among the question's own options: their names go into the description.
                        $names = array_column($q['options'], 'name', 'id');
                        $picked = $q['kind'] === 'multi_select' ? $list : [$text];
                        if (array_diff($picked, array_keys($names)) !== [] || count($picked) > FormQuestions::MAX_OPTIONS) {
                            $errors["answers.{$key}"] = ['form_answer_option'];
                            break;
                        }
                        $text = implode(', ', array_map(fn (string $id): string => (string) $names[$id], $picked));
                    }
                    $blocks[] = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => (string) $q['label'], 'marks' => [['type' => 'bold']]]]];
                    array_push($blocks, ...self::paragraphs($text));
                    break;
                case 'field':
                    $field = ['id' => (string) $q['field_id'], 'type' => (string) $q['kind'], 'options' => (array) $q['options']];
                    $ids = array_column($field['options'], 'id');
                    $ok = match ($field['type']) {
                        'number' => is_numeric(str_replace(',', '.', $text)),
                        'date' => self::isDate($text),
                        'select' => in_array($text, $ids, true),
                        'multi_select' => array_diff($list, $ids) === [] && count($list) <= 50,
                        default => true,
                    };
                    if (! $ok) {
                        $errors["answers.{$key}"] = ['form_answer_option'];
                        break;
                    }
                    $out['fields'][] = [$field, match ($field['type']) {
                        'multi_select' => $list, 'checkbox' => 'true', default => $text
                    }];
                    break;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $out['description'] = $blocks;

        return $out;
    }

    /**
     * @return list<array{name: mixed, mime: mixed, bytes: mixed}>
     */
    private function files(bool $allowed, mixed $files): array
    {
        if (! is_array($files) || $files === []) {
            return [];
        }
        if (! $allowed) {
            throw FormRefused::files('form_files_not_allowed');
        }
        if (! array_is_list($files) || count($files) > (int) config('venttask.forms.max_files')) {
            throw FormRefused::files('form_too_many_files');
        }
        $out = [];
        foreach ($files as $file) {
            if (! is_array($file) || ! is_string($file['name'] ?? null) || ! is_string($file['mime'] ?? null) || ! is_int($file['bytes'] ?? null)) {
                throw FormRefused::files('form_file_invalid');
            }
            $mime = strtolower($file['mime']);
            $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (! in_array($mime, (array) config('venttask.forms.file_types'), true) || in_array($extension, (array) config('venttask.files.blocked_extensions'), true)) {
                throw FormRefused::files('form_file_type');
            }
            if ($file['bytes'] < 1 || $file['bytes'] > (int) config('venttask.forms.file_max_mb') * 1024 * 1024) {
                throw FormRefused::files('form_file_too_large');
            }
            $out[] = ['name' => mb_substr($file['name'], 0, 255), 'mime' => $mime, 'bytes' => $file['bytes']];
        }

        return $out;
    }

    /** @param  array<string, mixed>  $input */
    private function looksAutomated(array $input, string $formId): bool
    {
        if (is_string($input[self::HONEYPOT] ?? null) && $input[self::HONEYPOT] !== '') {
            return true;
        }
        try {
            $sealed = Crypt::decryptString(is_string($input['started'] ?? null) ? $input['started'] : '');
        } catch (DecryptException) {
            $sealed = '';
        }
        $parts = explode('|', $sealed, 2);
        $age = count($parts) === 2 && hash_equals($formId, $parts[0]) && ctype_digit($parts[1]) ? time() - (int) $parts[1] : null;
        if ($age === null || $age < 0 || $age > max(1, (int) config('venttask.forms.stamp_max_age_hours', 24)) * 3600) {
            // No valid stamp (missing, forged, another form's, expired, or the old unbound format):
            // every page carries one, so it is a script's (final M6 review, S3) — except during a
            // short grace after the deploy that made it required, for pages served before it.
            return ! self::inStampGrace();
        }

        return $age < (int) config('venttask.forms.min_seconds');
    }

    /** venttask.forms.stamp_grace_until; a value that is not a date means no grace (never an error). */
    private static function inStampGrace(): bool
    {
        $grace = config('venttask.forms.stamp_grace_until');
        if (! is_string($grace) || trim($grace) === '') {
            return false;
        }
        try {
            return now()->lessThan(Carbon::parse($grace));
        } catch (Throwable) {
            Log::warning('form_stamp_grace_invalid', ['event' => 'form_stamp_grace_invalid']);

            return false;
        }
    }

    /** Counts one attempt against the limit; 429 when it is spent (local dev multiplies it, as `throttle`). */
    private function limit(string $key, int $perHour): void
    {
        $max = app()->environment('local') ? $perHour * max(1, (int) config('venttask.throttle_multiplier', 1)) : $perHour;
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw FormRefused::tooMany(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 3600);
    }

    private static function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        return (int) $m[1] >= 2000 && (int) $m[1] <= 2100;
    }

    /** @return list<array<string, mixed>> plain text as paragraphs, line breaks kept (never HTML) */
    public static function paragraphs(string $text): array
    {
        $out = [];
        foreach (preg_split("/\n{2,}/", $text) ?: [] as $chunk) {
            $lines = explode("\n", trim($chunk));
            $content = [];
            foreach ($lines as $i => $line) {
                if ($i > 0) {
                    $content[] = ['type' => 'hardBreak'];
                }
                if ($line !== '') {
                    $content[] = ['type' => 'text', 'text' => $line];
                }
            }
            if ($content !== []) {
                $out[] = ['type' => 'paragraph', 'content' => $content];
            }
        }

        return $out;
    }

    /** A short reference for the submitter ("F-" and the id's last eight characters). */
    public static function reference(string $id): string
    {
        return 'F-'.substr($id, -8);
    }
}
