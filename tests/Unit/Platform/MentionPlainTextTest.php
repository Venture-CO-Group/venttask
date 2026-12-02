<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\MentionRelabel;

/* M7.13 (ADR-0026): a description leaving its workspace keeps no person id, no task id, no unknown name. */

it('turns mentions into words — the name only for someone kept — and task links and cards into "#"', function () {
    $doc = ['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Ask '],
            ['type' => 'mention', 'attrs' => ['id' => 'sub-a', 'label' => 'Anna']],
            ['type' => 'text', 'text' => ' and '],
            ['type' => 'mention', 'attrs' => ['id' => 'sub-b', 'label' => 'Bence']],
            ['type' => 'text', 'text' => ' about '],
            ['type' => 'taskRef', 'attrs' => ['id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'workspace' => '01JBBBBBBBBBBBBBBBBBBBBBBB']],
        ]],
        ['type' => 'taskCard', 'attrs' => ['id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'workspace' => '01JBBBBBBBBBBBBBBBBBBBBBBB']],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'bold', 'marks' => [['type' => 'bold']]], ['type' => 'text', 'text' => ' plain']]],
    ]];

    $out = MentionRelabel::toPlainText($doc, fn (string $sub): bool => $sub === 'sub-b');

    expect($out['content'][0]['content'])->toBe([['type' => 'text', 'text' => 'Ask @ and @Bence about #']])
        ->and($out['content'][1])->toBe(['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '#']]])
        ->and($out['content'][2]['content'])->toHaveCount(2)
        ->and(json_encode($out))->not->toContain('sub-a')->not->toContain('Anna')->not->toContain('01JAAAA')->not->toContain('01JBBBB');
});

it('leaves mentions as they are without a rule (the read phase), but still drops the task links', function () {
    $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
        ['type' => 'mention', 'attrs' => ['id' => 'sub-a', 'label' => 'Anna']],
        ['type' => 'taskRef', 'attrs' => ['id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'workspace' => '01JBBBBBBBBBBBBBBBBBBBBBBB']],
    ]]]];

    expect(MentionRelabel::toPlainText($doc, null)['content'][0]['content'])
        ->toBe([['type' => 'mention', 'attrs' => ['id' => 'sub-a', 'label' => 'Anna']], ['type' => 'text', 'text' => '#']]);
});
