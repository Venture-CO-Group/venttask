<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/** Another Venture service calling the internal API with a verified ventSSO service token. */
final readonly class ServiceCaller
{
    /** @param  list<string>  $scopes */
    public function __construct(public string $clientId, public array $scopes) {}

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
