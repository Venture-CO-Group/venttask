<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M7.9 (ADR-0023; Figma 167:26634 "Allow public board links"): the workspace admin's switch over every
 * public board link in the workspace. On by default (a link still has to be turned on per project);
 * off → no new link, and every existing one answers 404 until it is on again. Expand-only: a column
 * with a constant default (no table rewrite on PostgreSQL 11+).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE workspaces ADD COLUMN IF NOT EXISTS public_board_links boolean NOT NULL DEFAULT true');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE workspaces DROP COLUMN IF EXISTS public_board_links');
    }
};
