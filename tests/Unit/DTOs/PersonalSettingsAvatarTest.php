<?php

declare(strict_types=1);

namespace Tests\Unit\DTOs;

use App\DTOs\Usercp\PersonalSettingsDto;
use Illuminate\Http\Request;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Audit3-1 regression: the avatar URL is stored raw — escaping belongs to
 * the output layer. Pre-escaped values were entity-encoded once more by
 * Blade, breaking avatars whose filename contains '&'.
 */
#[TestCategory(TestCategory::PURE_UNIT)]
final class PersonalSettingsAvatarTest extends TestCase
{
    public function test_avatar_url_with_ampersand_is_stored_raw(): void
    {
        $request = Request::create('/web/usercp/personal', 'POST', [
            'avatar' => 'https://img.test/a&b.png',
        ]);

        $dto = PersonalSettingsDto::fromRequest($request);

        self::assertSame('https://img.test/a&b.png', $dto->avatar);
        self::assertStringNotContainsString('&amp;', $dto->avatar);
    }

    public function test_avatar_without_image_extension_is_rejected(): void
    {
        $request = Request::create('/web/usercp/personal', 'POST', [
            'avatar' => 'https://img.test/evil.php',
        ]);

        $dto = PersonalSettingsDto::fromRequest($request, 'https://img.test/current.png');
        self::assertNull($dto->avatar);
    }
}
