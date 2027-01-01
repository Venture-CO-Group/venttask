<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Import\Infrastructure\HttpMondayApi;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * M8.1.2: a small monday.com at the HTTP level, answering by GraphQL operation name. One board, two
 * pages of items, a subitem, updates with a reply, files, a dependency and two people.
 */
final class FakeMonday
{
    public const TOKEN = 'eyJhbGciOiJIUzI1NiJ9.monday-test-token.c2lnbmF0dXJl';

    public const URL = 'https://api.monday.com/v2';

    public const FILES = 'files-monday-com.s3.amazonaws.com';

    /** @var list<string> the operations asked, in order */
    public array $asked = [];

    /** @var list<int> */
    public array $waits = [];

    /** @var array<string, list<mixed>> answers that come first, by operation */
    public array $first = [];

    /** @var array<string, mixed> laid over the first item */
    public array $hero = [];

    public function __construct(private readonly string $memberEmail) {}

    public function api(): HttpMondayApi
    {
        return new HttpMondayApi(app(Factory::class), self::URL, '2026-10', [self::FILES], function (int $s): void {
            $this->waits[] = $s;
        });
    }

    public function start(): void
    {
        Http::fake([
            'api.monday.com/v2' => function (Request $request) {
                $operation = (string) ($request['operationName'] ?? '');
                $this->asked[] = $operation;
                if (($this->first[$operation] ?? []) !== []) {
                    $first = array_shift($this->first[$operation]);

                    return $first instanceof \Closure ? $first() : $first;
                }

                return Http::response(['data' => $this->answer($operation, (array) $request['variables'])]);
            },
            self::FILES.'/*' => Http::response('%PDF-1.4 brief', 200, ['Content-Length' => '14']),
        ]);
    }

    /** @param  array<string, mixed>  $variables */
    private function answer(string $operation, array $variables): mixed
    {
        return match ($operation) {
            'Me' => ['me' => ['id' => '71', 'name' => 'Tamás', 'account' => ['name' => 'Venture']]],
            'Boards' => ['boards' => (int) $variables['page'] > 1 ? [] : [
                ['id' => '9001', 'name' => 'Launch', 'type' => 'board', 'workspace' => ['name' => 'Ops']],
                ['id' => '9002', 'name' => 'Subitems of Launch', 'type' => 'sub_items_board', 'workspace' => null],
            ]],
            'Board' => ['boards' => [['id' => '9001', 'name' => 'Launch', 'description' => 'Spring launch', 'groups' => [['id' => 'g1', 'title' => 'To do'], ['id' => 'g2', 'title' => 'Empty group']],
                'items_page' => ['cursor' => 'CUR', 'items' => [[...$this->hero(), ...$this->hero]]]]]],
            'NextItems' => ['next_items_page' => ['cursor' => null, 'items' => [$this->audit()]]],
            'Updates' => ['items' => array_values(array_filter([
                ['id' => '501', 'updates' => [
                    ['id' => 'u1', 'text_body' => "Looks good\nShip it", 'created_at' => '2026-03-01T10:00:00Z', 'creator' => ['id' => '71', 'name' => 'Member', 'email' => $this->memberEmail],
                        'replies' => [['id' => 'r1', 'text_body' => 'Agreed', 'created_at' => '2026-03-02T10:00:00Z', 'creator' => ['id' => '72', 'name' => 'Kata Külső', 'email' => 'kata@agency.test']]]],
                    ['id' => 'u2', 'text_body' => '', 'created_at' => '2026-03-03T10:00:00Z', 'creator' => null, 'replies' => []],
                ]],
                ['id' => '502', 'updates' => []], ['id' => '503', 'updates' => []],
            ], fn (array $i): bool => in_array($i['id'], (array) $variables['ids'], true)))],
            'Users' => ['users' => [['id' => '71', 'name' => 'Member', 'email' => $this->memberEmail], ['id' => '72', 'name' => 'Kata Külső', 'email' => 'kata@agency.test']]],
            'Assets' => ['assets' => array_map(fn ($id): array => ['id' => (string) $id, 'public_url' => 'https://'.self::FILES."/{$id}.pdf?sig=1"], (array) $variables['ids'])],
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function hero(): array
    {
        return ['id' => '501', 'name' => 'Hero copy', 'created_at' => '2026-02-01T08:00:00Z', 'group' => ['id' => 'g1', 'title' => 'To do'],
            'assets' => [['id' => '801', 'name' => 'brief.pdf']],
            'column_values' => [
                self::column('people', 'Owner', 'Member, Kata Külső', ['persons_and_teams' => [['id' => '71', 'kind' => 'person'], ['id' => '72', 'kind' => 'person'], ['id' => '5', 'kind' => 'team']]]),
                self::column('status', 'Status', 'Working on it', ['label' => 'Working on it', 'is_done' => false, 'updated_at' => '2026-02-02T08:00:00Z', 'label_style' => ['color' => '#fdab3d']]),
                self::column('status', 'Priority', 'High', ['label' => 'High', 'is_done' => false, 'updated_at' => null, 'label_style' => ['color' => '#e2445c']]),
                self::column('timeline', 'Timeline', '2026-03-01 - 2026-03-05', ['from' => '2026-03-01T00:00:00Z', 'to' => '2026-03-05T00:00:00Z']),
                self::column('numbers', 'Budget', '1500'),
                self::column('dropdown', 'Channels', 'Web, Mail', ['values' => [['label' => 'Web'], ['label' => 'Mail']]]),
                self::column('checkbox', 'Approved', 'v', ['checked' => true]),
                self::column('dependency', 'Depends on', null, ['linked_item_ids' => ['502']]),
                self::column('tags', 'Tags', 'launch, web'),
                self::column('mirror', 'Client', null, ['mirrored' => 'Acme']),
                self::column('file', 'Files', null, ['files' => [[], ['file_id' => 'f2', 'name' => 'Plan', 'url' => 'https://docs.google.com/document/d/xyz'], ['file_id' => 'f3', 'name' => 'Bad', 'url' => 'javascript:alert(1)']]]),
            ],
            'subitems' => [['id' => '503', 'name' => 'Draft', 'created_at' => '2026-02-01T09:00:00Z', 'assets' => [], 'column_values' => [
                self::column('status', 'Status', 'Kész', ['label' => 'Kész', 'is_done' => true, 'updated_at' => '2026-02-10T08:00:00Z', 'label_style' => ['color' => '#00c875']]),
            ]]]];
    }

    /** @return array<string, mixed> */
    private function audit(): array
    {
        return ['id' => '502', 'name' => 'SEO audit', 'created_at' => '2026-02-03T08:00:00Z', 'group' => ['id' => 'g1', 'title' => 'To do'], 'assets' => [], 'subitems' => [], 'column_values' => [
            self::column('status', 'Status', 'Shipped', ['label' => 'Shipped', 'is_done' => true, 'updated_at' => '2026-02-20T08:00:00Z', 'label_style' => ['color' => '#00c875']]),
        ]];
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    public static function column(string $type, string $title, ?string $text, array $more = []): array
    {
        return ['id' => mb_strtolower($title), 'type' => $type, 'text' => $text, 'column' => ['title' => $title], ...$more];
    }
}
