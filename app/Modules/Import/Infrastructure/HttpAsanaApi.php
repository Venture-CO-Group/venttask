<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\Contracts\AsanaApi;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

final class HttpAsanaApi implements AsanaApi
{
    private const TASK_FIELDS = 'name,notes,completed,completed_at,created_at,modified_at,due_on,due_at,start_on,resource_subtype,approval_status,'
        .'assignee.name,assignee.email,followers.name,followers.email,tags.name,parent.gid,projects.name,'
        .'memberships.project.gid,memberships.project.name,memberships.section.name,dependencies.gid,num_subtasks,'
        .'custom_fields.name,custom_fields.resource_subtype,custom_fields.representation_type,custom_fields.enum_value.name,custom_fields.multi_enum_values.name,'
        .'custom_fields.number_value,custom_fields.text_value,custom_fields.date_value.date,custom_fields.people_value.name,custom_fields.people_value.email,custom_fields.display_value';

    private const MAX_WAIT = 60;

    private const MAX_TRIES = 5;

    private const MAX_ANSWER = 25 * 1024 * 1024;

    public function __construct(
        private readonly Factory $http,
        private readonly string $baseUrl,
        /** @var list<string> */
        private readonly array $downloadHosts,
        /** @var \Closure(int): void */
        private readonly \Closure $sleep,
        private readonly int $timeout = 30,
    ) {}

    public function me(SecretToken $token): array
    {
        $me = $this->get($token, '/users/me', ['opt_fields' => 'name,email,workspaces.name']);

        return [
            'name' => (string) ($me['data']['name'] ?? ''),
            'email' => is_string($me['data']['email'] ?? null) ? $me['data']['email'] : null,
            'workspaces' => array_map(fn (array $w): array => ['gid' => (string) $w['gid'], 'name' => (string) ($w['name'] ?? '')], (array) ($me['data']['workspaces'] ?? [])),
        ];
    }

    public function projects(SecretToken $token, string $workspaceGid): array
    {
        return array_map(fn (array $p): array => ['gid' => (string) $p['gid'], 'name' => (string) ($p['name'] ?? ''), 'archived' => (bool) ($p['archived'] ?? false), 'team' => is_string($p['team']['name'] ?? null) ? $p['team']['name'] : null],
            $this->all($token, '/projects', ['workspace' => $workspaceGid, 'opt_fields' => 'name,archived,team.name']));
    }

    public function project(SecretToken $token, string $projectGid): array
    {
        $p = (array) ($this->get($token, "/projects/{$projectGid}", ['opt_fields' => 'name,notes,team.name'])['data'] ?? []);

        return ['gid' => $projectGid, 'name' => (string) ($p['name'] ?? ''), 'team' => is_string($p['team']['name'] ?? null) ? $p['team']['name'] : null, 'notes' => (string) ($p['notes'] ?? '')];
    }

    public function tasks(SecretToken $token, string $projectGid): array
    {
        return $this->all($token, "/projects/{$projectGid}/tasks", ['opt_fields' => self::TASK_FIELDS]);
    }

    public function subtasks(SecretToken $token, string $taskGid): array
    {
        return $this->all($token, "/tasks/{$taskGid}/subtasks", ['opt_fields' => self::TASK_FIELDS]);
    }

    public function comments(SecretToken $token, string $taskGid): array
    {
        return array_values(array_filter(
            $this->all($token, "/tasks/{$taskGid}/stories", ['opt_fields' => 'resource_subtype,text,created_at,created_by.name,created_by.email']),
            fn (array $s): bool => ($s['resource_subtype'] ?? null) === 'comment_added',
        ));
    }

    public function timeEntries(SecretToken $token, string $taskGid): array
    {
        try {
            return $this->all($token, "/tasks/{$taskGid}/time_tracking_entries", ['opt_fields' => 'duration_minutes,entered_on,created_by.name,created_by.email']);
        } catch (ImportRefused) {
            return []; // a plan without time tracking (402 / 403): the task comes without its time
        }
    }

    public function attachments(SecretToken $token, string $taskGid): array
    {
        return $this->all($token, '/attachments', ['parent' => $taskGid, 'opt_fields' => 'name,host,download_url,view_url,size']);
    }

    public function attachment(SecretToken $token, string $attachmentGid): array
    {
        $a = (array) ($this->get($token, "/attachments/{$attachmentGid}", ['opt_fields' => 'name,host,download_url,view_url'])['data'] ?? []);

        return ['name' => (string) ($a['name'] ?? 'attachment'), 'host' => (string) ($a['host'] ?? 'external'), 'download_url' => is_string($a['download_url'] ?? null) ? $a['download_url'] : null, 'view_url' => is_string($a['view_url'] ?? null) ? $a['view_url'] : null];
    }

    public function linksPerCall(): int
    {
        return 1; // Asana's links live for minutes
    }

    public function downloadUrls(SecretToken $token, array $ids): array
    {
        $urls = [];
        foreach ($ids as $id) {
            $urls[$id] = $this->attachment($token, $id)['download_url'];
        }

        return $urls;
    }

    public function download(SecretToken $token, string $url, int $maxBytes): ?string
    {
        return (new AttachmentDownload($this->http, $this->downloadHosts))->get($url, $maxBytes, $token, (string) parse_url($this->baseUrl, PHP_URL_HOST));
    }

    /**
     * Every page of a list endpoint.
     *
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function all(SecretToken $token, string $path, array $query): array
    {
        $items = [];
        $offset = null;
        do {
            $page = $this->get($token, $path, [...$query, 'limit' => '100', ...($offset === null ? [] : ['offset' => $offset])]);
            foreach ((array) ($page['data'] ?? []) as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $offset = is_string($page['next_page']['offset'] ?? null) ? $page['next_page']['offset'] : null;
        } while ($offset !== null && count($items) < 200_000);

        return $items;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function get(SecretToken $token, string $path, array $query): array
    {
        for ($try = 1; ; $try++) {
            try {
                $response = $this->http->baseUrl($this->baseUrl)->withToken($token->reveal())->acceptJson()->timeout($this->timeout)
                    ->withOptions(AttachmentDownload::atMost(self::MAX_ANSWER))->get($path, $query);
            } catch (\Throwable) { // not reported: what an HTTP client throws can quote the request
                throw ImportRefused::asanaUnreachable();
            }
            if ($response->status() === 429 && $try < self::MAX_TRIES) {
                ($this->sleep)($this->wait($response)); // Asana's rate limit: wait as told, then go on

                continue;
            }
            if ($response->status() === 401 || $response->status() === 403) {
                throw ImportRefused::tokenRejected();
            }
            if (! $response->successful()) {
                Log::warning('import.asana_error', ['event' => 'import.asana_error', 'status' => $response->status(), 'path' => preg_replace('/\d{6,}/', '{gid}', $path)]);

                throw ImportRefused::asanaUnreachable();
            }

            return (array) $response->json();
        }
    }

    private function wait(Response $response): int
    {
        $after = (int) ($response->header('Retry-After') ?: 1);

        return max(1, min(self::MAX_WAIT, $after));
    }
}
