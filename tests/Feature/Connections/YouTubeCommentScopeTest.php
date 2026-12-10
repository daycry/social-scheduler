<?php

use App\Connectors\Google\YouTubeComments;
use App\Connectors\Network;
use App\Models\Brand;
use App\Models\SocialAccount;
use App\Models\User;

test('a YouTube account without force-ssl cannot comment but keeps publishing scopes', function () {
    $user = User::factory()->create();
    $brand = Brand::factory()->for($user)->create();

    $old = SocialAccount::factory()->for($user)->create([
        'brand_id' => $brand->id, 'network' => Network::YouTube,
        'scopes' => ['https://www.googleapis.com/auth/youtube'],
    ]);
    $new = SocialAccount::factory()->for($user)->create([
        'brand_id' => $brand->id, 'network' => Network::YouTube,
        'scopes' => config('social.google.scopes'),
    ]);

    expect(YouTubeComments::canComment($old))->toBeFalse()
        ->and(YouTubeComments::canComment($new))->toBeTrue();
});
