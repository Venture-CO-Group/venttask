<?php

declare(strict_types=1);

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Application\Actions\RewrapSealedSecrets;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealRefused;
use Illuminate\Console\Command;

/**
 * ADR-0019, runbook docs/runbooks/deploy.md (KEK rotation): re-wraps every sealed secret under the
 * active kid, in batches of 500, printing progress. --dry-run re-wraps and verifies in memory but writes
 * nothing. Safe to stop and run again at any time: it only touches rows not on the active kid yet.
 * It needs the owner role (every workspace), so in production it runs in the one-off `ops` container,
 * not on Horizon (whose workers know only the RLS-bound app role).
 */
final class SecretsRewrapCommand extends Command
{
    protected $signature = 'secrets:rewrap {--dry-run : re-wrap and verify every row without writing}';

    protected $description = 'Re-wrap every sealed secret under the active key-encryption key (ADR-0019)';

    public function handle(RewrapSealedSecrets $rewrap, SecretSealer $sealer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $sealer->available()) {
            $this->error('The key ring is not usable: check VENTTASK_TOKEN_KEK(S) and VENTTASK_TOKEN_KEK_ACTIVE (nothing was changed).');

            return self::FAILURE;
        }
        $this->line(($dryRun ? 'dry run — nothing is written; ' : '').'active kid: '.$sealer->activeKeyId());
        try {
            $result = $rewrap->run($dryRun, fn (string $column, array $tally) => $this->line("  {$column}: {$tally['scanned']} scanned…"));
        } catch (SealRefused) {
            $this->error('The key ring is not usable (nothing was changed).');

            return self::FAILURE;
        }
        $failed = 0;
        foreach ($result as $column => $t) {
            $done = $dryRun ? "{$t['rewrapped']} to rewrap" : "{$t['rewrapped']} rewrapped";
            $this->line("{$column}: {$t['scanned']} scanned, {$t['current']} already current, {$done}, {$t['changed']} changed meanwhile, {$t['failed']} failed");
            $failed += $t['failed'];
        }
        if ($failed > 0) {
            $this->error("{$failed} row(s) did not open and stay on their old kid (ids in the log: secrets.rewrap_failed).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
