<?php

use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\StudioAsset;
use App\Models\User;
use App\Services\Studio\StudioDocument;
use Illuminate\Validation\ValidationException;

$fixtures = json_decode(file_get_contents(__DIR__.'/../../Fixtures/studio-geometry-validation.json'), true, flags: JSON_THROW_ON_ERROR);

foreach ($fixtures as $field => $cases) {
    test("studio $field follows the shared validation cases", function (array $case) use ($field) {
        $user = User::factory()->create();
        $brand = Brand::factory()->for($user)->create();
        $document = StudioDocument::blank();
        $element = ['id' => 'shape', 'type' => $case['type'], 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 64];
        if (in_array($case['type'], ['image', 'video'], true)) {
            $asset = MediaAsset::factory()->for($user)->create(['kind' => $case['type']]);
            StudioAsset::create(['user_id' => $user->id, 'brand_id' => $brand->id, 'media_asset_id' => $asset->id]);
            $element['asset_id'] = $asset->uuid;
        } elseif ($case['type'] === 'path') {
            $element['path'] = [['M', 0, 0], ['L', 64, 0], ['L', 0, 64], ['Z']];
        } elseif ($case['type'] === 'text') {
            $element['text'] = 'Text';
        }
        $value = $case['value'];
        if (isset($case['padTo'])) {
            $value['d'] = str_pad($value['d'], $case['padTo']);
        }
        $element[$field] = $value;
        $document['pages'][0]['elements'][] = $element;

        try {
            $validated = app(StudioDocument::class)->validate($user, $brand, $document);
        } catch (ValidationException $exception) {
            if (! isset($case['error'])) {
                throw $exception;
            }
            $path = $case['error'][0];
            $parts = array_slice($case['error'], 1);
            if (count($case['error']) === 1) {
                expect($exception->errors())->toHaveKey('document.pages.0.elements.0');
            } else {
                expect($exception->errors())->toHaveKey("document.pages.0.elements.0.$path");
                expect($exception->errors()["document.pages.0.elements.0.$path"][0])->toContain(...$parts);
            }

            return;
        }
        expect($case)->not->toHaveKey('error')
            ->and($validated['pages'][0]['elements'][0][$field])->toBe($value);
    })->with(array_column(array_map(fn ($case) => [$case['case'], [$case]], $cases), 1, 0));
}
