<?php

use App\Services\Studio\StudioPresets;
use Symfony\Component\Process\Process;

test('Studio PHP and JavaScript read the same format preset catalog', function () {
    expect(resource_path('js/Studio/format-presets.json'))->toBeFile();

    $process = new Process(['node', '--input-type=module', '-e', <<<'JS'
        import presets from './resources/js/Studio/format-presets.json' with { type: 'json' };
        console.log(JSON.stringify(presets));
        JS], base_path());
    $process->mustRun();

    expect(app(StudioPresets::class)->all())->toBe(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
});
