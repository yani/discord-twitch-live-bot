<?php

declare(strict_types=1);

namespace Yani\DiscordTwitchLiveBot;

final class StateStorage
{
    public function __construct(
        private readonly string $state_file,
    ) {
        $directory = \dirname($this->state_file);
        if (!\is_dir($directory)) {
            \mkdir($directory, 0775, true);
        }
    }

    /**
     * @return array{pending: array<string, array<string, mixed>>, active: array<string, array<string, mixed>>}
     */
    public function load(): array
    {
        if (!\is_file($this->state_file)) {
            return ['pending' => [], 'active' => []];
        }

        $raw = \file_get_contents($this->state_file);
        if ($raw === false || $raw === '') {
            return ['pending' => [], 'active' => []];
        }

        $decoded = \json_decode($raw, true);
        if (!\is_array($decoded)) {
            return ['pending' => [], 'active' => []];
        }

        return [
            'pending' => \is_array($decoded['pending'] ?? null) ? $decoded['pending'] : [],
            'active'  => \is_array($decoded['active'] ?? null) ? $decoded['active'] : [],
        ];
    }

    /**
     * @param array{pending: array<string, array<string, mixed>>, active: array<string, array<string, mixed>>} $state
     */
    public function save(array $state): void
    {
        $json = \json_encode($state, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }

        $temp_file = $this->state_file . '.tmp';
        \file_put_contents($temp_file, $json, \LOCK_EX);
        \rename($temp_file, $this->state_file);
    }
}
