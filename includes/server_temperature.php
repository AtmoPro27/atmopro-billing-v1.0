<?php
if (!function_exists('getServerTemperatures')) {
    function getServerTemperatures() {
        $temperatures = [
            'package' => null,
            'core0' => null,
            'core1' => null,
        ];

        foreach (glob('/sys/class/hwmon/hwmon*') ?: [] as $device) {
            $name = @file_get_contents($device . '/name');
            if (trim((string)$name) !== 'coretemp') {
                continue;
            }

            foreach (glob($device . '/temp*_label') ?: [] as $labelFile) {
                $label = trim((string)@file_get_contents($labelFile));
                $inputFile = str_replace('_label', '_input', $labelFile);
                $raw = @file_get_contents($inputFile);

                if ($raw === false || !is_numeric(trim($raw))) {
                    continue;
                }

                $value = round(((float)trim($raw)) / 1000, 1);

                if ($label === 'Package id 0') {
                    $temperatures['package'] = $value;
                } elseif ($label === 'Core 0') {
                    $temperatures['core0'] = $value;
                } elseif ($label === 'Core 1') {
                    $temperatures['core1'] = $value;
                }
            }
        }

        return $temperatures;
    }
}


if (!function_exists('getTemperatureStatus')) {
    function getTemperatureStatus($temperature) {
        if ($temperature === null || !is_numeric($temperature)) {
            return [
                'label' => 'TIDAK TERSEDIA',
                'class' => 'secondary',
                'icon' => 'fa-question-circle'
            ];
        }

        $temperature = (float) $temperature;

        if ($temperature < 40) {
            return ['label' => 'ADEM', 'class' => 'info', 'icon' => 'fa-snowflake'];
        }

        if ($temperature < 50) {
            return ['label' => 'ANGET', 'class' => 'warning', 'icon' => 'fa-cloud-sun'];
        }

        if ($temperature <= 60) {
            return ['label' => 'PANAS', 'class' => 'danger', 'icon' => 'fa-fire'];
        }

        return ['label' => 'PANAS BANGET', 'class' => 'dark', 'icon' => 'fa-temperature-high'];
    }
}
