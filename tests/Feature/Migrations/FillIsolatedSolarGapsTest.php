<?php

use App\Models\Metric;

it('fills isolated solar gaps in the existing metrics', function () {
    $start = now()->startOfMinute()->subHour();

    $metrics = collect([1000, null, 2000, null, null, 3000, null])
        ->map(fn (?int $watts, int $minute) => Metric::factory()->create([
            'recorded_at' => $start->addMinutes($minute),
            'solar_power' => $watts,
        ]));

    $nonAdjacentBefore = Metric::factory()->create(['recorded_at' => $start->addMinutes(20), 'solar_power' => 1000]);
    $nonAdjacentGap = Metric::factory()->create(['recorded_at' => $start->addMinutes(21), 'solar_power' => null]);
    Metric::factory()->create(['recorded_at' => $start->addMinutes(30), 'solar_power' => 2000]);

    (require database_path('migrations/2026_12_03_151017_fill_isolated_solar_gaps_in_metrics.php'))->up();

    expect($metrics->map(fn (Metric $metric) => $metric->fresh()->solar_power)->all())
        ->toEqual([1000, 1500, 2000, null, null, 3000, null])
        ->and($nonAdjacentGap->fresh()->solar_power)->toBeNull()
        ->and($nonAdjacentBefore->fresh()->solar_power)->toEqual(1000);
});
