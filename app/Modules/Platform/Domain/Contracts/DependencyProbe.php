<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * The dependency probes behind GET /health. True = usable. The reason for a failure never leaves the
 * implementation: /health is public (no error message, host or version).
 */
interface DependencyProbe
{
    public function database(): bool;

    public function redis(): bool;

    /** null = search is not wired (SCOUT_DRIVER is not meilisearch): not a component. */
    public function search(): ?bool;

    /** null = no queue workers to watch (QUEUE_CONNECTION is not redis): not a component. */
    public function queue(): ?bool;
}
