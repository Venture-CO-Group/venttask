<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\RichText;

/*
 * Rich text is Tiptap JSON checked against an allowlist on the server (CLAUDE.md: no raw HTML,
 * ever). What survives is rendered node by node on the client — never as HTML.
 */
function doc(array ...$blocks): array
{
    return ['type' => 'doc', 'content' => $blocks];
}
function para(array ...$inline): array
{
    return ['type' => 'paragraph', 'content' => $inline];
}
function text(string $text, array $marks = []): array
{
    return ['type' => 'text', 'text' => $text] + ($marks ? ['marks' => $marks] : []);
}

describe('RichText (Tiptap JSON allowlist)', function () {
    it('keeps the allowed structure and gives the plain text and the mentions', function () {
        $in = doc(
            para(text('Ship '), text('today', [['type' => 'bold']]), text(' with '), ['type' => 'mention', 'attrs' => ['id' => 'sub-anna', 'label' => 'Anna']]),
            ['type' => 'taskList', 'content' => [['type' => 'taskItem', 'attrs' => ['checked' => true], 'content' => [para(text('copy'))]]]],
            ['type' => 'codeBlock', 'content' => [text('npm run build')]],
        );
        $out = RichText::clean($in);

        expect($out->document)->toBe($in)
            ->and($out->text)->toBe("Ship today with @Anna\ncopy\nnpm run build")
            ->and($out->mentions)->toBe(['sub-anna']);
    });

    it('drops what it does not know about attributes, and links that are not http(s) or mailto', function () {
        $out = RichText::clean(doc(para(
            text('a', [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)', 'onclick' => 'x']]]),
            text('b', [['type' => 'link', 'attrs' => ['href' => 'https://ventureco.app', 'target' => '_top', 'class' => 'evil']]]),
        ), ['type' => 'paragraph', 'attrs' => ['style' => 'color:red'], 'content' => [text('c')]]));

        expect($out->document['content'][0]['content'][0])->toBe(text('a'))
            ->and($out->document['content'][0]['content'][1]['marks'])->toBe([['type' => 'link', 'attrs' => ['href' => 'https://ventureco.app']]])
            ->and($out->document['content'][1])->toBe(para(text('c')));
    });

    it('refuses anything that is not on the list — HTML, images, iframes, unknown marks', function (array $doc) {
        expect(fn () => RichText::clean($doc))->toThrow(InvalidRichText::class);
    })->with([
        'raw html node' => [doc(['type' => 'html', 'content' => '<script>alert(1)</script>'])],
        'image' => [doc(['type' => 'image', 'attrs' => ['src' => 'https://x/y.png']])],
        'iframe' => [doc(['type' => 'iframe', 'attrs' => ['src' => 'https://x']])],
        'unknown mark' => [doc(para(text('x', [['type' => 'textStyle', 'attrs' => ['color' => 'red']]])))],
        'not a doc' => [['type' => 'paragraph']],
        'text with children' => [doc(para(['type' => 'text', 'text' => 'x', 'content' => [text('y')]]))],
    ]);

    it('refuses an empty message and oversized ones', function () {
        expect(fn () => RichText::clean(doc(para())))->toThrow(InvalidRichText::class)
            ->and(fn () => RichText::clean(doc(para(text(str_repeat('x', 20001))))))->toThrow(InvalidRichText::class);
        $deep = para(text('x'));
        for ($i = 0; $i < 30; $i++) {
            $deep = ['type' => 'blockquote', 'content' => [$deep]];
        }
        expect(fn () => RichText::clean(doc($deep)))->toThrow(InvalidRichText::class);
    });

    it('turns a mention of someone outside the allowed people into plain text', function () {
        $out = RichText::clean(doc(para(['type' => 'mention', 'attrs' => ['id' => 'sub-stranger', 'label' => 'Eve']])), ['sub-anna']);

        expect($out->document)->toBe(doc(para(text('@Eve'))))->and($out->mentions)->toBe([]);
    });
    // M6.2 T9 (Figma 139:20343): a task link keeps only its id and workspace — never a title, which
    // would leak to a reader who may not see the task (rules 1, 2). The chip is resolved per viewer.
    it('keeps a taskRef with only id and workspace, and lists the linked tasks', function () {
        $id = '01JTASKAAAAAAAAAAAAAAAAAAA';
        $ws = '01JWSAAAAAAAAAAAAAAAAAAAAA';
        $out = RichText::clean(doc(para(text('Depends on '), ['type' => 'taskRef', 'attrs' => ['id' => $id, 'workspace' => $ws, 'title' => 'Secret plan', 'label' => 'x']])), null, false, $ws);

        expect($out->document)->toBe(doc(para(text('Depends on '), ['type' => 'taskRef', 'attrs' => ['id' => $id, 'workspace' => $ws]])))
            ->and($out->text)->toBe('Depends on')
            ->and($out->taskRefs)->toBe([$id]);
    });

    it('lets a document of only a task link through, and drops links to another workspace or malformed ones', function () {
        $ws = '01JWSAAAAAAAAAAAAAAAAAAAAA';
        $only = RichText::clean(doc(para(['type' => 'taskRef', 'attrs' => ['id' => '01JTASKAAAAAAAAAAAAAAAAAAA', 'workspace' => $ws]])), null, false, $ws);
        expect($only->taskRefs)->toBe(['01JTASKAAAAAAAAAAAAAAAAAAA']);

        $out = RichText::clean(doc(para(
            text('a'),
            ['type' => 'taskRef', 'attrs' => ['id' => '01JTASKBBBBBBBBBBBBBBBBBBB', 'workspace' => '01JWSXTHERAAAAAAAAAAAAAAAA']],
            ['type' => 'taskRef', 'attrs' => ['id' => '<script>', 'workspace' => $ws]],
            ['type' => 'taskRef', 'attrs' => ['workspace' => $ws]],
            ['type' => 'taskRef', 'attrs' => ['id' => '01JTASKCCCCCCCCCCCCCCCCCCC', 'workspace' => $ws], 'content' => [text('x')]],
        )), null, false, $ws);
        expect($out->document)->toBe(doc(para(text('a'))))->and($out->taskRefs)->toBe([]);
    });

    it('keeps a well-formed taskRef as it is when no workspace is given (re-cleaning a stored document)', function () {
        $node = ['type' => 'taskRef', 'attrs' => ['id' => '01JTASKAAAAAAAAAAAAAAAAAAA', 'workspace' => '01JWSAAAAAAAAAAAAAAAAAAAAA']];
        expect(RichText::clean(doc(para(text('x'), $node)))->document)->toBe(doc(para(text('x'), $node)));
    });
});
