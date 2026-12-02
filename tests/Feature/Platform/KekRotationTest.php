<?php

declare(strict_types=1);

use App\Modules\Files\Application\Actions\CloudDriveConnections;
use App\Modules\Import\Application\Actions\AsanaConnection;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealedColumn;
use App\Modules\Platform\Domain\SealedColumns;
use App\Modules\Platform\Domain\Secret;
use App\Modules\Platform\Infrastructure\CryptoCoreSecretSealer;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * ADR-0019: secrets:rewrap moves every sealed secret to the active kid (data key only, aad unchanged,
 * a full open() before the write, one transaction per row, an optimistic WHERE on the old value), and
 * secrets:kek-status counts rows per kid per sealed column. The commands run as the owner role across
 * every workspace, so this test uses its own committed table, registered as the only sealed column, and
 * drops it afterwards (parallel tests' real rows are never touched).
 */
const KEK0 = 'BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwc=';
const KEK1 = 'CQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQkJCQk=';

function useRing(?string $ring, ?string $active): CryptoCoreSecretSealer
{
    config([
        'venttask.crypto.library' => (string) getenv('CRYPTO_CORE_LIBRARY'),
        'venttask.crypto.token_kek' => KEK0,
        'venttask.crypto.token_keks' => $ring,
        'venttask.crypto.token_kek_active' => $active,
    ]);
    $sealer = CryptoCoreSecretSealer::fromConfig();
    app()->instance(SecretSealer::class, $sealer);

    return $sealer;
}

function kekTable(): string
{
    return 'kek_rotation_test_'.strtolower((string) Str::ulid());
}

/** Creates the table, registers it as the only sealed column and seals $count secrets under the current ring. */
function seedSealed(string $table, int $count): array
{
    Schema::connection('pgsql_owner')->create($table, function (Blueprint $t): void {
        $t->ulid('id')->primary();
        $t->string('owner_sub', 64);
        $t->text('secret_sealed')->nullable();
    });
    $registry = new SealedColumns;
    $registry->register(new SealedColumn($table, 'secret_sealed', ['owner_sub'], fn (object $row): string => "venttask:test:{$row->owner_sub}:{$row->id}"));
    app()->instance(SealedColumns::class, $registry);

    $sealer = app(SecretSealer::class);
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $id = (string) Str::ulid();
        DB::connection('pgsql_owner')->table($table)->insert(['id' => $id, 'owner_sub' => "sub-{$i}", 'secret_sealed' => $sealer->seal(new Secret("token-{$i}"), "venttask:test:sub-{$i}:{$id}")]);
        $ids[] = $id;
    }
    DB::connection('pgsql_owner')->table($table)->insert(['id' => (string) Str::ulid(), 'owner_sub' => 'empty', 'secret_sealed' => null]);

    return $ids;
}

function dropKekTable(string $table): void
{
    Schema::connection('pgsql_owner')->dropIfExists($table);
}

it('counts rows per kid, rewraps them all to the active kid, and then says the old kid may go', function () {
    $table = kekTable();
    useRing(null, null);
    try {
        $ids = seedSealed($table, 3);
        expect(runArtisan('secrets:kek-status', 0))->toContain("{$table}.secret_sealed")->toContain('k0: 3');

        useRing('k1:'.KEK1, 'k1');
        $before = DB::connection('pgsql_owner')->table($table)->orderBy('id')->pluck('secret_sealed', 'id')->all();
        expect(runArtisan('secrets:rewrap --dry-run', 0))->toContain('dry run')->toContain('3 to rewrap');
        expect(DB::connection('pgsql_owner')->table($table)->orderBy('id')->pluck('secret_sealed', 'id')->all())->toBe($before);
        expect(runArtisan('secrets:kek-status', 0))->toContain('k0: 3')->toContain('keep k0');

        expect(runArtisan('secrets:rewrap', 0))->toContain('3 rewrapped');
        expect(runArtisan('secrets:kek-status', 0))->toContain('k1: 3')->toContain('k0 may be removed');

        // Every token still opens for its own row, with k1 alone; the ct bytes did not change.
        config(['venttask.crypto.token_kek' => null]);
        $onlyK1 = CryptoCoreSecretSealer::fromConfig();
        expect($onlyK1->keyIds())->toBe(['k1']);
        foreach ($ids as $i => $id) {
            $sealed = (string) DB::connection('pgsql_owner')->table($table)->where('id', $id)->value('secret_sealed');
            expect($onlyK1->keyIdOf($sealed))->toBe('k1')
                ->and($onlyK1->open($sealed, "venttask:test:sub-{$i}:{$id}")->reveal())->toBe("token-{$i}")
                ->and(json_decode((string) base64_decode($sealed), true)['ct'])->toBe(json_decode((string) base64_decode($before[$id]), true)['ct']);
        }

        // Resumable and idempotent: a second run finds nothing to do.
        useRing('k1:'.KEK1, 'k1');
        expect(runArtisan('secrets:rewrap', 0))->toContain('0 rewrapped');
    } finally {
        dropKekTable($table);
    }
});

it('leaves a row that fails to open on its old kid, counts it, logs ids only, and fails the run', function () {
    $table = kekTable();
    useRing(null, null);
    try {
        [$good, $bad] = seedSealed($table, 2);
        // A sealed value copied to another row does not open there (aad), so it cannot be rewrapped.
        $foreign = DB::connection('pgsql_owner')->table($table)->where('id', $good)->value('secret_sealed');
        DB::connection('pgsql_owner')->table($table)->where('id', $bad)->update(['secret_sealed' => $foreign]);
        useRing('k1:'.KEK1, 'k1');
        $logged = [];
        Log::listen(function (MessageLogged $m) use (&$logged): void {
            $logged[] = $m->message.' '.json_encode($m->context);
        });

        expect(runArtisan('secrets:rewrap', 1))->toContain('1 rewrapped')->toContain('1 failed');
        expect(app(SecretSealer::class)->keyIdOf((string) DB::connection('pgsql_owner')->table($table)->where('id', $bad)->value('secret_sealed')))->toBe('k0')
            ->and(app(SecretSealer::class)->keyIdOf((string) DB::connection('pgsql_owner')->table($table)->where('id', $good)->value('secret_sealed')))->toBe('k1');
        $all = implode("\n", $logged);
        expect($all)->toContain('secrets.rewrap_failed')->toContain($bad)->not->toContain('token-')->not->toContain(KEK0)->not->toContain(KEK1)->not->toContain($foreign);
        expect(runArtisan('secrets:kek-status', 0))->toContain('k0: 1')->toContain('keep k0');
    } finally {
        dropKekTable($table);
    }
});

it('skips a row changed during the rewrap (optimistic WHERE) and the next run picks it up', function () {
    $table = kekTable();
    useRing(null, null);
    try {
        [$id] = seedSealed($table, 1);
        $real = useRing('k1:'.KEK1, 'k1');
        // The row is re-sealed (e.g. a reconnect) between the read and the write of the rewrap.
        $racing = new class($real, $table, $id) implements SecretSealer
        {
            public function __construct(private SecretSealer $inner, private string $table, private string $id) {}

            public function available(): bool
            {
                return $this->inner->available();
            }

            public function seal(Secret $secret, string $aad): string
            {
                return $this->inner->seal($secret, $aad);
            }

            public function open(string $sealed, string $aad): Secret
            {
                return $this->inner->open($sealed, $aad);
            }

            public function needsRewrap(string $sealed): bool
            {
                return $this->inner->needsRewrap($sealed);
            }

            public function rewrap(string $sealed, string $aad): string
            {
                $rewrapped = $this->inner->rewrap($sealed, $aad);
                DB::connection('pgsql_owner')->table($this->table)->where('id', $this->id)->update(['secret_sealed' => base64_encode('{"v":1,"dek":"x","ct":"y"}')]);

                return $rewrapped;
            }

            public function keyIdOf(string $sealed): ?string
            {
                return $this->inner->keyIdOf($sealed);
            }

            public function activeKeyId(): ?string
            {
                return $this->inner->activeKeyId();
            }

            public function keyIds(): array
            {
                return $this->inner->keyIds();
            }
        };
        app()->instance(SecretSealer::class, $racing);
        expect(runArtisan('secrets:rewrap', 0))->toContain('1 changed meanwhile')->toContain('0 rewrapped');
        expect(DB::connection('pgsql_owner')->table($table)->where('id', $id)->value('secret_sealed'))->toBe(base64_encode('{"v":1,"dek":"x","ct":"y"}'));
    } finally {
        dropKekTable($table);
    }
});

it('fails the status when rows sit on a kid the ring no longer has, or when the ring is not usable', function () {
    $table = kekTable();
    useRing(null, null);
    try {
        seedSealed($table, 2);
        config(['venttask.crypto.token_kek' => null]);
        useRingWithoutLegacy('k1:'.KEK1, 'k1');
        expect(runArtisan('secrets:kek-status', 1))->toContain('k0: 2')->toContain('not in the key ring');
        useRingWithoutLegacy('k1:'.KEK1, 'k2');
        expect(runArtisan('secrets:kek-status', 1))->toContain('key ring is not usable');
        expect(runArtisan('secrets:rewrap', 1))->toContain('key ring is not usable');
    } finally {
        dropKekTable($table);
    }
});

it('never calls an all-digit active kid removable (security review S1)', function () {
    $table = kekTable();
    useRing(null, null);
    try {
        seedSealed($table, 1);
        useRing('123:'.KEK1, '123');
        $before = runArtisan('secrets:kek-status', 0);
        expect($before)->toContain('keep k0')->not->toContain('123 may be removed');
        expect(runArtisan('secrets:rewrap', 0))->toContain('1 rewrapped');
        expect(runArtisan('secrets:kek-status', 0))->toContain('123: 1')->toContain('k0 may be removed')->not->toContain('123 may be removed');
    } finally {
        dropKekTable($table);
    }
});

it('registers the sealed columns of the modules with the aad their owners seal with', function () {
    $columns = collect(app(SealedColumns::class)->all())->keyBy(fn (SealedColumn $c): string => $c->name());
    expect($columns->keys()->sort()->values()->all())->toBe(['import_runs.token_sealed', 'oauth_connections.refresh_token_sealed'])
        ->and($columns['oauth_connections.refresh_token_sealed']->aadFor((object) ['id' => '01ID', 'provider' => 'google', 'sub' => 'sub-a']))
        ->toBe(CloudDriveConnections::aad('google', 'sub-a', '01ID'))
        ->and($columns['import_runs.token_sealed']->aadFor((object) ['id' => '01RUN', 'workspace_id' => '01WS']))->toBe(AsanaConnection::aadFor('01WS', '01RUN'))
        ->and(AsanaConnection::aadFor('01WS', '01RUN'))->toBe('venttask:import:01WS:01RUN');
});

function useRingWithoutLegacy(string $ring, string $active): void
{
    config(['venttask.crypto.token_kek' => null, 'venttask.crypto.token_keks' => $ring, 'venttask.crypto.token_kek_active' => $active]);
    app()->instance(SecretSealer::class, CryptoCoreSecretSealer::fromConfig());
}

/** Runs a command, asserts its exit code, and returns everything it printed. */
function runArtisan(string $command, int $exitCode): string
{
    $code = Artisan::call($command);
    $output = Artisan::output();
    expect($code)->toBe($exitCode, $output);

    return $output;
}
