<?php

namespace Fleetbase\ExtendedServiceRates\Admin;

/**
 * The sample profiles the new-profile page can start from, read from server/data/samples (one JSON
 * file each: name, description and a complete definition). Nothing is company-specific and nothing
 * is saved until the person creates the profile.
 */
final class Samples
{
    /**
     * @return list<array{key: string, name: string, description: string, definition: array<string, mixed>}>
     */
    public static function all(): array
    {
        $samples = [];
        $files   = glob(__DIR__ . '/../../data/samples/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $decoded = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && is_string($decoded['name'] ?? null) && is_string($decoded['description'] ?? null) && is_array($decoded['definition'] ?? null)) {
                $samples[] = [
                    'key'         => basename($file, '.json'),
                    'name'        => $decoded['name'],
                    'description' => $decoded['description'],
                    'definition'  => $decoded['definition'],
                ];
            }
        }

        return $samples;
    }
}
