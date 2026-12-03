<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Comble l'historique comme `app:collect-metrics` le fait désormais à chaque minute :
     * une mesure solaire manquante, encadrée par deux mesures des minutes voisines, prend
     * leur moyenne.
     */
    public function up(): void
    {
        $averages = [];
        $window = [];

        foreach (DB::table('metrics')->select('id', 'recorded_at', 'solar_power')->orderBy('recorded_at')->lazy() as $row) {
            $window[] = $row;

            if (count($window) > 3) {
                array_shift($window);
            }

            if (count($window) < 3) {
                continue;
            }

            [$before, $gap, $after] = $window;

            $isIsolatedGap = $gap->solar_power === null
                && $before->solar_power !== null
                && $after->solar_power !== null
                && Carbon::parse($before->recorded_at)->addMinute()->equalTo(Carbon::parse($gap->recorded_at))
                && Carbon::parse($gap->recorded_at)->addMinute()->equalTo(Carbon::parse($after->recorded_at));

            if ($isIsolatedGap) {
                $averages[$gap->id] = ($before->solar_power + $after->solar_power) / 2;
            }
        }

        DB::transaction(function () use ($averages): void {
            foreach ($averages as $id => $solarPower) {
                DB::table('metrics')->where('id', $id)->update(['solar_power' => $solarPower]);
            }
        });
    }
};
