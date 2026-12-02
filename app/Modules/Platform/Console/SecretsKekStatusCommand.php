<?php

declare(strict_types=1);

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Application\Queries\KekStatusQuery;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use Illuminate\Console\Command;

/**
 * ADR-0019: rows per kid per sealed column, and for every kid in the ring whether it may be removed
 * (only with 0 rows in every column). Fails when rows sit on a kid the ring does not have, or on an
 * envelope that is not well-formed, or when the ring itself is not usable. Never prints a secret or key.
 */
final class SecretsKekStatusCommand extends Command
{
    protected $signature = 'secrets:kek-status';

    protected $description = 'Sealed secrets per key-encryption key id, and which old key may be removed (ADR-0019)';

    public function handle(KekStatusQuery $status, SecretSealer $sealer): int
    {
        if (! $sealer->available()) {
            $this->error(self::unavailableMessage($sealer));

            return self::FAILURE;
        }
        $ring = $sealer->keyIds();
        $active = (string) $sealer->activeKeyId();
        $this->line('key ring: '.implode(', ', $ring)."; active: {$active}");

        $totals = [];
        foreach ($status->counts() as $column => $counts) {
            $this->line($column);
            if ($counts === []) {
                $this->line('  (no sealed rows)');
            }
            foreach ($counts as $kid => $rows) {
                $this->line("  {$kid}: {$rows} row(s)");
                $totals[$kid] = ($totals[$kid] ?? 0) + $rows;
            }
        }

        foreach ($ring as $kid) {
            if ((string) $kid === $active) {
                continue;
            }
            $rows = $totals[$kid] ?? 0; // an all-digit kid is an int key in $totals, and the lookup casts the same way
            $rows === 0
                ? $this->info("{$kid} may be removed from the ring: 0 rows in every sealed column (keep it offline until the backups made with it expire).")
                : $this->warn("keep {$kid}: {$rows} row(s) still use it — run secrets:rewrap.");
        }

        $orphans = array_diff_key($totals, array_flip($ring));
        foreach ($orphans as $kid => $rows) {
            $this->error($kid === KekStatusQuery::INVALID
                ? "{$rows} row(s) hold an envelope that is not well-formed."
                : "{$rows} row(s) on {$kid}, which is not in the key ring — they cannot be opened. Put {$kid} back into VENTTASK_TOKEN_KEKS.");
        }

        return $orphans === [] ? self::SUCCESS : self::FAILURE;
    }

    public static function unavailableMessage(SecretSealer $sealer): string
    {
        return $sealer->unavailableReason() === SecretSealer::UNAVAILABLE_LIBRARY
            ? 'The crypto-core library is not loaded (CRYPTO_CORE_LIBRARY, PHP FFI): nothing can be sealed or opened here.'
            : 'The key ring is not usable: check VENTTASK_TOKEN_KEK, VENTTASK_TOKEN_KEKS and VENTTASK_TOKEN_KEK_ACTIVE.';
    }
}
