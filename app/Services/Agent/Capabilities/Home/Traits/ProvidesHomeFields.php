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
                'label'       => 'Longest wait after a move (seconds)',
                'description' => 'After any turn, wait until the picture stops changing, but no longer than this.',
                'min'         => 2,
                'max'         => 30,
                'required'    => false,
            ],
            'motion_wait_seconds' => [
                'type'        => 'number',
                'label'       => 'Wait for motion to show (seconds)',
                'description' => 'How long the picture may stay the same before the camera is taken to be standing still. '
                    . 'Raise it if a turn says "No motion seen" and the next picture is different after all.',
                'min'         => 2,
                'max'         => 30,
                'required'    => false,
            ],
            'snapshot_after_turn' => [
                'type'        => 'checkbox',
                'label'       => 'Snapshot after turning',
                'required'    => false,
            ],
            'events_mode' => [
                'type'        => 'select',
                'label'       => 'Events',
                'description' => 'What the house tells the agent on its own (checked every minute). '
                    . '"Wake only": smoke, leaks and the like wake the agent. "All": door and window changes '
                    . 'also arrive, quietly, as background notes — they never wake it.',
                'options'     => [
                    HomeSettings::EVENTS_WAKE => 'Wake only (default)',
                    HomeSettings::EVENTS_ALL  => 'All',
                    HomeSettings::EVENTS_OFF  => 'Off',
                ],
                'required'    => false,
            ],
            'wake_on' => [
                'type'        => 'text',
                'label'       => 'Wake on',
                'description' => 'Device classes or aliases whose switching on wakes the agent, comma-separated.',
                'placeholder' => implode(', ', HomeSettings::DEFAULT_WAKE_ON),
                'required'    => false,
            ],
            'quiet_hours' => [
                'type'        => 'text',
                'label'       => 'Quiet hours',
                'description' => 'e.g. 23:00-07:00. Background notes are not written then (still in [home events]); '
                    . 'waking events still wake.',
                'placeholder' => '23:00-07:00',
                'required'    => false,
            ],
            'motion_events' => [
                'type'        => 'checkbox',
                'label'       => 'Motion as background notes',
                'description' => 'Motion and presence sensors change all the time; off by default.',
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
            'motion_wait_seconds' => 6,
            'snapshot_after_turn' => true,
            'events_mode'         => HomeSettings::EVENTS_WAKE,
            'wake_on'             => implode(', ', HomeSettings::DEFAULT_WAKE_ON),
            'quiet_hours'         => '',
            'motion_events'       => false,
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

        $quiet = trim((string) ($config['quiet_hours'] ?? ''));
        if ($quiet !== '' && HomeSettings::parseQuietHours($quiet) === null) {
            $errors['quiet_hours'] = 'Expected HH:MM-HH:MM, e.g. 23:00-07:00.';
        }

        return $errors;
    }

    /** @param array<string, mixed> $config */
    protected function homeSettings(array $config): HomeSettings
    {
        return HomeSettings::fromConfig($config + $this->homeDefaults());
    }
}
