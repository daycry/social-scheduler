<?php

test('migration filenames use a valid UTC date no later than today', function () {
    // Las cuatro ya aplicadas en produccion con fecha posterior a su creacion (N-BE-17): no se renombran y no se admiten mas.
    $legacy = [
        '2026_12_22_090000_add_manual_reminded_at_to_post_targets.php',
        '2026_12_23_090000_add_rule_changed_at_to_post_series.php',
        '2026_12_23_090100_add_manual_status_index_to_post_targets.php',
        '2026_12_24_090000_add_thumbnail_to_studio_designs.php',
    ];

    $today = now('UTC')->format('Y_m_d');
    $invalid = [];
    $migrations = glob(database_path('migrations/*.php'));
    expect($migrations)->not->toBeEmpty();

    foreach ($migrations as $path) {
        $migration = basename($path);
        if (! preg_match('/^(\d{4})_(\d{2})_(\d{2})_(?:[01]\d|2[0-3])[0-5]\d[0-5]\d_.+\.php$/D', $migration, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (substr($migration, 0, 10) > $today && ! in_array($migration, $legacy, true))) {
            $invalid[] = $migration;
        }
    }

    $this->assertSame([], $invalid, "Migration filenames must use a valid timestamp with a date up to {$today} (UTC).");
});
