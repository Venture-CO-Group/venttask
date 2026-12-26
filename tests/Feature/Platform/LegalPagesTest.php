<?php

declare(strict_types=1);

/*
 * The terms, the privacy notice and the DPA (/legal/{doc}/{locale}): server-rendered from
 * resources/legal, without raw HTML, with their own small stylesheet (no landing any more).
 */
it('serves the terms, the privacy notice and the DPA, without raw HTML', function (string $doc, string $locale, string $heading) {
    $html = (string) $this->get("/legal/{$doc}/{$locale}")->assertOk()->getContent();
    expect($html)->toContain($heading)->not->toContain('<script>alert');
})->with([
    ['terms', 'hu', 'Általános Szerződési Feltételek'],
    ['privacy', 'en', 'ventTask'],
    ['dpa', 'de', 'ventTask'],
]);

it('states the AI assistant and the public form terms in every legal text (H45, H58)', function (string $doc, string $locale, array $phrases) {
    $html = (string) $this->get("/legal/{$doc}/{$locale}")->assertOk()->getContent();
    foreach ($phrases as $phrase) {
        expect($html)->toContain($phrase);
    }
})->with([
    ['privacy', 'hu', ['Az AI-asszisztens (Claude)', 'Nyilvános űrlapok beküldői', '12 hónappal', '13 hónap', 'Anthropic, PBC']],
    ['privacy', 'en', ['The AI assistant (Claude)', 'People who submit public forms', '12 months', '13 months', 'Anthropic, PBC']],
    ['terms', 'hu', ['Az AI-asszisztens', 'Nyilvános űrlap']],
    ['terms', 'en', ['The AI assistant', 'Public forms']],
    ['dpa', 'hu', ['AI-asszisztens', 'Nyilvános űrlapok', 'Anthropic, PBC']],
    ['dpa', 'es', ['AI assistant', 'Public forms', 'Anthropic, PBC']],
]);

it('links the brand to the app, not to a language landing', function () {
    $html = (string) $this->get('/legal/terms/en')->assertOk()->getContent();

    expect($html)->toContain('<a class="brand" href="'.url('/').'">')->not->toContain(url('/en').'"');
});
