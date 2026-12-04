<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        foreach (['bills', 'bill_payments'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['bill_payments', 'bills'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropUnique(['journal_entry_id']);
                $table->dropConstrainedForeignId('journal_entry_id');
            });
        }
    }
};
