<?php

declare(strict_types=1);

namespace Yani\DiscordTwitchLiveBot;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;

final class TwitchClient
{
    private readonly Client $http_client;
    private ?string $access_token = null;
    private int $token_expires_at = 0;

    public function __construct(
        private readonly string $client_id,
        private readonly string $client_secret,
    ) {
        $this->http_client = new Client([
            'timeout'         => 15.0,
            'connect_timeout' => 10.0,
        ]);
    }

    /**
         * @param list<string> $category_ids
         * @return list<array<string, mixed>>
         */
    public function getStreams(array $category_ids): array
    {
        if ($category_ids === []) {
            return [];
        }

        $base_params = \array_map(
            static fn (string $id): string => 'game_id=' . \urlencode($id),
            $category_ids
        );
        $base_params[] = 'first=100';

        $streams_by_user = [];
        $cursor = null;
        $pages = 0;

        do {
            $params = $base_params;
            if ($cursor !== null) {
                $params[] = 'after=' . \urlencode($cursor);
            }

            $url  = 'https://api.twitch.tv/helix/streams?' . \implode('&', $params);
            $data = $this->requestHelix($url);

            $items = \is_array($data['data'] ?? null) ? $data['data'] : [];
            foreach ($items as $stream) {
                $user_id = (string) ($stream['user_id'] ?? '');
                if ($user_id !== '') {
                    $streams_by_user[$user_id] = $stream;
                }
            }

            $cursor = $data['pagination']['cursor'] ?? null;
            $pages++;
        } while (\is_string($cursor) && $cursor !== '' && $items !== [] && $pages < 20);

        return \array_values($streams_by_user);
    }

    /**
     * Direct lookup by user_id (bypasses category index cache delays).
     *
     * @param list<string> $user_ids
     * @return list<array<string, mixed>>
     */
    public function getStreamsByUserIds(array $user_ids): array
    {
        $unique_ids = \array_values(\array_unique(\array_filter(
            \array_map('strval', $user_ids),
            static fn (string $id): bool => $id !== ''
        )));

        if ($unique_ids === []) {
            return [];
        }

        $results = [];
        foreach (\array_chunk($unique_ids, 100) as $chunk) {
            $params = \array_map(
                static fn (string $id): string => 'user_id=' . \urlencode($id),
                $chunk
            );
            $params[] = 'first=100';

            $url  = 'https://api.twitch.tv/helix/streams?' . \implode('&', $params);
            $data = $this->requestHelix($url);

            if (\is_array($data['data'] ?? null)) {
                $results = \array_merge($results, $data['data']);
            }
        }

        return $results;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getUser(string $user_id): ?array
    {
        $url = 'https://api.twitch.tv/helix/users?id=' . \urlencode($user_id);
        $data = $this->requestHelix($url);

        return $data['data'][0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestHelix(string $url, bool $is_retry = false): array
    {
        $token = $this->getAccessToken($is_retry);

        try {
            $response = $this->http_client->get($url, [
                'headers' => [
                    'Client-ID'     => $this->client_id,
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ],
            ]);

            $decoded = \json_decode((string) $response->getBody(), true);
            return \is_array($decoded) ? $decoded : [];
        } catch (ClientException $ex) {
            if ($ex->getResponse()->getStatusCode() === 401 && !$is_retry) {
                return $this->requestHelix($url, true);
            }
            throw $ex;
        }
    }

    private function getAccessToken(bool $force_refresh = false): string
    {
        if (!$force_refresh && $this->access_token !== null && \time() < ($this->token_expires_at - 60)) {
            return $this->access_token;
        }

        $response = $this->http_client->post('https://id.twitch.tv/oauth2/token', [
            'form_params' => [
                'client_id'     => $this->client_id,
                'client_secret' => $this->client_secret,
                'grant_type'    => 'client_credentials',
            ],
        ]);

        $decoded = \json_decode((string) $response->getBody(), true);
        if (!\is_array($decoded) || empty($decoded['access_token'])) {
            throw new \RuntimeException('Failed to obtain Twitch OAuth access token.');
        }

        $this->access_token     = (string) $decoded['access_token'];
        $this->token_expires_at = \time() + (int) ($decoded['expires_in'] ?? 3600);

        return $this->access_token;
    }
}
