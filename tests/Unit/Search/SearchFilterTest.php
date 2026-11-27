<?php

declare(strict_types=1);

use App\Modules\Search\Domain\SearchFilter;

// M2.5: the token's filters say the same as ADR-0003, per role, and quote what they carry.
it('filters tasks per role', function () {
    expect(SearchFilter::tasks('sub-a', ['W1' => 'owner', 'W2' => 'member', 'W3' => 'guest']))->toBe(
        '(workspace_id IN ["W1"] AND (in_project = true OR readers = "sub-a")) OR (workspace_id IN ["W2"] AND (open = true OR readers = "sub-a")) OR (workspace_id IN ["W3"] AND readers = "sub-a")'
    );
});

it('filters projects per role, and matches nothing without memberships', function () {
    expect(SearchFilter::projects('s', ['W1' => 'admin', 'W2' => 'admin']))->toBe('(workspace_id IN ["W1", "W2"])')
        ->and(SearchFilter::projects('s', []))->toBe('workspace_id = "-"')
        ->and(SearchFilter::tasks('a"b', ['W' => 'guest']))->toBe('(workspace_id IN ["W"] AND readers = "a\\"b")');
});
