<?php

declare(strict_types=1);

use App\Modules\Export\Application\Actions\ExportFiles;

/*
 * M5.6 security S7: a custom field's name is a column header — written by any project editor, it
 * is neutralised like every cell, so a spreadsheet never evaluates it.
 */
it('writes a field named like a formula as text in the header', function () {
    $csv = ExportFiles::csv([
        'project' => ['id' => '01P', 'name' => 'Launch'],
        'tasks' => [],
        'fields' => [['id' => 'F1', 'name' => '=HYPERLINK("https://evil.example","x")'], ['id' => 'F2', 'name' => 'Budget']],
    ]);

    $header = str_getcsv(strtok(ltrim($csv, "\u{FEFF}"), "\n"), ',', '"', '');
    expect($header)->toContain('\'=HYPERLINK("https://evil.example","x")', 'Budget')
        ->not->toContain('=HYPERLINK("https://evil.example","x")');
});
