<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A plan works out its total interest rate to six decimals (3.933333%), and the loan snapshot keeps all six. The
 * loan and group-loan columns held four, so the same loan showed two rates. They now hold six, as the fee rate
 * already does. Only the column is widened: no stored value is read, changed or filled in from a snapshot.
 */
return new class extends Migration
{
    private const TABLES = ['loans', 'group_loans'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->decimal('interest_rate', 10, 6)->change());
        }
    }

    public function down(): void
    {
        // Narrowing would round a six-decimal rate to four: refuse before anything is changed.
        foreach (self::TABLES as $name) {
            if (DB::table($name)->whereRaw('interest_rate != ROUND(interest_rate, 4)')->exists()) {
                throw new RuntimeException("A rate in {$name} uses more than four decimals; this migration cannot be rolled back.");
            }
        }
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->decimal('interest_rate', 7, 4)->change());
        }
    }
};
