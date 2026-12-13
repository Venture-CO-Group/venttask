<?php

declare(strict_types=1);

use App\Modules\Billing\Application\Actions\SyncSeatQuantity;
use App\Modules\Billing\Infrastructure\VentPayBilling;
use App\Modules\Tenancy\Application\Queries\Seats;

/*
 * VentPayBilling resolves SyncSeatQuantity with app() inside changeSeatQuantity on purpose: SyncSeatQuantity
 * needs Seats, Seats needs Billing (the guest allowance) and Billing IS VentPayBilling — constructor injection
 * would make the container recurse. Do not "fix" it into a constructor parameter.
 */
it('keeps the Billing driver free of constructor dependencies that lead back to Billing', function () {
    $types = array_map(fn (ReflectionParameter $p) => (string) $p->getType(), (new ReflectionClass(VentPayBilling::class))->getConstructor()?->getParameters() ?? []);
    expect($types)->not->toContain(SyncSeatQuantity::class)->and($types)->not->toContain(Seats::class);
});
