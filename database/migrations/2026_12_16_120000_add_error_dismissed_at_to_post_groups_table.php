<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The calendar's failed-publication banner is closable for good: closing
     * it stamps this column on every group it showed, organisation-wide, and
     * the SPA hides stamped groups. Deliberately NOT `notified_at` — that one
     * means "the failure e-mail went out" and feeds the digest; reusing it
     * would make closing a banner silence mail, or sending mail close a banner.
     * A nullable timestamp rather than a boolean for the same reason as
     * `notified_at`: the "when" costs nothing and a boolean throws it away.
     *
     * `PostGroupLifecycle` resets it to null whenever the group leaves
     * `ERROR`, so the stamp always belongs to exactly one failure.
     */
    public function up(): void
    {
        Schema::table('post_groups', function (Blueprint $table) {
            $table->timestampTz('error_dismissed_at')->nullable()->after('notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('post_groups', function (Blueprint $table) {
            $table->dropColumn('error_dismissed_at');
        });
    }
};
