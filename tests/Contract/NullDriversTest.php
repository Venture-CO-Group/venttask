<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Infrastructure\FakeIdentityDirectory;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Infrastructure\NullMailer;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use App\Modules\Tasks\Infrastructure\Assistant\NullClaudeAssistant;
use Illuminate\Support\Facades\Log;

it('resolves every contract to its Null or Fake driver when nothing is live', function () {
    expect(app(IdentityDirectory::class))->toBeInstanceOf(FakeIdentityDirectory::class)
        ->and(app(Mailer::class))->toBeInstanceOf(NullMailer::class)
        ->and(app(Billing::class)->entitlementsFor('01JTEST')->enabled('custom_fields.enabled'))->toBeTrue()
        ->and(app(MalwareScanner::class)->scan('any/key'))->toBe(ScanStatus::Unscanned)
        ->and(app(ClaudeAssistant::class))->toBeInstanceOf(NullClaudeAssistant::class);
});

it('keeps a user in several workspaces with different roles', function () {
    $directory = new FakeIdentityDirectory;
    $venture = $directory->createOrganization('sub-tamas', 'Venture Co Group', 'hu');
    $dosta = $directory->createOrganization('sub-kata', 'Dosta Sas', 'hu');
    $invitation = $directory->invite($dosta, 'tamas@example.test', 'member', 'hu', 'sub-kata');
    $directory->acceptInvitation($dosta, $invitation, 'sub-tamas');

    expect($directory->membershipsFor('sub-tamas'))->toEqualCanonicalizing([
        ['org_id' => $venture, 'name' => 'Venture Co Group', 'role' => 'owner'],
        ['org_id' => $dosta, 'name' => 'Dosta Sas', 'role' => 'member'],
    ]);
});

it('sends a mail only once per idempotency key', function () {
    $mailer = new NullMailer;
    $mailer->send('invitation', 'a@example.test', 'de', [], 'notify:1:2:email');
    $mailer->send('invitation', 'a@example.test', 'de', [], 'notify:1:2:email');

    expect($mailer->sent)->toHaveCount(1);
});

it('downloads files only as attachments', function () {
    $storage = app(FileStorage::class);
    $upload = $storage->presignUpload('ws/task/file', 'application/pdf', 1024);
    $storage->arrive('ws/task/file'); // the browser's PUT reached the (fake) storage

    expect($upload->expiresAt > new DateTimeImmutable)->toBeTrue()
        ->and($storage->presignDownload('ws/task/file', 'offer.pdf', 300))->toContain('disposition=attachment');
});

it('never allows preview or download of an infected file', function () {
    expect(ScanStatus::Infected->allowsDownload())->toBeFalse()
        ->and(ScanStatus::Unscanned->allowsPreview())->toBeFalse()
        ->and(ScanStatus::Clean->allowsPreview())->toBeTrue();
});

it('NullMailer logs and never throws', function () {
    Log::spy();

    (new NullMailer)->send('welcome', 'a@example.test', 'hu', ['name' => 'Ada'], 'welcome:sub-1');

    Log::shouldHaveReceived('info')->withArgs(fn ($m, $c) => $m === 'mail.null_driver' && ! str_contains(json_encode($c), 'a@example.test'))->once();
});
