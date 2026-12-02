<?php

declare(strict_types=1);

namespace App\Modules\Search\Domain\Contracts;

/**
 * The search engine behind ⌘K (spec 7.6): Meilisearch, or nothing (Null) where it is not wanted.
 * Documents carry who may find them; search() asks only with a token that filters on that, so a
 * private hit never leaves the engine — and the caller still checks every hit against the database.
 */
interface SearchIndex
{
    public const TASKS = 'tasks';

    public const PROJECTS = 'projects';

    /** M6.6: project docs and posts (one index; private with their project). */
    public const DOCS = 'docs';

    /** Creates the indexes and their settings (idempotent). */
    public function configure(): void;

    /** @param  list<array<string, mixed>>  $documents  each with an `id` */
    public function upsert(string $index, array $documents): void;

    /** @param  list<string>  $ids */
    public function delete(string $index, array $ids): void;

    /** M6.12: every document of one workspace, in every index (the purge of a deleted workspace). */
    public function deleteWorkspace(string $workspaceId): void;

    /**
     * @param  array<string, string>  $roles  workspace id => my role there (computed by the server)
     * @return array{tasks: list<array<string, mixed>>, projects: list<array<string, mixed>>, docs: list<array<string, mixed>>}
     */
    public function search(string $sub, array $roles, string $query, int $limit): array;
}
