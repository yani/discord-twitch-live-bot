<?php

declare(strict_types=1);

namespace Yani\DiscordTwitchLiveBot;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use Psr\Http\Message\ResponseInterface;

final class DiscordNotifier
{
    private const int COLOR_LIVE = 0x6441A5;    // Twitch Purple
    private const int COLOR_OFFLINE = 0x4F545C; // Muted Grey

    private const string LIVE_ICON_PATH = __DIR__ . '/../assets/live.png';

    private readonly Client $http_client;
    private readonly string $base_webhook_url;

    /**
     * @param array<string, string> $languages
     */
    public function __construct(
        string $webhook_url,
        private readonly ?string $username,
        private readonly ?string $avatar_url,
        private readonly array $languages,
        private readonly Logger $logger,
    ) {
        $this->base_webhook_url = \strtok($webhook_url, '?') ?: $webhook_url;
        $this->http_client = new Client([
            'timeout'         => 15.0,
            'connect_timeout' => 10.0,
        ]);
    }

    /**
     * Downloads the current Twitch stream preview JPEG and returns its binary contents + MD5 hash.
     *
     * @param array<string, mixed> $stream
     * @return array{bytes: string, hash: string}|null
     */
    public function fetchStreamPreview(array $stream): ?array
    {
        $thumbnail = (string) ($stream['thumbnail_url'] ?? '');
        if ($thumbnail === '') {
            return null;
        }

        $url = \str_replace(['{width}', '{height}'], ['1280', '720'], $thumbnail) . '?t=' . \time();

        try {
            $response = $this->http_client->get($url);
            $bytes    = (string) $response->getBody();
            if ($bytes === '') {
                return null;
            }

            return [
                'bytes' => $bytes,
                'hash'  => \md5($bytes),
            ];
        } catch (\Throwable $ex) {
            $this->logger->warn(\sprintf('Failed to fetch stream preview image: %s', $ex->getMessage()));
            return null;
        }
    }

    /**
     * Posts a new live notification with ?wait=true and returns the Discord message ID.
     *
     * @param array<string, mixed> $stream
     * @param array<string, mixed>|null $user
     * @param array{bytes: string, hash: string}|null $preview
     */
    public function sendLiveNotification(array $stream, ?array $user = null, ?array $preview = null): ?string
    {
        $username  = $this->resolveUsername($stream, $user);
        $game_name = (string) ($stream['game_name'] ?? 'Unknown');

        [$embed, $attachments] = $this->buildLiveEmbedAndAttachments($stream, $user, $preview);

        $payload = $this->buildBasePayload(
            content: \sprintf('**%s** just went live streaming **%s**!', $username, $game_name),
            embed: $embed,
        );

        $response   = $this->sendRequest('POST', $this->base_webhook_url . '?wait=true', $payload, $attachments);
        $decoded    = \json_decode((string) $response->getBody(), true);
        $message_id = $decoded['id'] ?? null;

        return \is_string($message_id) && $message_id !== '' ? $message_id : null;
    }

    /**
     * Refreshes the embed metadata (viewers, title, game) and preview screenshot on an active live message.
     * Returns true on success, or null if the message no longer exists (404).
     *
     * @param array<string, mixed> $stream
     * @param array<string, mixed>|null $user
     * @param array{bytes: string, hash: string}|null $preview
     */
    public function editLiveNotification(string $message_id, array $stream, ?array $user = null, ?array $preview = null): ?bool
    {
        $username  = $this->resolveUsername($stream, $user);
        $game_name = (string) ($stream['game_name'] ?? 'Unknown');

        [$embed, $attachments] = $this->buildLiveEmbedAndAttachments($stream, $user, $preview);

        $payload = $this->buildBasePayload(
            content: \sprintf('**%s** is live streaming **%s**!', $username, $game_name),
            embed: $embed,
        );

        // Replace previous attachments cleanly with the updated live icon + preview screenshot
        $payload['attachments'] = [];

        try {
            $url = $this->base_webhook_url . '/messages/' . \urlencode($message_id);
            $this->sendRequest('PATCH', $url, $payload, $attachments);

            return true;
        } catch (ClientException $ex) {
            if ($ex->getResponse()->getStatusCode() === 404) {
                $this->logger->warn(\sprintf('Discord message %s was already deleted; skipping future updates.', $message_id));
                return null;
            }
            throw $ex;
        }
    }

    /**
     * Edits the existing Discord webhook message once the stream goes offline.
     *
     * @param array<string, mixed> $stream
     * @param array<string, mixed>|null $user
     */
    public function editOfflineNotification(string $message_id, array $stream, ?array $user = null): bool
    {
        $username  = $this->resolveUsername($stream, $user);
        $game_name = (string) ($stream['game_name'] ?? 'Unknown');

        $embed   = $this->buildEmbed($stream, $user, is_live: false);
        $payload = $this->buildBasePayload(
            content: \sprintf('**%s** was live streaming **%s**', $username, $game_name),
            embed: $embed,
        );

        // Clear existing attachments (live.png and preview_*.jpg) from the message
        $payload['attachments'] = [];

        try {
            $url = $this->base_webhook_url . '/messages/' . \urlencode($message_id);
            $this->sendRequest('PATCH', $url, $payload);

            return true;
        } catch (ClientException $ex) {
            if ($ex->getResponse()->getStatusCode() === 404) {
                $this->logger->warn(\sprintf('Discord message %s was already deleted; clearing from state.', $message_id));
                return true;
            }
            throw $ex;
        }
    }

    /**
     * Deletes an existing Discord webhook message.
     */
    public function deleteNotification(string $message_id): bool
    {
        try {
            $url = $this->base_webhook_url . '/messages/' . \urlencode($message_id);
            $this->sendRequest('DELETE', $url);

            return true;
        } catch (ClientException $ex) {
            if ($ex->getResponse()->getStatusCode() === 404) {
                $this->logger->warn(\sprintf('Discord message %s was already deleted; clearing from state.', $message_id));
                return true;
            }
            throw $ex;
        }
    }

    /**
     * @param array<string, mixed> $stream
     * @param array<string, mixed>|null $user
     * @param array{bytes: string, hash: string}|null $preview
     * @return array{0: array<string, mixed>, 1: list<array{path?: string, contents?: string, filename: string, mime: string}>}
     */
    private function buildLiveEmbedAndAttachments(array $stream, ?array $user, ?array $preview): array
    {
        $embed       = $this->buildEmbed($stream, $user, is_live: true);
        $attachments = [];

        if (\is_file(self::LIVE_ICON_PATH)) {
            $embed['thumbnail'] = ['url' => 'attachment://live.png'];
            $attachments[]      = [
                'path'     => self::LIVE_ICON_PATH,
                'filename' => 'live.png',
                'mime'     => 'image/png',
            ];
        }

        if ($preview !== null) {
            $filename       = 'preview_' . \substr($preview['hash'], 0, 12) . '.jpg';
            $embed['image'] = ['url' => 'attachment://' . $filename];
            $attachments[]  = [
                'contents' => $preview['bytes'],
                'filename' => $filename,
                'mime'     => 'image/jpeg',
            ];
        } else {
            $thumbnail = (string) ($stream['thumbnail_url'] ?? '');
            if ($thumbnail !== '') {
                $thumbnail      = \str_replace(['{width}', '{height}'], ['1280', '720'], $thumbnail);
                $embed['image'] = ['url' => $thumbnail . '?t=' . \time()];
            }
        }

        return [$embed, $attachments];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<array{path?: string, contents?: string, filename: string, mime: string}> $attachments
     */
    private function sendRequest(string $method, string $url, ?array $payload = null, array $attachments = []): ResponseInterface
    {
        if ($payload === null) {
            return $this->http_client->request($method, $url);
        }

        if ($attachments === []) {
            return $this->http_client->request($method, $url, ['json' => $payload]);
        }

        $multipart = [
            [
                'name'     => 'payload_json',
                'contents' => \json_encode($payload, \JSON_THROW_ON_ERROR),
                'headers'  => ['Content-Type' => 'application/json'],
            ],
        ];

        foreach ($attachments as $index => $attachment) {
            $contents = $attachment['contents'] ?? null;
            if ($contents === null && isset($attachment['path'])) {
                $contents = \fopen($attachment['path'], 'r');
                if ($contents === false) {
                    throw new \RuntimeException(\sprintf('Unable to open asset file: %s', $attachment['path']));
                }
            }

            $multipart[] = [
                'name'     => \sprintf('files[%d]', $index),
                'contents' => $contents,
                'filename' => $attachment['filename'],
                'headers'  => ['Content-Type' => $attachment['mime']],
            ];
        }

        return $this->http_client->request($method, $url, ['multipart' => $multipart]);
    }

    /**
     * @param array<string, mixed> $stream
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>
     */
    private function buildEmbed(array $stream, ?array $user, bool $is_live): array
    {
        $username     = $this->resolveUsername($stream, $user);
        $user_login   = (string) ($stream['user_login'] ?? $user['login'] ?? '');
        $title        = (string) ($stream['title'] ?? 'Live Stream');
        $game_name    = (string) ($stream['game_name'] ?? 'Unknown');
        $viewer_count = (int) ($stream['viewer_count'] ?? 0);
        $stream_url   = 'https://twitch.tv/' . $user_login;
        $avatar_url   = (string) ($user['profile_image_url'] ?? '');

        $started_at_raw = (string) ($stream['started_at'] ?? '');
        $started_ts     = $started_at_raw !== '' ? (\strtotime($started_at_raw) ?: \time()) : \time();

        $fields = [
            [
                'name'   => 'Game',
                'value'  => $game_name,
                'inline' => true,
            ],
            [
                'name'   => 'Language',
                'value'  => $this->formatLanguage((string) ($stream['language'] ?? '')),
                'inline' => true,
            ],
        ];

        if ($is_live) {
            $fields[] = [
                'name'   => 'Viewers',
                'value'  => \number_format($viewer_count),
                'inline' => true,
            ];
        } else {
            $fields[] = [
                'name'   => 'Duration',
                'value'  => $this->formatDuration(\max(0, \time() - $started_ts)),
                'inline' => true,
            ];
        }

        $embed = [
            'title'     => $title,
            'url'       => $stream_url,
            'color'     => $is_live ? self::COLOR_LIVE : self::COLOR_OFFLINE,
            'timestamp' => \date('c', $started_ts),
            'footer'    => [
                'text' => $is_live ? 'Live on Twitch' : 'Stream ended',
            ],
            'fields'    => $fields,
        ];

        if ($is_live) {
            $embed['author'] = [
                'name'     => $username,
                'url'      => $stream_url,
                'icon_url' => $avatar_url,
            ];
        } else {
            $embed['thumbnail'] = ['url' => $avatar_url];
        }

        return $embed;
    }

    /**
     * @param array<string, mixed> $embed
     * @return array<string, mixed>
     */
    private function buildBasePayload(string $content, array $embed): array
    {
        $payload = [
            'content' => $content,
            'embeds'  => [$embed],
        ];

        if ($this->username !== null && $this->username !== '') {
            $payload['username'] = $this->username;
        }

        if ($this->avatar_url !== null && $this->avatar_url !== '') {
            $payload['avatar_url'] = $this->avatar_url;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $stream
     * @param array<string, mixed>|null $user
     */
    private function resolveUsername(array $stream, ?array $user): string
    {
        return (string) ($stream['user_name'] ?? $user['display_name'] ?? 'Unknown Streamer');
    }

    private function formatLanguage(string $language_code): string
    {
        $normalized = \strtolower(\trim($language_code));
        if ($normalized === '') {
            return 'Unknown';
        }

        return $this->languages[$normalized] ?? \strtoupper($normalized);
    }

    private function formatDuration(int $seconds): string
    {
        $hours   = \intdiv($seconds, 3600);
        $minutes = \intdiv($seconds % 3600, 60);

        if ($hours > 0) {
            return \sprintf('%dh %dm', $hours, $minutes);
        }

        return \sprintf('%dm', \max(1, $minutes));
    }
}
