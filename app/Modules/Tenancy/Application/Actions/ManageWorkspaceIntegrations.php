<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * M6.8 G1 (spec 23.8, Figma 146:24278 dev note 1): Settings · Integrations of a workspace — owners and
 * admins turn Google Drive on or off and may limit it to Google Workspace domains (empty = any Google
 * account); M6.9: they turn the Claude AI assistant on or off (off by default). Turning it off deletes nothing: links already on tasks stay as plain links, nobody makes
 * new ones. Every change is audited (before → after). M6.9 adds its switch to the same table.
 */
final class ManageWorkspaceIntegrations
{
    public const MAX_DOMAINS = 20;

    private const DOMAIN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly WorkspaceIntegrations $integrations,
    ) {}

    /**
     * @param  array<string, mixed>  $changes  enabled?: bool, allowed_domains?: list<string> ("@acme.com" or "acme.com")
     * @return array{enabled: bool, allowed_domains: list<string>}
     */
    public function update(WorkspaceContext $context, string $kind, array $changes): array
    {
        if (! in_array($kind, WorkspaceIntegrations::KINDS, true)) {
            throw new InvalidArgumentException("Unknown workspace integration {$kind}.");
        }
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new Forbidden;
        }
        $valid = Validator::make($changes, [
            'enabled' => ['sometimes', 'boolean'],
            // M6.9: the AI switch is on / off only (its monthly quota comes from config).
            'allowed_domains' => [$kind === 'ai' ? 'prohibited' : 'sometimes', 'array', 'max:'.self::MAX_DOMAINS],
            'allowed_domains.*' => ['string', 'max:255'],
        ])->validate();
        $domains = null;
        if (array_key_exists('allowed_domains', $valid)) {
            $domains = [];
            foreach ((array) $valid['allowed_domains'] as $i => $raw) {
                $domain = strtolower(ltrim(trim((string) $raw), '@'));
                if (preg_match(self::DOMAIN, $domain) !== 1) {
                    throw ValidationException::withMessages(["allowed_domains.{$i}" => 'errors.domain_invalid']);
                }
                $domains[] = $domain;
            }
            $domains = array_values(array_unique($domains));
        }

        return $this->db->transaction(function () use ($context, $kind, $valid, $domains): array {
            $workspace = (string) $context->workspaceId;
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:workspace-integration:{$workspace}:{$kind}"]);
            $before = $this->integrations->of($workspace, $kind);
            $after = [
                'enabled' => array_key_exists('enabled', $valid) ? (bool) $valid['enabled'] : $before['enabled'],
                'allowed_domains' => $domains ?? $before['allowed_domains'],
            ];
            // M6.10 (Figma 161:26638): turned on for Google Workspace domains → waiting for their admin's
            // approval until a member's account of one of them links (CheckGoogleAccess); any account → on.
            $settings = (array) json_decode((string) ($this->db->table('workspace_integrations')->where('workspace_id', $workspace)->where('kind', $kind)->value('settings') ?? '{}'), true);
            if ($kind === 'google_drive') {
                if (! $after['enabled']) {
                    $settings = [];
                } elseif (! $before['enabled']) {
                    $settings = ['enabled_by' => $context->sub, ...($after['allowed_domains'] === [] ? [] : ['requested_at' => now()->toAtomString()])];
                } elseif ($after['allowed_domains'] === []) {
                    unset($settings['requested_at']);
                }
            }
            $this->db->table('workspace_integrations')->upsert([[
                'id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'kind' => $kind,
                'enabled' => $after['enabled'], 'allowed_domains' => json_encode($after['allowed_domains'], JSON_THROW_ON_ERROR),
                'settings' => json_encode((object) $settings, JSON_THROW_ON_ERROR),
                'updated_by' => $context->sub, 'created_at' => now(), 'updated_at' => now(),
            ]], ['workspace_id', 'kind'], ['enabled', 'allowed_domains', 'settings', 'updated_by', 'updated_at']);
            if ($after !== $before) {
                $this->audit->record("workspace_integration.{$kind}_updated", $workspace, 'workspace_integration', $kind, $before, $after, $context->sub);
            }

            return $after;
        });
    }
}
