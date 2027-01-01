<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\Contracts\MondayApi;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * https://developer.monday.com/api-reference — GraphQL with a pinned API-Version. Errors come as 200
 * with `errors[].extensions.code` too. A log line has the operation and the code, never a message,
 * a variable or the token.
 */
final class HttpMondayApi implements MondayApi
{
    /**
     * No formulas: monday gives at most five of them a query, and only text. The same-named fields of different column types are aliased:
     * their types differ, GraphQL would refuse them.
     */
    private const COLUMNS = 'column_values { id type text column { title }'
        .' ... on StatusValue { label is_done updated_at label_style { color } }'
        .' ... on PeopleValue { persons_and_teams { id kind } }'
        .' ... on TimelineValue { from to }'
        .' ... on DropdownValue { values { label } }'
        .' ... on CheckboxValue { checked }'
        .' ... on DependencyValue { linked_item_ids }'
        .' ... on BoardRelationValue { related: display_value }'
        .' ... on MirrorValue { mirrored: display_value }'
        .' ... on FileValue { files { ... on FileLinkValue { file_id name url } ... on FileDocValue { doc_id: file_id doc_url: url } ... on FileAssetInvalidValue { invalid_id: asset_id invalid_name: name } } } }';

    private const ITEM = 'id name created_at assets { id name } '.self::COLUMNS;

    private const ITEMS = 'cursor items { '.self::ITEM.' group { id title } subitems { '.self::ITEM.' } }';

    private const AUTHOR = 'id text_body created_at creator { id name email } assets { id name }';

    /** Items a page, updates' items a call: less when monday finds the query too complex. */
    private const ITEM_PAGES = [100, 25, 5];

    private const UPDATE_PAGES = [50, 10, 1];

    private const UPDATES = 100;

    private const MAX_ITEMS = 100_000;

    private const MAX_WAIT = 60;

    private const MAX_READ = 50 * 1024 * 1024;

    private const MAX_TRIES = 5;

    private const MAX_ANSWER = 25 * 1024 * 1024;

    /** A small account's whole budget can be less than one page: after this many waits ask for less. */
    private const MAX_BUDGET_WAITS = 2;

    /** @var array<string, int> operation → the page size that worked, so that the next page does not try the larger ones again */
    private array $sizes = [];

    /** Bytes of answers for the board being read: it becomes one snapshot, which has a limit. */
    private int $read = 0;

    public function __construct(
        private readonly Factory $http,
        private readonly string $url,
        private readonly string $version,
        /** @var list<string> */
        private readonly array $downloadHosts,
        /** @var \Closure(int): void */
        private readonly \Closure $sleep,
        private readonly int $timeout = 60,
    ) {}

    public function available(): bool
    {
        return true;
    }

    public function me(SecretToken $token): array
    {
        $me = (array) ($this->query($token, 'Me', 'query Me { me { id name account { name } } }')['me'] ?? []);

        return ['name' => (string) ($me['name'] ?? ''), 'account' => (string) ($me['account']['name'] ?? '')];
    }

    public function boards(SecretToken $token): array
    {
        $boards = [];
        for ($page = 1; $page <= 20; $page++) {
            $some = self::rows($this->query($token, 'Boards', 'query Boards($page: Int!) { boards(limit: 100, page: $page, state: active) { id name type workspace { name } } }', ['page' => $page])['boards'] ?? []);
            foreach ($some as $board) {
                if (($board['type'] ?? 'board') === 'board') {
                    $boards[] = ['id' => (string) $board['id'], 'name' => (string) ($board['name'] ?? ''), 'workspace' => is_string($board['workspace']['name'] ?? null) ? $board['workspace']['name'] : null];
                }
            }
            if (count($some) < 100) {
                break;
            }
        }

        return $boards;
    }

    public function board(SecretToken $token, string $boardId): array
    {
        $this->read = 0;
        $board = self::rows($this->smaller('items', self::ITEM_PAGES, fn (int $limit): array => $this->query($token, 'Board',
            'query Board($ids: [ID!], $limit: Int!) { boards(ids: $ids) { id name description groups { id title } items_page(limit: $limit) { '.self::ITEMS.' } } }',
            ['ids' => [$boardId], 'limit' => $limit]))['boards'] ?? [])[0] ?? throw ImportRefused::mondayUnreachable(); // gone, or not theirs to see
        $items = self::rows($board['items_page']['items'] ?? []);
        $cursor = $board['items_page']['cursor'] ?? null;
        while (is_string($cursor) && $cursor !== '') {
            if (count($items) > self::MAX_ITEMS) {
                throw ImportRefused::tooLarge(); // never a silently shortened import
            }
            $page = (array) ($this->smaller('items', self::ITEM_PAGES, fn (int $limit): array => $this->query($token, 'NextItems',
                'query NextItems($cursor: String!, $limit: Int!) { next_items_page(cursor: $cursor, limit: $limit) { '.self::ITEMS.' } }',
                ['cursor' => $cursor, 'limit' => $limit]))['next_items_page'] ?? []);
            array_push($items, ...self::rows($page['items'] ?? []));
            if (($page['cursor'] ?? null) === $cursor) {
                throw ImportRefused::mondayUnreachable(); // the same page for ever
            }
            $cursor = $page['cursor'] ?? null;
        }

        return [
            'id' => $boardId, 'name' => (string) ($board['name'] ?? ''), 'description' => (string) ($board['description'] ?? ''),
            'groups' => array_map(fn (array $g): string => (string) ($g['title'] ?? ''), self::rows($board['groups'] ?? [])),
            'items' => $items,
        ];
    }

    public function updates(SecretToken $token, array $itemIds): array
    {
        $updates = [];
        $page = 1;
        $left = $itemIds;
        while ($left !== []) {
            $more = [];
            while ($left !== []) {
                $taken = 0;
                $items = self::rows($this->smaller('updates', self::UPDATE_PAGES, function (int $limit) use ($token, $left, $page, &$taken): array {
                    $ids = array_slice($left, 0, $limit);
                    $taken = count($ids);

                    return $this->query($token, 'Updates', 'query Updates($ids: [ID!], $limit: Int!, $page: Int!) { items(ids: $ids, limit: $limit) { id updates(limit: '.self::UPDATES.', page: $page) { '
                        .self::AUTHOR.' replies { '.self::AUTHOR.' } } } }', ['ids' => $ids, 'limit' => $taken, 'page' => $page]);
                })['items'] ?? []);
                $left = array_slice($left, $taken);
                foreach ($items as $item) {
                    $some = self::rows($item['updates'] ?? []);
                    $id = (string) $item['id'];
                    if ($some !== []) {
                        $updates[$id] = [...($updates[$id] ?? []), ...$some];
                    }
                    if (count($some) >= self::UPDATES) {
                        $more[] = $id;
                    }
                }
            }
            $left = $more;
            $page++;
        }

        return $updates;
    }

    public function users(SecretToken $token, array $ids): array
    {
        $users = [];
        foreach (array_chunk($ids, 100) as $some) {
            foreach (self::rows($this->query($token, 'Users', 'query Users($ids: [ID!], $limit: Int!) { users(ids: $ids, limit: $limit, status: [ACTIVE, INACTIVE, PENDING]) { id name email } }', ['ids' => $some, 'limit' => count($some)])['users'] ?? []) as $user) {
                $users[] = ['id' => (string) $user['id'], 'name' => (string) ($user['name'] ?? ''), 'email' => is_string($user['email'] ?? null) && $user['email'] !== '' ? $user['email'] : null];
            }
        }

        return $users;
    }

    public function linksPerCall(): int
    {
        return 25; // a public_url lives for an hour; the calls of a day are counted
    }

    public function downloadUrls(SecretToken $token, array $ids): array
    {
        $this->read = 0;
        $urls = [];
        // One file that is gone (ASSET_UNAVAILABLE) is an error beside the data of the others.
        foreach (self::rows($this->query($token, 'Assets', 'query Assets($ids: [ID!]!) { assets(ids: $ids) { id public_url } }', ['ids' => $ids], partial: true)['assets'] ?? []) as $asset) {
            $urls[(string) $asset['id']] = is_string($asset['public_url'] ?? null) ? $asset['public_url'] : null;
        }

        return $urls;
    }

    public function download(SecretToken $token, string $url, int $maxBytes): ?string
    {
        return (new AttachmentDownload($this->http, $this->downloadHosts))->get($url, $maxBytes); // signed links: the token never goes along
    }

    /**
     * @param  list<int>  $sizes  tried in this order while monday says the query is too complex
     * @param  \Closure(int): array<string, mixed>  $ask
     * @return array<string, mixed>
     */
    private function smaller(string $operation, array $sizes, \Closure $ask): array
    {
        foreach ($sizes as $i => $size) {
            if ($size > ($this->sizes[$operation] ?? PHP_INT_MAX)) {
                continue;
            }
            try {
                $answer = $ask($size);
                $this->sizes[$operation] = $size;

                return $answer;
            } catch (ImportRefused $e) {
                if ($e->errorCode() !== 'import_monday_too_complex' || $i === count($sizes) - 1) {
                    throw $e;
                }
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed> the answer's `data`
     */
    private function query(SecretToken $token, string $operation, string $query, array $variables = [], bool $partial = false): array
    {
        for ($try = 1; ; $try++) {
            try {
                $response = $this->http->withHeaders(['Authorization' => $token->reveal(), 'API-Version' => $this->version])->acceptJson()->timeout($this->timeout)
                    ->withOptions(AttachmentDownload::atMost(self::MAX_ANSWER))->post($this->url, ['operationName' => $operation, 'query' => $query, 'variables' => (object) $variables]);
            } catch (\Throwable) { // not reported: what an HTTP client throws can quote the request
                throw ImportRefused::mondayUnreachable();
            }
            $this->read += strlen($response->body());
            if ($this->read > self::MAX_READ) {
                throw ImportRefused::tooLarge();
            }
            $body = (array) $response->json();
            $errors = self::rows($body['errors'] ?? []);
            $extensions = (array) ($errors[0]['extensions'] ?? []);
            $code = is_string($extensions['code'] ?? null) ? $extensions['code'] : '';
            if ($code === 'DAILY_LIMIT_EXCEEDED') {
                throw ImportRefused::mondayDailyLimit();
            }
            if ($code === 'REQUEST_MAX_COMPLEXITY_EXCEEDED') {
                throw ImportRefused::mondayTooComplex();
            }
            if ($code === 'COMPLEXITY_BUDGET_EXHAUSTED' && $try > self::MAX_BUDGET_WAITS) {
                throw ImportRefused::mondayTooComplex();
            }
            if (($response->status() === 429 || $code === 'COMPLEXITY_BUDGET_EXHAUSTED') && $try < self::MAX_TRIES) {
                ($this->sleep)($this->wait($response, $extensions));

                continue;
            }
            if (in_array($response->status(), [401, 403], true) || $code === 'UserUnauthorizedException') {
                throw ImportRefused::mondayTokenRejected();
            }
            $data = $body['data'] ?? null;
            if (! $response->successful() || ! is_array($data) || ($errors !== [] && ! $partial)) {
                Log::warning('import.monday_error', ['event' => 'import.monday_error', 'status' => $response->status(), 'operation' => $operation, 'code' => preg_replace('/[^A-Za-z_]/', '', mb_substr($code, 0, 60))]);

                throw ImportRefused::mondayUnreachable();
            }

            return $data;
        }
    }

    /** @param  array<string, mixed>  $extensions */
    private function wait(Response $response, array $extensions): int
    {
        $told = $extensions['retry_in_seconds'] ?? $response->header('Retry-After');

        return max(1, min(self::MAX_WAIT, is_numeric($told) ? (int) ceil((float) $told) : 10));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter((array) $value, is_array(...)));
    }
}
