<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Queries;

/**
 * Snapshot of every external capability owner and the driver this instance uses for it.
 *
 * mode:   "null" when a Null/Fake driver stands in, "live" when the real client is bound.
 * status: "unknown" until a real health probe exists for the owner — never an error by itself.
 */
final class IntegrationStatusQuery
{
    /** @var array<string, array{module: string, driver_key: string}> */
    private const INTEGRATIONS = [
        'ventsso' => ['module' => 'Accounts', 'driver_key' => 'identity'],
        'ventmail' => ['module' => 'Notifications', 'driver_key' => 'mailer'],
        'ventpay' => ['module' => 'Billing', 'driver_key' => 'billing'],
        'ventsec' => ['module' => 'Files', 'driver_key' => 'malware_scanner'],
        'wasabi' => ['module' => 'Files', 'driver_key' => 'file_storage'],
        // M6.8 G1: Google Drive links (HUMAN-QUEUE H38).
        'google_drive' => ['module' => 'Files', 'driver_key' => 'cloud_drive'],
    ];

    private const NULL_DRIVERS = ['null', 'fake'];

    /**
     * @return array<string, array{module: string, driver: string, live_flag: bool|null, mode: string, status: string}>
     */
    public function handle(): array
    {
        $result = [];

        foreach (self::INTEGRATIONS as $name => $integration) {
            $driver = (string) config('venttask.drivers.'.$integration['driver_key'], 'null');
            $flag = config('venttask.live_flags.'.$name);

            $result[$name] = [
                'module' => $integration['module'],
                'driver' => $driver,
                'live_flag' => $flag === null ? null : (bool) $flag,
                'mode' => in_array($driver, self::NULL_DRIVERS, true) ? 'null' : 'live',
                'status' => 'unknown',
            ];
        }

        return $result;
    }
}
