<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_csv_imports', function (Blueprint $table): void {
            $table->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $table->char('file_sha256', 64);
            $table->primary(['bank_statement_id', 'file_sha256'], 'bank_statement_csv_imports_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_csv_imports');
    }
};
