<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Contracts\Container\Container;

/** spec 18 (H33): everything ventTask holds about a person, one section per module. */
final class PersonalDataExport
{
    public function __construct(private readonly Container $container) {}

    /** @return array<string, mixed> */
    public function for(string $sub): array
    {
        $export = ['format' => 'venttask-personal-data/1', 'generated_at' => now()->toIso8601String()];
        /** @var iterable<PersonalDataSource> $sources */
        $sources = $this->container->tagged('personal-data');
        foreach ($sources as $source) {
            $export[$source->section()] = $source->for($sub);
        }

        return $export;
    }
}
