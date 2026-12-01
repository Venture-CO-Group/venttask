<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Domain\Contracts\InboundMail;
use App\Modules\Tasks\Domain\MailIn;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;

/**
 * M6.8 I1 / I2: Settings · Integrations (Figma 136:17085) — the person's own feed URL and e-mail
 * address (unsealed for them only, the M6.6 form-link model), their choices, and what they may choose
 * from: every project they see in each of their workspaces (archived ones left out), with whether
 * they may add tasks there (the e-mail target). Nothing about anyone else.
 */
final class PersonalIntegrations
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AsPerson $asPerson,
        private readonly MyWorkspaces $workspaces,
        private readonly ProjectAccess $projects,
        private readonly InboundMail $inbound,
        private readonly CalendarFeed $feeds,
    ) {}

    /**
     * E-mail to task switched off (backlog M7): `email_enabled` false and no address — one made while it
     * was on is kept, not shown.
     *
     * @return array{calendar: array<string, mixed>|null, email_enabled: bool, email: array<string, mixed>|null, email_live: bool, workspaces: list<array<string, mixed>>}
     */
    public function for(string $sub): array
    {
        $feed = $this->db->table('calendar_feeds')->where('sub', $sub)->whereNull('revoked_at')->first();
        $mailIn = MailIn::enabled();
        $address = $mailIn ? $this->db->table('inbound_addresses')->where('sub', $sub)->whereNull('revoked_at')->first() : null;

        return [
            // M6.10 (Figma 161:26408): "On · 34 tasks · last fetched 12 min ago".
            'calendar' => $feed === null ? null : [...self::calendar($feed), 'tasks' => $this->feeds->count($feed),
                'last_fetched_at' => $feed->last_fetched_at === null ? null : (new \DateTimeImmutable((string) $feed->last_fetched_at))->format(DATE_ATOM)],
            'email_enabled' => $mailIn,
            'email' => $address === null ? null : $this->email($address),
            'email_live' => $mailIn && $this->inbound->accepting(),
            'workspaces' => $this->choices($sub),
        ];
    }

    /** @return array<string, mixed> */
    public static function calendar(object $feed): array
    {
        $token = self::unseal((string) $feed->token_encrypted);

        return [
            'id' => (string) $feed->id,
            'url' => $token === null ? null : self::feedUrl($token),
            'project_ids' => array_values(array_filter((array) json_decode((string) $feed->project_ids, true), 'is_string')),
            'include_description' => (bool) $feed->include_description,
        ];
    }

    /** @return array<string, mixed> */
    public function email(object $address): array
    {
        $token = self::unseal((string) $address->token_encrypted);

        return [
            'id' => (string) $address->id,
            'address' => $token === null ? null : $token.'@'.$this->inbound->domain(),
            'workspace_id' => $address->target_workspace_id === null ? null : trim((string) $address->target_workspace_id),
            'project_id' => $address->target_project_id === null ? null : trim((string) $address->target_project_id),
        ];
    }

    public static function feedUrl(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/ics/u/'.$token.'.ics';
    }

    /** @return list<array{id: string, name: string, projects: list<array{id: string, name: string, color: string|null, can_add: bool}>}> */
    private function choices(string $sub): array
    {
        return $this->asPerson->run($sub, function () use ($sub): array {
            $out = [];
            foreach ($this->workspaces->handle($sub) as $m) {
                $context = WorkspaceContext::scoped($sub, $m['id'], $m['role']);
                [$sql, $bindings] = $this->projects->visibleSql($context, 'projects');
                $rows = $this->db->table('projects')->where('workspace_id', $m['id'])->whereNull('archived_at')->whereRaw($sql, $bindings)
                    ->orderBy('name')->orderBy('id')->limit(500)->get(['id', 'name', 'color']);
                $roles = $this->projects->rolesFor($context, $rows->pluck('id')->map(fn ($id): string => (string) $id)->all());
                $out[] = [
                    'id' => $m['id'],
                    'name' => $m['name'],
                    'projects' => $rows->map(fn (object $p): array => [
                        'id' => (string) $p->id, 'name' => (string) $p->name, 'color' => $p->color === null ? null : (string) $p->color,
                        'can_add' => ($roles[(string) $p->id] ?? null)?->canEditTasks() ?? false,
                    ])->values()->all(),
                ];
            }

            return $out;
        });
    }

    private static function unseal(string $sealed): ?string
    {
        try {
            return Crypt::decryptString($sealed);
        } catch (DecryptException) {
            return null; // APP_KEY rotated: regenerate to get a new one
        }
    }
}
