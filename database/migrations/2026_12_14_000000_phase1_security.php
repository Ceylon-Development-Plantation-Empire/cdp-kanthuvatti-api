<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('failed_login_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->unsignedInteger('token_version')->default(0);
        });
        DB::statement("ALTER TABLE signed_copy_uploads MODIFY review_status ENUM('pending','verified','rejected','superseded') NOT NULL");

        Schema::table('generated_documents', fn (Blueprint $t) => $t->unsignedBigInteger('branch_id')->nullable()->index());
        Schema::table('loan_payments', fn (Blueprint $t) => $t->unsignedBigInteger('branch_id')->nullable()->index());
        DB::statement('UPDATE loan_payments p JOIN loans l ON l.id = p.loan_id SET p.branch_id = l.branch_id');
        foreach (['members' => App\Models\Member::class, 'loans' => App\Models\Loan::class] as $table => $class) {
            DB::statement("UPDATE generated_documents d JOIN {$table} o ON o.id = d.documentable_id SET d.branch_id = o.branch_id WHERE d.documentable_type = ?", [$class]);
        }
    }

    public function down(): void
    {
        Schema::table('loan_payments', fn (Blueprint $t) => $t->dropColumn('branch_id'));
        Schema::table('generated_documents', fn (Blueprint $t) => $t->dropColumn('branch_id'));
        DB::table('signed_copy_uploads')->where('review_status', 'superseded')->update(['review_status' => 'rejected']);
        DB::statement("ALTER TABLE signed_copy_uploads MODIFY review_status ENUM('pending','verified','rejected') NOT NULL");
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['failed_login_attempts', 'locked_until', 'token_version']));
    }
};
