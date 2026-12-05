<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `integrations.picture` was varchar(255), but the avatar URL a provider hands
     * back is a signed CDN link, not a short path: Threads' threads_profile_picture_url
     * is ~800 characters of query string (cache key, signature, expiry). The
     * INSERT failed with SQLSTATE 22001 AFTER the provider had already issued a
     * valid token, so the user saw a generic "could not connect" while the
     * OAuth exchange had actually succeeded.
     *
     * Widening only (varchar -> text), so it is safe to run while the previous
     * release is still serving: the old code writes the same values into a
     * column that now accepts more.
     */
    public function up(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->text('picture')->nullable()->change();
        });
    }

    /**
     * CI runs `migrate:rollback --step=100`, so this path is executed on every
     * build. Narrowing back would fail on any row already holding a longer URL,
     * so those are cleared first: the picture is display-only and is rewritten
     * with the next reconnect, whereas a failed rollback would leave the schema
     * half-reverted.
     */
    public function down(): void
    {
        DB::table('integrations')->whereRaw('length(picture) > 255')->update(['picture' => null]);

        Schema::table('integrations', function (Blueprint $table) {
            $table->string('picture')->nullable()->change();
        });
    }
};
