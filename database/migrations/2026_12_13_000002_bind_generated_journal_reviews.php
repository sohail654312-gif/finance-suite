<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->string('generated_source', 64)->nullable()->index();
            $table->string('generated_fingerprint', 64)->nullable();
            $table->unsignedBigInteger('generated_originator')->nullable();
            $table->unsignedBigInteger('generated_prepared_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropIndex(['generated_source']);
            $table->dropColumn(['generated_source', 'generated_fingerprint', 'generated_originator', 'generated_prepared_by']);
        });
    }
};
