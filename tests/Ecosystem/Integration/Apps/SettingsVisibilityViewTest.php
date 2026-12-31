<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Apps;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Tests\TestCase;

final class SettingsVisibilityViewTest extends TestCase
{
    public function testItSaysWhatIsPublicAndWhatIsSecret(): void
    {
        $user = auth()->user();
        $name = 'view_' . Str::lower(Str::random(10));
        $owners = ['app' => app(Apps::class), 'company' => $user->getCurrentCompany(), 'user' => $user];

        foreach ($owners as $type => $owner) {
            try {
                $owner->set($name, 'blue', isPublic: true);
                $this->assertSame([1, 0], $this->flags($type, $owner->getId(), $name), $type);

                $owner->set($name, 'blue');
                $this->assertSame([0, 0], $this->flags($type, $owner->getId(), $name), $type);

                $owner->setEncrypted($name, 'blue');
                $this->assertSame([0, 1], $this->flags($type, $owner->getId(), $name), $type);
            } finally {
                $owner->del($name);
            }
        }
    }

    /** @return array{int, int} public, secret */
    private function flags(string $type, int $ownerId, string $name): array
    {
        $row = DB::table('settings_visibility')
            ->where(['type' => $type, 'owner_id' => $ownerId, 'name' => $name])
            ->sole();

        return [(int) $row->is_public, (int) $row->is_secret];
    }
}
