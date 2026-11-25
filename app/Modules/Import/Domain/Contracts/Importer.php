<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Contracts;

interface Importer
{
    public function source(): string;

    /**
     * @param  array<string, mixed>  $input
     * @return array{format: string, encoding: string|null, rows: int, warnings: list<string>}
     */
    public function detect(array $input): array;

    /**
     * @param  array<string, mixed>  $input
     * @return array{columns: list<string>, sample: list<array<string, mixed>>}
     */
    public function preview(array $input, int $limit = 20): array;

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $mapping
     * @return array{projects: int, tasks: int, subtasks: int, people: int, fields: int}
     */
    public function plan(array $input, array $mapping): array;

    /**
     * @param  array<string, mixed>  $mapping
     */
    public function run(string $importRunId, array $mapping): void;
}
