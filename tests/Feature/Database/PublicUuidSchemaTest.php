<?php

use App\Models;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkeys;

test('a fresh migration installs an internal unique UUID on every scoped table', function () {
    $models = [
        Models\Brand::class,
        Models\User::class,
        Models\Post::class,
        Models\PostTarget::class,
        Models\SocialAccount::class,
        Models\MediaAsset::class,
        Models\Studio\Design::class,
        Models\Studio\DesignExport::class,
        Models\Studio\DesignFolder::class,
        Models\Studio\DesignComment::class,
        Models\Studio\DesignShare::class,
        Models\Studio\DesignLink::class,
        Models\Studio\DesignRevision::class,
        Models\Studio\StudioFont::class,
        Models\Studio\StudioDataset::class,
        Models\Studio\StudioAiJob::class,
        Models\Studio\StudioImageJob::class,
        Models\Canva\CanvaJob::class,
        Models\DataExport::class,
        Models\Report::class,
        Models\ReportSchedule::class,
        Models\ReportTemplate::class,
        Models\InboxComment::class,
        Models\InboxCommentNote::class,
        Models\InboxSavedReply::class,
        Models\PostSeries::class,
        Models\BrandCollaborator::class,
        Models\Site::class,
        Models\SiteToken::class,
        Models\SmartLink::class,
        Models\SmartLinkBlock::class,
        Models\SmartLinkSubscriber::class,
        Models\ShortLink::class,
        Models\Campaign::class,
        Models\SavedText::class,
        Models\Autolist::class,
        Models\AutolistItem::class,
        Models\PostTemplate::class,
        Models\CalendarView::class,
        Models\Goal::class,
        Models\Webhook::class,
        Models\PushSubscription::class,
        Models\Competitor::class,
        Models\CompetitorPost::class,
        Models\PersonalAccessToken::class,
        Passkeys::passkeyModel(),
    ];

    $tables = ['site_messages'];
    foreach ($models as $modelClass) {
        $this->assertContains(HasPublicUuid::class, class_uses_recursive($modelClass), $modelClass);
        $tables[] = (new $modelClass)->getTable();
    }

    foreach ($tables as $table) {
        $columns = array_column(Schema::getColumns($table), null, 'name');
        $this->assertArrayHasKey('uuid', $columns, $table);
        expect($columns['uuid']['nullable'])->toBeFalse($table)
            ->and(Schema::hasIndex($table, ['uuid'], 'unique'))->toBeTrue($table);
    }
});

test('new users, passkeys and Sanctum tokens receive UUIDs with integer ids in their serialized form', function () {
    $user = Models\User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Public UUID passkey',
        'credential_id' => 'public-uuid-test',
        'credential' => ['aaguid' => null],
    ]);
    $token = $user->createToken('Public UUID token')->accessToken;

    foreach ([$user, $passkey, $token] as $model) {
        $model->refresh();
        expect(Str::isUuid($model->uuid, 7))->toBeTrue()
            ->and($model->getKey())->toBeInt()
            ->and($model->toArray())->toHaveKey('id', $model->uuid)->not->toHaveKey('uuid');
    }
});
