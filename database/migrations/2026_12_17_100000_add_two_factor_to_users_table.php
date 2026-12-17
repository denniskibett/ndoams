<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Two-step sign-in for staff (App\Support\TwoFactor): encrypted authenticator secret and hashed recovery codes.
// Guarded with hasColumn so it is safe to run against the live database.
return new class extends Migration
{
    public function up(): void
    {
        foreach (['two_factor_secret' => 'text', 'two_factor_recovery_codes' => 'text', 'two_factor_confirmed_at' => 'timestamp'] as $col => $type) {
            if (! Schema::hasColumn('users', $col)) {
                Schema::table('users', fn (Blueprint $t) => $t->{$type}($col)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'] as $col) {
            if (Schema::hasColumn('users', $col)) {
                Schema::table('users', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
