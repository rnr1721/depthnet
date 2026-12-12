<?php

namespace App\Services\Agent\Capabilities\Home\Traits;

use App\Services\Agent\Capabilities\Home\Config\EntityMapParser;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;

/**
 * The operator's settings every home driver shares: which entities the agent
 * sees, and the thresholds that decide what is worth an alert. A driver adds
 * its connection fields (URL, token) in front of these.
 */
trait ProvidesHomeFields
{
    /** @return array<string, array<string, mixed>> */
    protected function homeFields(): array
    {
        return [
            'cameras' => [
                'type'        => 'textarea',
                'label'       => 'Cameras',
                'description' => 'One per line: alias=entity_id. The agent sees only the alias. '
                    . 'Optional "| covers=…" says what the camera can see, so that seeing no one '
                    . 'is not taken for an empty house.',
                'placeholder' => "livingroom=camera.livingroom_fluent | covers=sofa, desk\nwindow=camera.window_fluent",
                'rows'        => 4,
                'required'    => false,
            ],
            'sensors' => [
                'type'        => 'textarea',
                'label'       => 'Sensors',
                'description' => 'One per line: alias=entity_id (sensor.*, binary_sensor.*, …). '
                    . 'A binary sensor without a device class in the hub: add "| off/on", '
                    . 'e.g. front_door=binary_sensor.x | closed/open.',
                'placeholder' => "livingroom_temp=sensor.livingroom_temperature\nfront_door=binary_sensor.front_door | closed/open",
                'rows'        => 5,
                'required'    => false,
            ],
            'batteries' => [
                'type'        => 'textarea',
                'label'       => 'Batteries to watch',
                'description' => 'One per line: alias=battery sensor. Not listed as sensors — only raised as an alert when low.',
                'placeholder' => 'livingroom_thermometer=sensor.thermometer_battery',
                'rows'        => 3,
                'required'    => false,
            ],
            'stale_hours' => [
                'type'        => 'number',
                'label'       => 'Sensor silent after (hours)',
                'description' => 'A sensor that has not reported for this long is marked STALE and raised as an alert. 0 = off.',
                'min'         => 0,
                'max'         => 168,
                'required'    => false,
            ],
            'low_battery' => [
                'type'        => 'number',
                'label'       => 'Low battery (%)',
                'min'         => 0,
                'max'         => 100,
                'required'    => false,
            ],
            'open_alert_hours' => [
                'type'        => 'number',
                'label'       => 'Open too long after (hours)',
                'description' => 'A door or window open this long is raised as an alert. 0 = off.',
                'min'         => 0,
                'max'         => 168,
                'step'        => 0.5,
                'required'    => false,
            ],
            'allow_turn' => [
                'type'        => 'checkbox',
                'label'       => 'Allow turning PTZ cameras',
                'description' => 'Short bounded moves (always followed by stop), home position and saved presets.',
                'required'    => false,
            ],
            'max_turn_seconds' => [
                'type'        => 'number',
                'label'       => 'Longest single move (seconds)',
                'min'         => 0.2,
                'max'         => 5,
                'step'        => 0.1,
                'required'    => false,
            ],
            'max_settle_seconds' => [
                'type'        => 'number',
                'label'       => 'Wait for a preset move (seconds)',
                'description' => 'After going to a saved position, wait until the picture stops changing, but no longer than this.',
                'min'         => 2,
                'max'         => 30,
                'required'    => false,
            ],
            'snapshot_after_turn' => [
                'type'        => 'checkbox',
                'label'       => 'Snapshot after turning',
                'required'    => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function homeDefaults(): array
    {
        return [
            'cameras'             => '',
            'sensors'             => '',
            'batteries'           => '',
            'stale_hours'         => 6,
            'low_battery'         => 15,
            'open_alert_hours'    => 1,
            'allow_turn'          => true,
            'max_turn_seconds'    => 3,
            'max_settle_seconds'  => 15,
            'snapshot_after_turn' => true,
        ];
    }

    /**
     * @param  array<string, mixed> $config
     * @return array<string, string>
     */
    protected function validateHomeFields(array $config, EntityMapParser $parser = new EntityMapParser()): array
    {
        $errors  = [];
        $aliases = [];

        foreach (['cameras', 'sensors', 'batteries'] as $field) {
            $result = $parser->parse((string) ($config[$field] ?? ''));

            if ($result->errors !== []) {
                $errors[$field] = implode('; ', $result->errors);
                continue;
            }

            foreach ($result->refs as $alias => $ref) {
                if ($field === 'cameras' && $ref->domain() !== 'camera') {
                    $errors[$field] = "\"{$alias}\": {$ref->entityId} is not a camera entity.";
                    break;
                }
                if (isset($aliases[$alias])) {
                    $errors[$field] = "\"{$alias}\" is already used in {$aliases[$alias]}.";
                    break;
                }
                $aliases[$alias] = $field;
            }
        }

        return $errors;
    }

    /** @param array<string, mixed> $config */
    protected function homeSettings(array $config): HomeSettings
    {
        return HomeSettings::fromConfig($config + $this->homeDefaults());
    }
}
