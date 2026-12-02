<?php

declare(strict_types=1);

use App\Modules\Tasks\Domain\ClaudeProjectUrl;

/* M7.14: the address and label rules on their own (the feature test covers them through the API). */
const CPU_URL = 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10';

it('accepts the one address shape', function () {
    expect(ClaudeProjectUrl::valid(CPU_URL))->toBeTrue();
});

it('refuses a trailing newline (\\z, not $) and anything not a string', function () {
    expect(ClaudeProjectUrl::valid(CPU_URL."\n"))->toBeFalse()
        ->and(ClaudeProjectUrl::valid(CPU_URL."\r\n"))->toBeFalse()
        ->and(ClaudeProjectUrl::valid("\n".CPU_URL))->toBeFalse()
        ->and(ClaudeProjectUrl::valid(null))->toBeFalse()
        ->and(ClaudeProjectUrl::valid([CPU_URL]))->toBeFalse();
});

it('takes plain labels and emoji ZWJ sequences, refuses bidi, invisible and tag characters', function () {
    expect(ClaudeProjectUrl::validLabel('Launch research'))->toBeTrue()
        ->and(ClaudeProjectUrl::validLabel("Team \u{1F469}\u{200D}\u{1F4BB}"))->toBeTrue()
        ->and(ClaudeProjectUrl::validLabel(str_repeat('é', 120)))->toBeTrue()
        ->and(ClaudeProjectUrl::validLabel(str_repeat('é', 121)))->toBeFalse()
        ->and(ClaudeProjectUrl::validLabel("a\u{202E}b"))->toBeFalse()
        ->and(ClaudeProjectUrl::validLabel("a\u{E0041}"))->toBeFalse()
        ->and(ClaudeProjectUrl::validLabel("a\u{200B}b"))->toBeFalse()
        ->and(ClaudeProjectUrl::validLabel("a\nb"))->toBeFalse();
});
