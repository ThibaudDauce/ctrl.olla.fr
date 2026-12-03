<?php

namespace App\Console\Commands;

use App\Models\Metric;
use App\Support\Envoy\EnvoyClient;
use App\Support\Lektrico\LektricoClient;
use App\Support\Meter\MeterClient;
use App\Support\SmsNotifier;
use Illuminate\Console\Command;
use Throwable;

class CollectMetricsCommand extends Command
{
    protected $signature = 'app:collect-metrics';

    protected $description = 'Collect metrics from all devices';

    public function handle(SmsNotifier $sms): void
    {
        $data = [
            'recorded_at' => now()->startOfMinute(),
            'created_at' => now(),
        ];

        $this->collectMeter($data, $sms);
        $this->collectSolar($data, $sms);
        $this->collectCharger($data, $sms);

        $metric = Metric::query()->create($data);

        $this->fillPreviousSolarGap($metric);
    }

    /**
     * L'Envoy ne répond pas à la collecte de la minute en x2, toutes les 5 minutes. Dès que
     * la minute suivante a sa mesure, le trou isolé prend la moyenne de ses deux voisines :
     * tout ce qui lit la table voit une production continue. Une panne plus longue reste
     * vide, rien ne permet de l'estimer.
     */
    private function fillPreviousSolarGap(Metric $metric): void
    {
        if ($metric->solar_power === null) {
            return;
        }

        $gap = Metric::query()
            ->where('recorded_at', $metric->recorded_at->subMinute())
            ->whereNull('solar_power')
            ->first();

        $before = Metric::query()
            ->where('recorded_at', $metric->recorded_at->subMinutes(2))
            ->whereNotNull('solar_power')
            ->first();

        if ($gap && $before) {
            $gap->update(['solar_power' => ($before->solar_power + $metric->solar_power) / 2]);
        }
    }

    private function collectMeter(array &$data, SmsNotifier $sms): void
    {
        try {
            $info = MeterClient::make()->info();

            $data['meter_power_total'] = $info->totalActivePower;
            $data['meter_power_l1'] = $info->activePowerPerPhase[0] ?? null;
            $data['meter_power_l2'] = $info->activePowerPerPhase[1] ?? null;
            $data['meter_power_l3'] = $info->activePowerPerPhase[2] ?? null;
            $data['meter_current_l1'] = $info->currentPerPhase[0] ?? null;
            $data['meter_current_l2'] = $info->currentPerPhase[1] ?? null;
            $data['meter_current_l3'] = $info->currentPerPhase[2] ?? null;

            $sms->markRecovered('device_meter');
        } catch (Throwable $e) {
            report($e);
            $sms->sendIfRepeated("Erreur meter: {$e->getMessage()}", 'device_meter');
        }
    }

    private function collectSolar(array &$data, SmsNotifier $sms): void
    {
        try {
            $token = config('services.envoy.token');
            if (! $token) {
                return;
            }

            $data['solar_power'] = EnvoyClient::make()->productionWatts();

            $sms->markRecovered('device_envoy');
        } catch (Throwable $e) {
            report($e);
            $sms->sendIfRepeated("Erreur Envoy: {$e->getMessage()}", 'device_envoy');
        }
    }

    private function collectCharger(array &$data, SmsNotifier $sms): void
    {
        try {
            $info = LektricoClient::make()->info();

            $data['charger_state'] = $info->state;
            $data['charger_power'] = $info->instantPower;
            $data['charger_current_l1'] = $info->currents[0] ?? null;
            $data['charger_current_l2'] = $info->currents[1] ?? null;
            $data['charger_current_l3'] = $info->currents[2] ?? null;

            $sms->markRecovered('device_charger');
        } catch (Throwable $e) {
            report($e);
            $sms->sendIfRepeated("Erreur borne: {$e->getMessage()}", 'device_charger');
        }
    }
}
