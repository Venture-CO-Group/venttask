<?php

declare(strict_types=1);

/*
 * The production image is built once in CI, without the box's Reverb key: the page hands the
 * (public) key to the client at runtime instead of baking it into the bundle.
 */
it('hands the Reverb app key to the page at runtime', function () {
    config(['broadcasting.connections.reverb.key' => 'public-key-123']);

    expect($this->get('/offline/en')->getContent())->toContain('<meta name="venttask-reverb-key" content="public-key-123">');
});

it('names no key when broadcasting has none', function () {
    config(['broadcasting.connections.reverb.key' => null]);

    expect($this->get('/offline/en')->getContent())->not->toContain('venttask-reverb-key');
});
