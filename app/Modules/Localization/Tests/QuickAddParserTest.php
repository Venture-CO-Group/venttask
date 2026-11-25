<?php

declare(strict_types=1);

describe('QuickAddParser — M1.4', function () {
    foreach (['en', 'hu', 'de', 'ru', 'es'] as $locale) {
        it("parses relative dates, weekdays and month dates in {$locale} (≥ 25 cases)")->todo();
        it("parses #project, @person and ! priority tokens in {$locale}")->todo();
        it("accepts English tokens while the interface is {$locale}")->todo();
        it("leaves ambiguous input as plain title text in {$locale}")->todo();
    }
});
