<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One daily digest per person per local day (spec 10), whichever worker runs it. Per account. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('digest_runs', function (Blueprint $table): void {
            $table->string('sub', 255);
            $table->date('local_date');
            $table->unsignedSmallInteger('tasks')->default(0);
            $table->timestampTz('ran_at')->useCurrent();
            $table->primary(['sub', 'local_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digest_runs');
    }
};
