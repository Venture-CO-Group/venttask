<?php

declare(strict_types=1);

use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M3.1 (spec 5.3–5.4, Figma 116:6744–8766, 119:8841): "ventTask initiates, ventSSO materialises".
 */
final class InviteMailer implements Mailer
{
    /** @var list<array{template: string, to: string, locale: string, variables: array<string, mixed>, key: string}> */
    public array $sent = [];

    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
    {
        $this->sent[] = ['template' => $template, 'to' => $to, 'locale' => $locale, 'variables' => $variables, 'key' => $idempotencyKey];
    }
}

beforeEach(function () {
    $this->mail = new InviteMailer;
    $this->app->instance(Mailer::class, $this->mail);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->newcomer = Tenancy::sub();
    Tenancy::profile($this->newcomer, 'hu');
    $this->email = $this->newcomer.'@example.test';
});

function invite(object $test, array $body): TestResponse
{
    return $test->withHeaders(Api::key())->postJson(Api::url($test->ws, 'invitations'), $body);
}

function tokenFrom(object $test): string
{
    $url = (string) end($test->mail->sent)['variables']['cta_url'];

    return substr($url, strrpos($url, '/') + 1);
}

function roleIn(object $test, string $sub): ?string
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $test->ws['id'])->where('sub', $sub)->value('role'));
}

function audited(object $test, string $action): int
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('audit_logs')->where('action', $action)->count());
}

describe('invitations — M3.1', function () {
    it('asks ventSSO to invite and e-mails a link in the chosen language — but nobody is a member yet', function () {
        $project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'])->assertCreated()->json('data');
        invite($this, ['emails' => [$this->email, 'not-an-email'], 'role' => 'member'])->assertUnprocessable();
        $res = invite($this, ['emails' => [$this->email], 'role' => 'member', 'locale' => 'hu', 'note' => 'Welcome aboard', 'projects' => [['id' => $project['id'], 'role' => 'editor']]])
            ->assertCreated();

        expect($res->json('data.invited'))->toHaveCount(1)
            ->and($res->json('data.seats'))->toMatchArray(['pending' => 1])
            ->and($this->mail->sent[0])->toMatchArray(['template' => 'venttask_invitation', 'to' => $this->email, 'locale' => 'hu'])
            ->and($this->mail->sent[0]['variables']['note'])->toBe('Welcome aboard')
            ->and($this->mail->sent[0]['variables']['cta_url'])->toMatch('#/invite/[A-Za-z0-9]{48}$#')
            ->and(roleIn($this, $this->newcomer) !== null)->toBeFalse()
            ->and(audited($this, 'invitation.created'))->toBe(1);
        invite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated()->assertJsonPath('data.skipped.0.reason', 'already_invited');
        invite($this, ['emails' => [$this->t['member'].'@example.test'], 'role' => 'member'])->assertCreated()->assertJsonPath('data.skipped.0.reason', 'already_member');
    });

    it('lets only the addressed account accept; ventSSO creates the membership; the projects are shared', function () {
        $project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'])->assertCreated()->json('data');
        $id = invite($this, ['emails' => [$this->email], 'role' => 'member', 'projects' => [['id' => $project['id'], 'role' => 'editor']]])->json('data.invited.0.id');
        $token = tokenFrom($this);
        $before = count(Tenancy::directory()->membershipsFor($this->newcomer));

        $this->actingAs(Api::user($this->t['member2']));
        $this->get('/invite/'.$token)->assertOk()->assertInertia(fn ($p) => $p->component('Invite/Accept')->where('invitation.for_me', false));
        $this->postJson("/api/v1/me/invitations/{$id}/accept")->assertNotFound();

        $this->actingAs(Api::user($this->newcomer));
        $this->get('/invite/'.$token)->assertOk()->assertInertia(fn ($p) => $p->where('invitation.for_me', true)->where('invitation.workspace.name', 'Alpha'));
        $this->postJson("/api/v1/me/invitations/{$id}/accept")->assertOk()->assertJsonPath('data.slug', $this->ws['slug']);

        expect(count(Tenancy::directory()->membershipsFor($this->newcomer)))->toBe($before + 1)
            ->and(roleIn($this, $this->newcomer))->toBe('member')
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $project['id'])->where('sub', $this->newcomer)->value('role')))->toBe('editor');
        $this->postJson("/api/v1/me/invitations/{$id}/accept")->assertStatus(410)->assertJsonPath('code', 'invitation_gone');
    });

    it('tells an expired or revoked invitation apart, and a resend makes the old link useless', function () {
        $id = invite($this, ['emails' => [$this->email], 'role' => 'guest'])->json('data.invited.0.id');
        $old = tokenFrom($this);
        $this->postJson(Api::url($this->ws, "invitations/{$id}/resend"))->assertOk();
        $this->actingAs(Api::user($this->newcomer));
        $this->get('/invite/'.$old)->assertOk()->assertInertia(fn ($p) => $p->where('invitation', null));

        $this->travel(8)->days();
        $this->get('/invite/'.tokenFrom($this))->assertOk()->assertInertia(fn ($p) => $p->where('invitation.state', 'expired'));
        $this->postJson("/api/v1/me/invitations/{$id}/accept")->assertStatus(410);
        $this->travelBack();

        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "invitations/{$id}"))->assertOk();
        $this->actingAs(Api::user($this->newcomer));
        $this->get('/invite/'.tokenFrom($this))->assertOk()->assertInertia(fn ($p) => $p->where('invitation.state', 'revoked'));
    });

    it('never refuses over the seat limit: it says how many seats there are', function () {
        config(['venttask.default_entitlements' => [...config('venttask.default_entitlements'), 'seats.max' => 5]]);
        invite($this, ['emails' => [$this->email, 'x1@example.test'], 'role' => 'member'])->assertCreated()
            ->assertJsonPath('data.seats.max', 5)->assertJsonPath('data.seats.used', 4)->assertJsonPath('data.seats.pending', 2);
    });

    it('lets members invite members (when allowed), never admins; guests not at all', function () {
        $this->actingAs(Api::user($this->t['member']));
        invite($this, ['emails' => [$this->email], 'role' => 'admin'])->assertForbidden();
        invite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('workspaces')->where('id', $this->ws['id'])->update(['members_can_invite' => false]));
        invite($this, ['emails' => ['y@example.test'], 'role' => 'member'])->assertForbidden();
        $this->actingAs(Api::user($this->t['guest']));
        invite($this, ['emails' => ['z@example.test'], 'role' => 'member'])->assertForbidden();
        $this->getJson(Api::url($this->ws, 'members/overview'))->assertForbidden();
    });

    it('joins by the invite link within its domain; a renewed link replaces the old one', function () {
        $url = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'invite-link'), ['allowed_domain' => '@other.test'])->assertCreated()->json('data.url');
        $token = substr($url, strrpos($url, '/') + 1);
        $this->actingAs(Api::user($this->newcomer));
        $this->postJson('/api/v1/join/'.$token)->assertForbidden()->assertJsonPath('code', 'invite_link_domain');

        $this->actingAs(Api::user($this->t['owner']));
        $url = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'invite-link'), ['allowed_domain' => 'example.test'])->json('data.url');
        $this->actingAs(Api::user($this->newcomer));
        $this->postJson('/api/v1/join/'.$token)->assertStatus(410);
        $this->postJson('/api/v1/join/'.substr($url, strrpos($url, '/') + 1))->assertOk()->assertJsonPath('data.slug', $this->ws['slug']);
        expect(roleIn($this, $this->newcomer))->toBe('member');
    });
});

describe('roles and leaving — M3.1', function () {
    beforeEach(function () {
        $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'])->assertCreated()->json('data');
        foreach (['One', 'Two'] as $title) {
            $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member']])->assertCreated();
        }
    });

    it('changes roles through ventSSO, audited; admins never touch owners; members change nothing', function () {
        $this->patchJson(Api::url($this->ws, "members/{$this->t['member']}"), ['role' => 'admin'])->assertOk();
        expect(roleIn($this, $this->t['member']))->toBe('admin')
            ->and(audited($this, 'member.role_changed'))->toBe(1);
        $this->actingAs(Api::user($this->t['admin']));
        $this->patchJson(Api::url($this->ws, "members/{$this->t['owner']}"), ['role' => 'member'])->assertForbidden();
        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, "members/{$this->t['guest']}"), ['role' => 'member'])->assertForbidden();
    });

    it('needs a choice for the open tasks; hands them over; the person is gone, their tasks stay', function () {
        $this->getJson(Api::url($this->ws, "members/{$this->t['member']}/workload"))->assertOk()->assertJsonPath('data.open_tasks', 2);
        $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"))->assertUnprocessable()->assertJsonPath('code', 'handover_required');
        $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'reassign', 'to' => $this->t['guest']])->assertUnprocessable();
        $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'reassign', 'to' => $this->t['member2']])->assertOk();
        app(DrainOutbox::class)->handle(500);

        expect(roleIn($this, $this->t['member']) !== null)->toBeFalse()
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('assignee_sub', $this->t['member2'])->count()))->toBe(2)
            ->and(audited($this, 'member.removed'))->toBe(1);
    });

    it('never lets the last owner go; ownership can be handed over, then the old owner may leave', function () {
        $this->postJson(Api::url($this->ws, 'members/me/leave'), ['tasks' => 'unassign'])->assertStatus(409)->assertJsonPath('code', 'last_owner');
        $this->actingAs(Api::user($this->t['admin']));
        $this->deleteJson(Api::url($this->ws, "members/{$this->t['owner']}"), ['tasks' => 'unassign'])->assertForbidden();
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, 'ownership'), ['to' => $this->t['guest']])->assertUnprocessable();
        $this->postJson(Api::url($this->ws, 'ownership'), ['to' => $this->t['admin']])->assertOk();
        expect(Api::inScope($this->ws, $this->t['admin'], fn () => DB::table('workspace_members')->where('workspace_id', $this->ws['id'])->where('role', 'owner')->pluck('sub')->all()))->toBe([$this->t['admin']]);

        $this->postJson(Api::url($this->ws, 'members/me/leave'), ['tasks' => 'unassign'])->assertOk();
        expect(Api::inScope($this->ws, $this->t['admin'], fn () => DB::table('workspace_members')->where('sub', $this->t['owner'])->where('workspace_id', $this->ws['id'])->exists()))->toBeFalse()
            ->and(audited($this, 'member.ownership_transferred'))->toBe(1)->and(audited($this, 'member.left'))->toBe(1);
    });

    it('lists members with roles, languages and projects; admins also see invitations and the link', function () {
        invite($this, ['emails' => [$this->email], 'role' => 'guest'])->assertCreated();
        $data = $this->getJson(Api::url($this->ws, 'members/overview'))->assertOk()->json('data');
        expect(collect($data['members'])->pluck('role')->all())->toBe(['owner', 'admin', 'member', 'member', 'guest'])
            ->and($data['invitations'][0]['email'])->toBe($this->email)
            ->and($data['can'])->toBe(['invite' => true, 'manage' => true, 'transfer' => true])
            ->and($data['invite_link']['active'])->toBeFalse();
        $this->actingAs(Api::user($this->t['member']));
        expect($this->getJson(Api::url($this->ws, 'members/overview'))->json('data.invitations'))->toBe([]);
    });
});
