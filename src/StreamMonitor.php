<?php

declare(strict_types=1);

namespace Yani\DiscordTwitchLiveBot;

final class StreamMonitor
{
    /**
     * @param list<string> $category_ids
     */
    public function __construct(
        private readonly TwitchClient $twitch_client,
        private readonly DiscordNotifier $discord_notifier,
        private readonly StateStorage $state_storage,
        private readonly Logger $logger,
        private readonly array $category_ids,
        private readonly int $verification_delay_seconds = 120,
        private readonly int $offline_grace_seconds = 30,
        private readonly int $embed_refresh_seconds = 60,
    ) {
    }

    public function poll(): void
    {
        $state   = $this->state_storage->load();
        $pending = $state['pending'];
        $active  = $state['active'];
        $changed = false;
        $now     = \time();

        // 0. Remove pending & active entries for categories no longer configured
        foreach ($pending as $user_id => $entry) {
            $user_id = (string)$user_id;
            $game_id = (string) ($entry['stream']['game_id'] ?? '');

            if (!\in_array($game_id, $this->category_ids, true)) {
                $user_name = (string) ($entry['stream']['user_name'] ?? $user_id);
                $this->logger->info(\sprintf(
                    'Discarding pending stream %s: category %s is no longer monitored.',
                    $user_name,
                    $game_id !== '' ? $game_id : 'unknown'
                ));
                unset($pending[$user_id]);
                $changed = true;
            }
        }

        foreach ($active as $user_id => $entry) {
            $user_id = (string)$user_id;
            $game_id = (string) ($entry['stream']['game_id'] ?? '');

            if (!\in_array($game_id, $this->category_ids, true)) {
                $user_name  = (string) ($entry['stream']['user_name'] ?? $user_id);
                $message_id = (string) ($entry['message_id'] ?? '');

                $this->logger->info(\sprintf(
                    'Removing active stream %s: category %s is no longer monitored.',
                    $user_name,
                    $game_id !== '' ? $game_id : 'unknown'
                ));

                if ($message_id !== '') {
                    if ($this->discord_notifier->deleteNotification($message_id)) {
                        $this->logger->info(\sprintf('Deleted Discord message %s for %s.', $message_id, $user_name));
                        unset($active[$user_id]);
                        $changed = true;
                    }
                } else {
                    unset($active[$user_id]);
                    $changed = true;
                }
            }
        }

        if ($changed) {
            $this->state_storage->save([
                    'pending' => $pending,
                    'active'  => $active,
                ]);
            $changed = false;
        }

        $live_streams = $this->twitch_client->getStreams($this->category_ids);

        // Index live streams by user_id
        $live_by_user = [];
        foreach ($live_streams as $stream) {
            $user_id = (string) ($stream['user_id'] ?? '');
            if ($user_id !== '') {
                $live_by_user[$user_id] = $stream;
            }
        }

        // Fallback: directly query any tracked users missing from the category response
        $missing_user_ids = [];
        foreach (\array_keys($pending) as $user_id) {
            $user_id = (string)$user_id;
            if (!isset($live_by_user[$user_id])) {
                $missing_user_ids[] = $user_id;
            }
        }
        foreach (\array_keys($active) as $user_id) {
            $user_id = (string)$user_id;
            if (!isset($live_by_user[$user_id])) {
                $missing_user_ids[] = $user_id;
            }
        }

        if ($missing_user_ids !== []) {
            foreach ($this->twitch_client->getStreamsByUserIds($missing_user_ids) as $stream) {
                $user_id = (string) ($stream['user_id'] ?? '');
                $game_id = (string) ($stream['game_id'] ?? '');
                if ($user_id !== '' && \in_array($game_id, $this->category_ids, true)) {
                    $live_by_user[$user_id] = $stream;
                }
            }
        }

        // 1. Evaluate currently live streams
        foreach ($live_by_user as $user_id => $stream) {
            $user_id   = (string)$user_id;
            $user_name = (string) ($stream['user_name'] ?? 'Unknown');
            $game_name = (string) ($stream['game_name'] ?? 'Unknown');

            // Already posted to Discord -> refresh embed (viewers, title, screenshot) on interval
            if (isset($active[$user_id])) {
                $active[$user_id]['last_seen_at'] = $now;
                $active[$user_id]['stream']       = $stream;
                unset($active[$user_id]['offline_logged']);
                $changed = true;

                $message_id        = (string) ($active[$user_id]['message_id'] ?? '');
                $last_embed_update = (int) ($active[$user_id]['embed_updated_at'] ?? $active[$user_id]['posted_at'] ?? 0);

                if ($message_id !== '' && ($now - $last_embed_update) >= $this->embed_refresh_seconds) {
                    $preview   = $this->discord_notifier->fetchStreamPreview($stream);
                    $refreshed = $this->discord_notifier->editLiveNotification(
                        $message_id,
                        $stream,
                        $active[$user_id]['user'] ?? null,
                        $preview,
                    );

                    $active[$user_id]['embed_updated_at'] = \time();

                    if ($refreshed === null) {
                        $active[$user_id]['message_id'] = '';
                    } elseif ($refreshed === true) {
                        if ($preview !== null) {
                            $active[$user_id]['preview_hash'] = $preview['hash'];
                        }
                        $viewer_count = (int) ($stream['viewer_count'] ?? 0);
                        $this->logger->info(\sprintf(
                            'Refreshed embed for %s (%d viewers, message ID: %s).',
                            $user_name,
                            $viewer_count,
                            $message_id
                        ));
                    }
                }

                continue;
            }

            // First time seeing this stream -> queue for verification
            if (!isset($pending[$user_id])) {
                $pending[$user_id] = [
                    'first_seen_at' => $now,
                    'last_seen_at'  => $now,
                    'stream'        => $stream,
                ];
                $changed = true;
                $this->logger->info(\sprintf(
                    'New stream detected: %s (%s). Waiting %ds before posting...',
                    $user_name,
                    $game_name,
                    $this->verification_delay_seconds
                ));
                continue;
            }

            // Update latest stream metadata (e.g. fresh screenshot/title) while waiting
            $pending[$user_id]['last_seen_at'] = $now;
            $pending[$user_id]['stream']       = $stream;
            $elapsed = $now - (int) $pending[$user_id]['first_seen_at'];

            if ($elapsed < $this->verification_delay_seconds) {
                $changed = true;
                continue;
            }

            // Delay passed and stream is still in a monitored category -> notify Discord
            $this->logger->info(\sprintf('Stream verified after %ds: %s (%s). Posting to Discord...', $elapsed, $user_name, $game_name));

            $user       = $this->twitch_client->getUser($user_id);
            $preview    = $this->discord_notifier->fetchStreamPreview($stream);
            $message_id = $this->discord_notifier->sendLiveNotification($stream, $user, $preview);

            if ($message_id !== null) {
                $posted_at = \time();
                $active[$user_id] = [
                    'message_id'       => $message_id,
                    'posted_at'        => $posted_at,
                    'last_seen_at'     => $posted_at,
                    'embed_updated_at' => $posted_at,
                    'preview_hash'     => $preview['hash'] ?? '',
                    'stream'           => $stream,
                    'user'             => $user,
                ];
                unset($pending[$user_id]);
                $changed = true;
                $this->logger->info(\sprintf('Posted live notification for %s (message ID: %s).', $user_name, $message_id));
            } else {
                $this->logger->error(\sprintf('Failed to post Discord notification for %s (no message ID returned).', $user_name));
            }
        }

        // 2. Drop pending streams that went offline or switched categories past the grace window
        foreach ($pending as $user_id => $entry) {
            $user_id = (string)$user_id;
            if (isset($live_by_user[$user_id])) {
                continue;
            }

            $last_seen_at = (int) ($entry['last_seen_at'] ?? $entry['first_seen_at'] ?? $now);
            if (($now - $last_seen_at) < $this->offline_grace_seconds) {
                continue;
            }

            $user_name = (string) ($entry['stream']['user_name'] ?? $user_id);
            $this->logger->info(\sprintf('Pending stream %s ended or switched category before verification. Discarding.', $user_name));
            unset($pending[$user_id]);
            $changed = true;
        }

        // 3. Check active streams that are no longer live
        foreach ($active as $user_id => $entry) {
            $user_id = (string)$user_id;
            if (isset($live_by_user[$user_id])) {
                continue;
            }

            $user_name   = (string) ($entry['stream']['user_name'] ?? $user_id);
            $offline_for = $now - (int) ($entry['last_seen_at'] ?? $now);

            if ($offline_for < $this->offline_grace_seconds) {
                if (empty($entry['offline_logged'])) {
                    $this->logger->info(\sprintf(
                        '%s appears offline. Waiting %ds grace period before updating Discord...',
                        $user_name,
                        $this->offline_grace_seconds
                    ));
                    $active[$user_id]['offline_logged'] = true;
                    $changed = true;
                }
                continue;
            }

            $message_id = (string) ($entry['message_id'] ?? '');
            $this->logger->info(\sprintf('%s went offline. Editing Discord message %s...', $user_name, $message_id));

            if ($message_id !== '') {
                $edited = $this->discord_notifier->editOfflineNotification(
                    $message_id,
                    $entry['stream'] ?? [],
                    $entry['user'] ?? null,
                );

                if ($edited) {
                    unset($active[$user_id]);
                    $changed = true;
                    $this->logger->info(\sprintf('Updated Discord message %s to offline state for %s.', $message_id, $user_name));
                }
            } else {
                unset($active[$user_id]);
                $changed = true;
            }
        }

        if ($changed) {
            $this->state_storage->save([
                    'pending' => $pending,
                    'active'  => $active,
                ]);
        }
    }
}
