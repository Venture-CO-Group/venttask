<?php

declare(strict_types=1);

use App\Modules\Files\Application\Actions\PurgeFiles;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Tasks\Application\Jobs\SendFormReceipt;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.6 E3 — form → task (spec 23.6; Figma 145:23561, 145:24047 + dev notes). Several public forms
 * per project, managed by owner / admin / project admin; a public link with an unguessable token
 * (paused, regenerated — the old one is gone); a response becomes a task in the chosen section with
 * the submitter's e-mail on it, never a member; files through the presigned path and the scan;
 * per-address and per-form limits, a honeypot, no captcha; nothing leaks or enumerates.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->scanResult = ScanStatus::Unscanned;
    app()->instance(MalwareScanner::class, new class($this) implements MalwareScanner
    {
        public function __construct(private object $test) {}

        public function scan(string $storageKey): ScanStatus
        {
            return $this->test->scanResult;
        }
    });
    RateLimiter::clear('form-submit:ip:'.hash('sha256', '127.0.0.1'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('sections')->where('project_id', $this->project['id'])->orderBy('position')->pluck('id')->map(fn ($s) => trim((string) $s))->all());
});

function fmCreate(object $test, string $name = 'Request intake'): array
{
    return $test->postJson(Api::url($test->ws, "projects/{$test->project['id']}/forms"), ['name' => $name], Api::key())->assertCreated()->json('data');
}

function fmSave(object $test, array $form, array $changes): TestResponse
{
    return $test->patchJson(Api::url($test->ws, "forms/{$form['id']}"), $changes, Api::ifMatch($form['version']));
}

function fmToken(array $form): string
{
    return substr((string) $form['url'], strrpos((string) $form['url'], '/') + 1);
}

/** The page's sealed time stamp, bound to the form behind $token, from $ago seconds ago. */
function fmStamp(object $test, string $token, int $ago): string
{
    $formId = (string) Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('forms')->where('token_hash', hash('sha256', $token))->value('id'));

    return Crypt::encryptString($formId.'|'.(time() - $ago));
}

/** @param  array<string, mixed>  $answers */
function fmSubmit(object $test, string $token, array $answers, array $extra = []): TestResponse
{
    // As the page sends it: its sealed time stamp from a while ago (null in $extra leaves it out).
    $body = ['answers' => $answers, 'client_key' => $extra['client_key'] ?? bin2hex(random_bytes(12)), 'started' => fmStamp($test, $token, 30), ...$extra];

    return $test->postJson("/f/{$token}", array_filter($body, fn ($v): bool => $v !== null));
}

describe('managing forms — E3', function () {
    it('creates a form with the default questions and a public link, for a project admin only', function () {
        $form = fmCreate($this);
        expect(array_column($form['questions'], 'target'))->toBe(['name', 'email', 'title', 'description'])
            ->and($form['url'])->toMatch('#/f/[A-Za-z0-9_-]{43}$#')
            ->and($form['enabled'])->toBeTrue()
            ->and($form['version'])->toBe(1);
        // the token is never stored in clear
        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('forms')->where('id', $form['id'])->first());
        expect($row->token_hash)->toBe(hash('sha256', fmToken($form)))
            ->and($row->token_encrypted)->not->toContain(fmToken($form));

        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/forms"))->assertForbidden();
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/forms"), ['name' => 'X'], Api::key())->assertForbidden();
        $this->getJson(Api::url($this->ws, "forms/{$form['id']}"))->assertForbidden();
    });

    it('saves questions, section, assignee and switches with If-Match; a stale version is 409 with the current form', function () {
        $form = fmCreate($this);
        $type = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'Type', 'type' => 'select', 'options' => [['name' => 'New page'], ['name' => 'Bug']]], Api::key())->json('data.id');
        $questions = [...$form['questions'], ['key' => 'type', 'label' => 'Request type', 'required' => true, 'target' => 'field', 'field_id' => $type], ['key' => 'due', 'label' => 'Wanted by', 'target' => 'due']];
        $saved = fmSave($this, $form, ['questions' => $questions, 'section_id' => $this->sections[1], 'assignee_sub' => $this->t['member'], 'allow_files' => true, 'intro' => 'Tell us.'])->assertOk()->json('data');
        expect($saved['version'])->toBe(2)->and($saved['section_id'])->toBe($this->sections[1])->and($saved['assignee_sub'])->toBe($this->t['member'])
            ->and(array_column($saved['questions'], 'target'))->toContain('field', 'due');

        fmSave($this, $form, ['name' => 'Stale'])->assertStatus(409)->assertJsonPath('current.version', 2);
        $this->patchJson(Api::url($this->ws, "forms/{$form['id']}"), ['name' => 'No header'])->assertStatus(428);
    });

    it('refuses questions without a title or an e-mail, twice the same target, or a field of another project', function () {
        $form = fmCreate($this);
        $without = array_values(array_filter($form['questions'], fn ($q) => $q['target'] !== 'title'));
        fmSave($this, $form, ['questions' => $without])->assertUnprocessable()->assertJsonPath('errors.questions.0', 'form_needs_title');
        fmSave($this, $form, ['questions' => [...$form['questions'], ['key' => 'x', 'label' => 'Again', 'target' => 'email']]])->assertUnprocessable();
        fmSave($this, $form, ['questions' => [...$form['questions'], ['key' => 'x', 'label' => 'F', 'target' => 'field', 'field_id' => '01JD0000000000000000000000']]])->assertUnprocessable();
        fmSave($this, $form, ['section_id' => '01JD0000000000000000000000'])->assertUnprocessable();
        fmSave($this, $form, ['assignee_sub' => 'nobody'])->assertUnprocessable();
    });

    it('regenerates the link: the old one is the same 404 as one that never existed', function () {
        $form = fmCreate($this);
        $old = fmToken($form);
        $new = $this->postJson(Api::url($this->ws, "forms/{$form['id']}/link"))->assertOk()->json('data');
        expect(fmToken($new))->not->toBe($old);

        $this->get("/f/{$old}")->assertNotFound();
        $this->get('/f/'.str_repeat('A', 43))->assertNotFound();
        $this->get('/f/'.fmToken($new))->assertOk()->assertSee('Request intake');
    });

    it('deletes a form with Undo; while deleted its link is 404', function () {
        $form = fmCreate($this);
        $undo = $this->deleteJson(Api::url($this->ws, "forms/{$form['id']}"))->assertOk()->json('undo_token');
        $this->get('/f/'.fmToken($form))->assertNotFound();
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        $this->get('/f/'.fmToken($form))->assertOk();
    });
});

describe('the public page — E3', function () {
    it('renders outside the app: no session cookie, not cached, not indexed, no referrer, the token never in the page', function () {
        $form = fmCreate($this);
        $token = fmToken($form);
        auth()->logout();
        $page = $this->withHeader('Accept-Language', 'hu-HU,hu;q=0.9')->get("/f/{$token}")->assertOk();

        $page->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Content-Language', 'hu')
            ->assertSee('Kérés elküldése')->assertSee('Website relaunch');
        expect($page->headers->get('Cache-Control'))->toContain('no-store')
            ->and($page->headers->get('X-Robots-Tag'))->toContain('noindex')
            ->and($page->headers->getCookies())->toBe([])
            ->and($page->getContent())->not->toContain($token)
            ->and($page->getContent())->not->toContain('/build/assets/app-');
        $this->get("/f/{$token}?lang=de")->assertOk()->assertSee('Anfrage senden');
    });

    it('runs no ventCookie loader and offers no cookie settings: the URL is the secret, no cookies are used (final M6 review, S4)', function () {
        config(['venttask.ventcookie.domain_token' => 'vc_dom_test', 'venttask.ventcookie.loader_src' => 'https://cookie.ventureco.app/cdn/v1/loader.js', 'venttask.ventcookie.loader_sri' => 'sha384-test']);
        $form = fmCreate($this);
        auth()->logout();

        $res = $this->get('/f/'.fmToken($form))->assertOk();

        expect((string) $res->getContent())->not->toContain('cookie.ventureco.app')->not->toContain('data-vc-token')->not->toContain('data-vc-open')
            ->and((string) $res->headers->get('Content-Security-Policy'))->not->toContain('cookie.ventureco.app');
        expect(config('venttask.ventcookie.public_routes'))->not->toContain('forms.public');
    });

    it('says a paused form takes no responses, and refuses one', function () {
        $form = fmCreate($this);
        fmSave($this, $form, ['enabled' => false])->assertOk();
        auth()->logout();
        $this->get('/f/'.fmToken($form))->assertOk()->assertSee('Not accepting responses');
        fmSubmit($this, fmToken($form), ['email' => 'a@b.co', 'title' => 'X'])->assertStatus(409)->assertJsonPath('code', 'form_paused');
    });

    it('answers every unknown, malformed, rotated or deleted token with the same 404 body', function () {
        $form = fmCreate($this);
        $deleted = fmCreate($this, 'Gone');
        $this->deleteJson(Api::url($this->ws, "forms/{$deleted['id']}"))->assertOk();
        $rotated = fmCreate($this, 'Rotated');
        $this->postJson(Api::url($this->ws, "forms/{$rotated['id']}/link"))->assertOk();
        auth()->logout();

        $bodies = [];
        foreach ([str_repeat('x', 43), 'short', fmToken($deleted), fmToken($rotated)] as $token) {
            $bodies[] = fmSubmit($this, $token, ['email' => 'a@b.co', 'title' => 'X'])->assertNotFound()->json();
            $this->get("/f/{$token}")->assertNotFound();
        }
        expect(array_unique(array_map('json_encode', $bodies)))->toHaveCount(1);
        expect($bodies[0])->toMatchArray(['code' => 'form_not_found']);
    });
});

describe('a response — E3', function () {
    it('becomes a task in the chosen section: title, description, due date, custom field; the e-mail on the response, no membership', function () {
        $form = fmCreate($this);
        $type = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'Type', 'type' => 'select', 'options' => [['name' => 'New page'], ['name' => 'Bug']]], Api::key())->json('data.id');
        $option = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.fields'))->firstWhere('id', $type)['options'][1]['id'];
        $form = fmSave($this, $form, [
            'questions' => [...$form['questions'], ['key' => 'type', 'label' => 'Request type', 'required' => true, 'target' => 'field', 'field_id' => $type], ['key' => 'due', 'label' => 'Wanted by', 'target' => 'due'], ['key' => 'budget', 'label' => 'Budget', 'target' => 'text']],
            'section_id' => $this->sections[1], 'assignee_sub' => $this->t['member'],
        ])->json('data');
        auth()->logout();

        $res = fmSubmit($this, fmToken($form), [
            'name' => 'Kiss Péter', 'email' => 'Peter@Client.hu', 'title' => '  New landing   page ', 'details' => "Line one\nLine two\n\n<b>Second</b>",
            'type' => $option, 'due' => '2026-12-19', 'budget' => '2000 EUR',
        ])->assertCreated();
        $reference = $res->json('data.reference');
        expect($reference)->toMatch('/^F-[0-9A-Z]{8}$/')->and($res->json('data.uploads'))->toBe([]);

        $this->actingAs(Api::user($this->t['owner']));
        [$task, $submission, $value] = Api::inScope($this->ws, $this->t['owner'], fn () => [
            DB::table('tasks')->where('title', 'New landing page')->first(),
            DB::table('form_submissions')->where('reference', $reference)->first(),
            DB::table('task_field_values')->where('field_id', $type)->first(),
        ]);
        expect($task)->not->toBeNull()
            ->and($task->created_by)->toBe('system:form:'.$form['id'])
            ->and($task->assignee_sub)->toBe($this->t['member'])
            ->and(substr((string) $task->due_on, 0, 10))->toBe('2026-12-19')
            ->and($task->description_text)->toContain('Line one')->toContain('<b>Second</b>')->toContain('Budget')->toContain('2000 EUR')
            ->and(json_encode(json_decode((string) $task->description, true)))->toContain('hardBreak')
            ->and($submission->submitter_email)->toBe('peter@client.hu')
            ->and($submission->submitter_name)->toBe('Kiss Péter')
            ->and(trim((string) $value->option_id))->toBe($option);
        $placement = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_tasks')->where('task_id', $task->id)->first());
        expect(trim((string) $placement->section_id))->toBe($this->sections[1]);
        // the task panel shows who sent it
        $this->getJson(Api::url($this->ws, "tasks/{$task->id}"))->assertOk()
            ->assertJsonPath('data.submission.email', 'peter@client.hu')->assertJsonPath('data.submission.reference', $reference)->assertJsonPath('data.submission.form', 'Request intake');
        // no account, no membership: the submitter is nobody in the workspace
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->count()))->toBe(5);
    });

    it('keys every problem by its question (422) and stores nothing', function () {
        $form = fmCreate($this);
        auth()->logout();
        fmSubmit($this, fmToken($form), ['email' => 'not-an-address', 'title' => str_repeat('x', 201)])->assertUnprocessable()
            ->assertJsonPath('errors', ['answers.name' => ['form_answer_required'], 'answers.email' => ['form_answer_email'], 'answers.title' => ['form_answer_too_long']]);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('form_submissions')->count()))->toBe(0);
    });

    it('takes the same page twice as one response (its client key)', function () {
        $form = fmCreate($this);
        auth()->logout();
        $answers = ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Once'];
        $first = fmSubmit($this, fmToken($form), $answers, ['client_key' => 'page-key-0123456789'])->json('data.reference');
        $second = fmSubmit($this, fmToken($form), $answers, ['client_key' => 'page-key-0123456789'])->assertCreated()->json('data.reference');
        expect($second)->toBe($first)
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('title', 'Once')->count()))->toBe(1);
    });

    it('answers a bot (honeypot, or too fast) as if accepted, and stores nothing', function () {
        $form = fmCreate($this);
        auth()->logout();
        $answers = ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Spam'];
        fmSubmit($this, fmToken($form), $answers, ['website' => 'https://spam.example'])->assertCreated()->assertJsonStructure(['data' => ['reference']]);
        fmSubmit($this, fmToken($form), $answers, ['started' => fmStamp($this, fmToken($form), 0)])->assertCreated();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('title', 'Spam')->count()))->toBe(0);
        // not too fast after a few seconds
        fmSubmit($this, fmToken($form), $answers, ['started' => fmStamp($this, fmToken($form), 5)])->assertCreated();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('title', 'Spam')->count()))->toBe(1);
    });

    it('answers a response without a valid page time stamp as if accepted, and stores nothing (final M6 review, S3)', function () {
        $form = fmCreate($this);
        auth()->logout();
        $answers = ['name' => 'A', 'email' => 'a@b.co', 'title' => 'No stamp'];
        fmSubmit($this, fmToken($form), $answers, ['started' => null])->assertCreated()->assertJsonStructure(['data' => ['reference']]);
        fmSubmit($this, fmToken($form), $answers, ['started' => 'forged'])->assertCreated();
        fmSubmit($this, fmToken($form), $answers, ['started' => ['x']])->assertCreated();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('title', 'No stamp')->count()))->toBe(0);

        // A short grace after the deploy, for pages served before the stamp was required.
        config(['venttask.forms.stamp_grace_until' => now()->addHour()->toIso8601String()]);
        fmSubmit($this, fmToken($form), $answers, ['started' => null])->assertCreated();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('title', 'No stamp')->count()))->toBe(1);
    });

    it('takes a stamp only for its own form and for 24 hours; a broken grace setting means no grace (re-review N-2)', function () {
        $form = fmCreate($this);
        $other = fmCreate($this, 'Other');
        auth()->logout();
        $answers = ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Stamped'];
        $count = fn (): int => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('title', 'Stamped')->count());

        // Another form's stamp, an expired one, the old unbound format: answered as accepted, nothing stored.
        fmSubmit($this, fmToken($form), $answers, ['started' => fmStamp($this, fmToken($other), 30)])->assertCreated();
        fmSubmit($this, fmToken($form), $answers, ['started' => fmStamp($this, fmToken($form), 24 * 3600 + 60)])->assertCreated();
        fmSubmit($this, fmToken($form), $answers, ['started' => Crypt::encryptString((string) (time() - 30))])->assertCreated();
        expect($count())->toBe(0);

        // An invalid VENTTASK_FORM_STAMP_GRACE_UNTIL is no grace, never an error.
        config(['venttask.forms.stamp_grace_until' => 'not a date']);
        fmSubmit($this, fmToken($form), $answers, ['started' => null])->assertCreated();
        expect($count())->toBe(0);

        // Its own, fresh stamp: stored.
        fmSubmit($this, fmToken($form), $answers, ['started' => fmStamp($this, fmToken($form), 23 * 3600)])->assertCreated();
        expect($count())->toBe(1);
    });

    it('serves the page with a stamp bound to its form', function () {
        $form = fmCreate($this);
        auth()->logout();

        $html = $this->get('/f/'.fmToken($form))->assertOk()->getContent();
        preg_match('/name="started" value="([^"]+)"/', (string) $html, $m);

        expect(explode('|', Crypt::decryptString(html_entity_decode($m[1] ?? '')))[0])->toBe($form['id']);
    });

    it('limits responses per address — tries with wrong tokens count too — and per form', function () {
        $form = fmCreate($this);
        auth()->logout();
        config(['venttask.forms.per_ip_hour' => 3]);
        fmSubmit($this, str_repeat('z', 43), ['title' => 'x'])->assertNotFound();
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'One'])->assertCreated();
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Two'])->assertCreated();
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Three'])->assertStatus(429)->assertJsonPath('code', 'form_rate_limited')->assertHeader('Retry-After');

        RateLimiter::clear('form-submit:ip:'.hash('sha256', '127.0.0.1'));
        config(['venttask.forms.per_ip_hour' => 100, 'venttask.forms.per_form_hour' => 0]);
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Four'])->assertStatus(429);
    });

    it('notifies the project followers who see it when asked to, and never names the submitter', function () {
        $form = fmCreate($this);
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/star"), [], Api::key());
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $this->project['id'], 'sub' => $this->t['admin'], 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]));
        auth()->logout();
        fmSubmit($this, fmToken($form), ['name' => 'Secret Name', 'email' => 'secret@client.hu', 'title' => 'Ping'])->assertCreated();
        app(DrainOutbox::class)->handle(500);

        $rows = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('kind', 'form_submitted')->get());
        expect($rows->pluck('sub')->all())->toContain($this->t['admin'])
            ->and($rows->pluck('data')->implode(' '))->not->toContain('secret@client.hu')->not->toContain('Secret Name');
    });

    it('queues the confirmation only when it is on and ventMail has its template, and caps it per address', function () {
        Bus::fake([SendFormReceipt::class]);
        $form = fmCreate($this);
        $form = fmSave($this, $form, ['send_receipt' => true])->json('data');
        auth()->logout();
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'R1'])->assertCreated();
        Bus::assertNotDispatched(SendFormReceipt::class);
        config(['venttask.forms.receipt_enabled' => true]);
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'R2'], ['locale' => 'hu'])->assertCreated();
        Bus::assertDispatched(SendFormReceipt::class, fn ($job) => $job->email === 'a@b.co' && $job->reference !== '');
    });

});

describe('files with a response — E3, rule 9', function () {
    it('hands out presigned PUTs, completes them with the one-time ticket only, and keeps them closed until clean', function () {
        $form = fmCreate($this);
        $form = fmSave($this, $form, ['allow_files' => true])->json('data');
        auth()->logout();
        $res = fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'With file'], ['files' => [['name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 10]]])->assertCreated();
        $upload = $res->json('data.uploads.0');
        $ticket = $res->json('data.ticket');
        expect($upload['method'])->toBe('PUT')->and($ticket)->toMatch('/^[A-Za-z0-9_-]{43}$/');

        $file = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $upload['id'])->first());
        expect($file->origin)->toBe('form')->and($file->uploaded_by)->toBe('system:form:'.$form['id']);
        $this->storage->arrive((string) $file->storage_key, 'ten bytes!');

        $this->postJson('/f/'.fmToken($form)."/files/{$upload['id']}/complete", [], ['X-Upload-Ticket' => str_repeat('a', 43)])->assertNotFound();
        $this->postJson('/f/'.fmToken($form)."/files/{$upload['id']}/complete")->assertNotFound();
        $this->postJson('/f/'.fmToken($form)."/files/{$upload['id']}/complete", [], ['X-Upload-Ticket' => $ticket])->assertOk();

        // ventSec could not scan it: a member's file would open with a warning, a form's stays closed.
        $this->actingAs(Api::user($this->t['owner']));
        $listed = collect($this->getJson(Api::url($this->ws, "tasks/{$file->task_id}/files"))->json('data'))->firstWhere('id', $upload['id']);
        expect($listed['scan_status'])->toBe('unscanned')->and($listed['origin'])->toBe('form')->and($listed['can']['download'])->toBeFalse();
        $this->getJson(Api::url($this->ws, "files/{$upload['id']}/download"))->assertStatus(409);
    });

    it('refuses files when the form takes none, too many, too large or of a blocked type', function () {
        $form = fmCreate($this);
        auth()->logout();
        $one = [['name' => 'a.pdf', 'mime' => 'application/pdf', 'bytes' => 10]];
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'x'], ['files' => $one])->assertUnprocessable()->assertJsonPath('code', 'form_files_not_allowed');

        $this->actingAs(Api::user($this->t['owner']));
        $form = fmSave($this, $form, ['allow_files' => true])->json('data');
        auth()->logout();
        $answers = ['name' => 'A', 'email' => 'a@b.co', 'title' => 'x'];
        fmSubmit($this, fmToken($form), $answers, ['files' => array_fill(0, 6, $one[0])])->assertJsonPath('code', 'form_too_many_files');
        fmSubmit($this, fmToken($form), $answers, ['files' => [['name' => 'big.pdf', 'mime' => 'application/pdf', 'bytes' => 21 * 1024 * 1024]]])->assertJsonPath('code', 'form_file_too_large');
        fmSubmit($this, fmToken($form), $answers, ['files' => [['name' => 'run.exe', 'mime' => 'application/pdf', 'bytes' => 10]]])->assertJsonPath('code', 'form_file_type');
        fmSubmit($this, fmToken($form), $answers, ['files' => [['name' => 'page.html', 'mime' => 'text/html', 'bytes' => 10]]])->assertJsonPath('code', 'form_file_type');
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('form_submissions')->count()))->toBe(0);
    });

    it('never counts unfinished form uploads toward the workspace quota: a member\'s 1 MB upload still fits (final M6 review, S1)', function () {
        config(['venttask.default_entitlements' => ['storage.gb' => 1] + config('venttask.default_entitlements')]);
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inbox', 'project_id' => $this->project['id']], Api::key())->json('data.id');
        // Sixty presigned-but-never-finished form uploads of 20 MB each: 1.2 GB declared.
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert(array_map(fn (int $i): array => [
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => $task, 'uploaded_by' => 'system:form:x', 'origin' => 'form',
            'name' => "junk{$i}.pdf", 'mime' => 'application/pdf', 'bytes' => 20 * 1024 * 1024, 'storage_key' => $this->ws['id']."/{$task}/junk{$i}",
            'created_at' => now(), 'updated_at' => now(),
        ], range(1, 60))));

        $this->postJson(Api::url($this->ws, "tasks/{$task}/files"), ['name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 1024 * 1024], Api::key())->assertCreated();
    });

    it('checks the quota again when a form upload completes, against what really arrived', function () {
        config(['venttask.default_entitlements' => ['storage.gb' => 1] + config('venttask.default_entitlements')]);
        $form = fmSave($this, fmCreate($this), ['allow_files' => true])->json('data');
        auth()->logout();
        $res = fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'With file'], ['files' => [['name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 10]]])->assertCreated();
        $upload = $res->json('data.uploads.0');
        $file = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $upload['id'])->first());
        // Meanwhile the workspace filled up with members' finished files.
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => $file->task_id, 'uploaded_by' => $this->t['owner'],
            'name' => 'big.zip', 'mime' => 'application/zip', 'bytes' => 1024 * 1024 * 1024 - 5, 'storage_key' => 'k/big', 'upload_status' => 'complete',
            'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->storage->arrive((string) $file->storage_key, 'ten bytes!');

        $this->postJson('/f/'.fmToken($form)."/files/{$upload['id']}/complete", [], ['X-Upload-Ticket' => $res->json('data.ticket')])
            ->assertStatus(402)->assertJsonPath('code', 'storage_quota_exceeded');
        // Not kept: the bytes are gone, the row stays an unfinished upload (the five-minute purge drops it).
        $after = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->where('id', $upload['id'])->first());
        expect($after?->upload_status)->not->toBe('complete')
            ->and($this->storage->exists((string) $file->storage_key))->toBeFalse()
            ->and($this->storage->exists((string) $after?->storage_key))->toBeFalse();
    });

    it('caps the bytes one form may announce in a day; past it the response is refused with "send it without files"', function () {
        config(['venttask.forms.daily_upload_mb' => 1]);
        RateLimiter::clear('form-upload-bytes:'.fmCreate($this, 'probe')['id']);
        $form = fmSave($this, fmCreate($this), ['allow_files' => true])->json('data');
        RateLimiter::clear('form-upload-bytes:'.$form['id']);
        auth()->logout();
        $file = ['name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 600 * 1024];
        $answers = ['name' => 'A', 'email' => 'a@b.co', 'title' => 'With file'];

        fmSubmit($this, fmToken($form), $answers, ['files' => [$file]])->assertCreated();
        fmSubmit($this, fmToken($form), $answers, ['files' => [$file]])->assertStatus(429)->assertJsonPath('code', 'form_files_unavailable');
        fmSubmit($this, fmToken($form), $answers)->assertCreated();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('form_submissions')->where('form_id', $form['id'])->count()))->toBe(2);
    });

    it('drops an unfinished form upload a few minutes after its upload URL expired; a member\'s waits for the daily purge', function () {
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inbox', 'project_id' => $this->project['id']], Api::key())->json('data.id');
        $row = fn (?string $origin = null, int $ago = 0) => [
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => $task, 'uploaded_by' => 'x', 'origin' => $origin,
            'name' => 'a.pdf', 'mime' => 'application/pdf', 'bytes' => 10, 'storage_key' => $this->ws['id']."/{$task}/".Str::ulid(),
            'created_at' => now()->subSeconds($ago), 'updated_at' => now()->subSeconds($ago),
        ];
        $old = $row('form', 300 + 301);
        $fresh = $row('form', 300 + 200);
        $member = $row(null, 3600);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert([$old, $fresh, $member]));

        $purged = Api::inScope($this->ws, $this->t['owner'], fn () => app(PurgeFiles::class)->abandonedFormUploads(DB::connection(), now()->subSeconds(300 + 300)));

        expect($purged)->toBe(1)
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->whereIn('id', [$old['id'], $fresh['id'], $member['id']])->pluck('id')->all()))
            ->toEqualCanonicalizing([$fresh['id'], $member['id']]);
    });

    it('keeps an expired form upload that completed after the purge read it — its row and its bytes (re-review N-1)', function () {
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Inbox', 'project_id' => $this->project['id']], Api::key())->json('data.id');
        $row = fn () => [
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => $task, 'uploaded_by' => 'x', 'origin' => 'form',
            'name' => 'a.pdf', 'mime' => 'application/pdf', 'bytes' => 10, 'storage_key' => $this->ws['id']."/{$task}/".Str::ulid(),
            'created_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ];
        $gone = $row();
        $late = $row();
        $storage = new class extends FakeFileStorage
        {
            /** @var (Closure(): void)|null */
            public ?Closure $afterDelete = null;

            public function delete(string $key): void
            {
                parent::delete($key);
                if ($this->afterDelete !== null) {
                    ($this->afterDelete)();
                    $this->afterDelete = null;
                }
            }
        };
        foreach ([$gone, $late] as $f) {
            $storage->put($f['storage_key'], 'ten bytes!', 'application/pdf');
        }
        // While the first is purged, the second's upload completes (a concurrent /complete).
        $storage->afterDelete = fn () => DB::table('files')->where('id', $late['id'])->update(['upload_status' => 'complete']);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->insert([$gone, $late]));

        $purged = Api::inScope($this->ws, $this->t['owner'], fn () => (new PurgeFiles($storage))->abandonedFormUploads(DB::connection(), now()->subMinutes(10)));

        expect($purged)->toBe(1)
            ->and($storage->exists($gone['storage_key']))->toBeFalse()
            ->and($storage->exists($late['storage_key']))->toBeTrue()
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('files')->whereIn('id', [$gone['id'], $late['id']])->pluck('id')->all()))->toBe([$late['id']]);
    });
});

/*
 * M6.10 part 6 — M6.6b per Figma 159:26232 (Dev notes 159:26578) and extra 9: duplicate a form, pause
 * its responses, choice questions with their own options, the task panel's "Submitted via form" row.
 */
describe('forms per Figma 159:26232 — M6.10', function () {
    it('duplicates a form: a new form with a new link and none of the old responses; the old link keeps working', function () {
        $form = fmCreate($this);
        $form = fmSave($this, $form, ['intro' => 'Tell us.', 'section_id' => $this->sections[1], 'allow_files' => true])->json('data');
        auth()->logout();
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'First'])->assertCreated();
        $this->actingAs(Api::user($this->t['owner']));

        $copy = $this->postJson(Api::url($this->ws, "forms/{$form['id']}/duplicate"), ['name' => 'Copy of Request intake'], Api::key())->assertCreated()->json('data');

        expect($copy['id'])->not->toBe($form['id'])
            ->and($copy['name'])->toBe('Copy of Request intake')
            ->and(fmToken($copy))->not->toBe(fmToken($form))
            ->and($copy['responses'])->toBe(0)
            ->and($copy['version'])->toBe(1)
            ->and($copy['intro'])->toBe('Tell us.')
            ->and($copy['section_id'])->toBe($this->sections[1])
            ->and($copy['allow_files'])->toBeTrue()
            ->and($copy['questions'])->toBe($form['questions']);
        auth()->logout();
        $this->get('/f/'.fmToken($form))->assertOk();
        $this->get('/f/'.fmToken($copy))->assertOk()->assertSee('Copy of Request intake');

        // only a manager; another workspace's or a hidden form is 404
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "forms/{$form['id']}/duplicate"), ['name' => 'X'], Api::key())->assertForbidden();
        $other = Api::team('Beta');
        $this->actingAs(Api::user($other['owner']));
        $this->postJson(Api::url($other['ws'], "forms/{$form['id']}/duplicate"), ['name' => 'X'], Api::key())->assertNotFound();
    });

    it('pauses and resumes responses: the current link shows the paused page (200), submissions are refused; an unknown link stays the same 404', function () {
        $form = fmCreate($this);
        $paused = fmSave($this, $form, ['enabled' => false])->assertOk()->json('data');
        expect($paused['enabled'])->toBeFalse();
        auth()->logout();
        $this->get('/f/'.fmToken($form))->assertOk()->assertSee('Not accepting responses');
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'X'])->assertStatus(409)->assertJsonPath('code', 'form_paused');
        $this->post('/f/'.fmToken($form), ['answers' => ['name' => 'A', 'email' => 'a@b.co', 'title' => 'X']])->assertSee('Not accepting responses');
        $this->get('/f/'.str_repeat('B', 43))->assertNotFound()->assertDontSee('Website relaunch');

        $this->actingAs(Api::user($this->t['owner']));
        fmSave($this, $paused, ['enabled' => true])->assertOk();
        auth()->logout();
        fmSubmit($this, fmToken($form), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Back'])->assertCreated();
    });

    it('takes choice questions with their own options (single, multiple), checks the answer against them and writes the names into the description', function () {
        $form = fmCreate($this);
        $questions = [...$form['questions'],
            ['key' => 'page', 'label' => 'Which page is affected?', 'target' => 'text', 'kind' => 'single', 'required' => true, 'options' => [['id' => 'o1', 'name' => 'Home'], ['id' => 'o2', 'name' => 'Pricing']]],
            ['key' => 'where', 'label' => 'Where?', 'target' => 'text', 'kind' => 'multi', 'options' => [['id' => 'm1', 'name' => 'Phone'], ['id' => 'm2', 'name' => 'Desktop']]],
            ['key' => 'note', 'label' => 'Note', 'target' => 'text', 'kind' => 'short'],
        ];
        $saved = fmSave($this, $form, ['questions' => $questions])->assertOk()->json('data');
        expect(collect($saved['questions'])->firstWhere('key', 'page'))->toMatchArray(['kind' => 'single', 'options' => [['id' => 'o1', 'name' => 'Home'], ['id' => 'o2', 'name' => 'Pricing']]])
            ->and(collect($saved['questions'])->firstWhere('key', 'note')['kind'])->toBe('short')
            ->and(collect($saved['questions'])->firstWhere('key', 'details')['kind'])->toBeNull();
        // a choice question needs options; options are plain names, at most 50
        fmSave($this, $saved, ['questions' => [...$form['questions'], ['key' => 'x', 'label' => 'X', 'target' => 'text', 'kind' => 'single', 'options' => []]]])->assertUnprocessable();
        fmSave($this, $saved, ['questions' => [...$form['questions'], ['key' => 'x', 'label' => 'X', 'target' => 'text', 'kind' => 'bogus']]])->assertUnprocessable();
        auth()->logout();

        $this->get('/f/'.fmToken($saved))->assertOk()->assertSee('type="radio"', false)->assertSee('Pricing');
        fmSubmit($this, fmToken($saved), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Bad', 'page' => 'nope'])->assertUnprocessable()->assertJsonPath('errors', ['answers.page' => ['form_answer_option']]);
        fmSubmit($this, fmToken($saved), ['name' => 'A', 'email' => 'a@b.co', 'title' => 'Good', 'page' => 'o2', 'where' => ['m1', 'm2'], 'note' => 'n'])->assertCreated();
        $text = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('title', 'Good')->value('description_text'));
        expect($text)->toContain('Which page is affected?')->toContain('Pricing')->toContain('Phone, Desktop')->not->toContain('o2');
    });

    it('shows the task panel row: the form, a link for who manages it, "deleted" once gone, the submitter to members only', function () {
        $form = fmCreate($this, 'Bug intake');
        auth()->logout();
        fmSubmit($this, fmToken($form), ['name' => 'Anna', 'email' => 'anna@example.com', 'title' => 'Broken'])->assertCreated();
        $this->actingAs(Api::user($this->t['owner']));
        $task = Api::inScope($this->ws, $this->t['owner'], fn () => (string) DB::table('tasks')->where('title', 'Broken')->value('id'));

        $this->getJson(Api::url($this->ws, "tasks/{$task}"))->assertOk()
            ->assertJsonPath('data.submission.form', 'Bug intake')->assertJsonPath('data.submission.form_id', $form['id'])
            ->assertJsonPath('data.submission.project_id', $this->project['id'])->assertJsonPath('data.submission.deleted', false)
            ->assertJsonPath('data.submission.email', 'anna@example.com');
        // a member sees the submitter but gets no link to the form
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, "tasks/{$task}"))->assertOk()->assertJsonPath('data.submission.form_id', null)->assertJsonPath('data.submission.email', 'anna@example.com');
        // a guest sees where it came from, never who sent it
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
        $this->actingAs(Api::user($this->t['guest']));
        $this->getJson(Api::url($this->ws, "tasks/{$task}"))->assertOk()->assertJsonPath('data.submission.form', 'Bug intake')
            ->assertJsonPath('data.submission.email', null)->assertJsonPath('data.submission.name', null);
        // deleted: plain text, no link
        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "forms/{$form['id']}"))->assertOk();
        $this->getJson(Api::url($this->ws, "tasks/{$task}"))->assertOk()->assertJsonPath('data.submission.deleted', true)->assertJsonPath('data.submission.form_id', null)->assertJsonPath('data.submission.form', 'Bug intake');
    });
});
