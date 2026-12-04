<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Google/GitHub sign-ups get a random password nobody knows, so "has a password" can't be read
     * from the hash. password_set_at marks a password the user chose (sign-up, Account, reset link);
     * unlinking a login method needs another way in left.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_set_at')->nullable()->after('password');
        });

        // Accounts without a Google/GitHub link were created by email sign-up.
        DB::table('users')
            ->whereNotIn('id', DB::table('identities')->whereIn('provider', ['google', 'github'])->select('user_id'))
            ->update(['password_set_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_set_at');
        });
    }
};
