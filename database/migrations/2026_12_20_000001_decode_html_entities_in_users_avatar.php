<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Audit3-1: avatar URLs were historically stored HTML-escaped
 * (htmlspecialchars at write time in BitbucketService and
 * PersonalSettingsDto). Escaping is now exclusively the output layer's
 * job, so the stored entities are decoded once — otherwise existing
 * avatars containing & < > " ' in the filename keep pointing at a
 * nonexistent percent/entity-mangled URL.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->select(['id', 'avatar'])
            ->where('avatar', 'like', '%&%')
            ->orderBy('id')
            ->chunk(500, function ($users): void {
                foreach ($users as $user) {
                    $decoded = html_entity_decode((string) $user->avatar, ENT_QUOTES | ENT_HTML401, 'UTF-8');
                    if ($decoded !== (string) $user->avatar) {
                        DB::table('users')->where('id', $user->id)->update(['avatar' => $decoded]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Data migration — decoding entities is not reversible row-by-row.
    }
};
