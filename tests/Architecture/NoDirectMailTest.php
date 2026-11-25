<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

uses(TestCase::class);

// Rule 3 / venture-platform: every e-mail goes through ventMail via the Mailer contract.

arch('no Laravel mail stack in app/')
    ->expect('App')
    ->not->toUse([
        'Illuminate\Support\Facades\Mail',
        'Illuminate\Mail',
        'Illuminate\Contracts\Mail',
        'Illuminate\Notifications\Messages\MailMessage',
        'Symfony\Component\Mailer',
        'PHPMailer',
    ]);

it('has no Mail::send, mail() or SMTP reference anywhere under app/', function () {
    $offenders = [];
    $finder = (new Finder)->files()->in(dirname(__DIR__, 2).'/app')->name('*.php');

    foreach ($finder as $file) {
        $source = $file->getContents();
        if (preg_match('/\bMail::|\bmail\s*\(|smtp|MAIL_HOST|MAIL_MAILER/i', $source) === 1) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('configures no SMTP or sendmail transport', function () {
    $mailers = config('mail.mailers', []);
    $transports = array_column($mailers, 'transport');

    expect($transports)->not->toContain('smtp')
        ->and($transports)->not->toContain('sendmail')
        ->and(config('mail.default'))->toBeIn(['log', 'array']);

    $raw = (string) file_get_contents(dirname(__DIR__, 2).'/config/mail.php');
    expect(preg_match('/[\'"]smtp[\'"]|MAIL_HOST|MAIL_PASSWORD/', $raw))->toBe(0);
});

it('ships no SMTP settings in .env.example', function () {
    $env = (string) file_get_contents(dirname(__DIR__, 2).'/.env.example');

    expect(preg_match('/^MAIL_(HOST|PORT|USERNAME|PASSWORD|SCHEME)=/m', $env))->toBe(0);
});
