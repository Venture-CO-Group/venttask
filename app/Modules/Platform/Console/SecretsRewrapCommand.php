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
    protected $signature = 'secrets:rewrap {--dry-run : re-wrap and verify every row without writing} {--operator= : who runs it, kept in the audit row (default: the OS user)}';

    protected $description = 'Re-wrap every sealed secret under the active key-encryption key (ADR-0019)';

    public function handle(RewrapSealedSecrets $rewrap, SecretSealer $sealer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $sealer->available()) {
            $this->error(SecretsKekStatusCommand::unavailableMessage($sealer).' Nothing was changed.');

            return self::FAILURE;
        }
        $this->line(($dryRun ? 'dry run — nothing is written; ' : '').'active kid: '.$sealer->activeKeyId());
        try {
            $osUser = self::osUser();
            $operator = trim((string) $this->option('operator'));
            $result = $rewrap->run(
                $dryRun,
                fn (string $column, array $tally) => $this->line("  {$column}: {$tally['scanned']} scanned…"),
                ['operator' => mb_substr($operator !== '' ? $operator : $osUser, 0, 120), 'os_user' => $osUser],
            );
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

    private static function osUser(): string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $entry = posix_getpwuid(posix_geteuid());
            if (is_array($entry) && $entry['name'] !== '') {
                return $entry['name'];
            }
        }
        $user = getenv('USER');

        return is_string($user) && $user !== '' ? $user : 'unknown';
    }
}
