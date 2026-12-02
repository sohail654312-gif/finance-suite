<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('approval_requests', function (Blueprint $table): void {
            // Historical approvals remain unsnapshotted and require resubmission.
            $table->foreignId('requested_by')->nullable()->constrained('users');
            $table->decimal('approved_amount', 20, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->json('candidate_snapshot')->nullable();
            $table->string('candidate_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('approval_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('requested_by');
            $table->dropColumn(['approved_amount', 'currency', 'candidate_snapshot', 'candidate_fingerprint']);
        });
    }
};
