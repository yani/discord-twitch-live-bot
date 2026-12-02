<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Yani\DiscordTwitchLiveBot\DiscordNotifier;
use Yani\DiscordTwitchLiveBot\Logger;
use Yani\DiscordTwitchLiveBot\StateStorage;
use Yani\DiscordTwitchLiveBot\StreamMonitor;
use Yani\DiscordTwitchLiveBot\TwitchClient;

$logger = new Logger();

$env = static function (string $key, ?string $default = null): ?string {
    $value = $_ENV[$key] ?? \getenv($key);
    if ($value === false || $value === null || \trim((string) $value) === '') {
        return $default;
    }
    return \trim((string) $value);
};

$twitch_client_id     = $env('TWITCH_CLIENT_ID');
$twitch_client_secret = $env('TWITCH_CLIENT_SECRET');
$discord_webhook_url  = $env('DISCORD_WEBHOOK_URL');
$categories_raw       = $env('TWITCH_MONITOR_CATEGORIES');

if ($twitch_client_id === null || $twitch_client_secret === null || $discord_webhook_url === null || $categories_raw === null) {
    $logger->error('Missing required environment variables: TWITCH_CLIENT_ID, TWITCH_CLIENT_SECRET, DISCORD_WEBHOOK_URL, TWITCH_MONITOR_CATEGORIES.');
    exit(1);
}

$category_ids = \array_values(\array_filter(
    \array_map('trim', \explode(',', $categories_raw)),
    static fn (string $id): bool => $id !== ''
));

if ($category_ids === []) {
    $logger->error('TWITCH_MONITOR_CATEGORIES must contain at least one valid Twitch category ID.');
    exit(1);
}

$languages_file = $env('LANGUAGES_FILE', __DIR__ . '/languages.php');
$languages      = \is_file($languages_file) ? require $languages_file : [];
if (!\is_array($languages)) {
    $languages = [];
}

$poll_interval_seconds      = \max(5, (int) ($env('POLL_INTERVAL_SECONDS', '5')));
$verification_delay_seconds = \max(0, (int) ($env('STREAM_DELAY_SECONDS', '0')));
$offline_grace_seconds      = \max(0, (int) ($env('OFFLINE_GRACE_SECONDS', '15')));
$embed_refresh_seconds      = \max(15, (int) ($env('EMBED_REFRESH_SECONDS', '60')));
$state_file                 = $env('STATE_FILE', '/data/state.json');
$heartbeat_file             = '/tmp/bot_heartbeat';

$twitch_client = new TwitchClient($twitch_client_id, $twitch_client_secret);

$discord_notifier = new DiscordNotifier(
    webhook_url: $discord_webhook_url,
    username:    $env('DISCORD_USERNAME'),
    avatar_url:  $env('DISCORD_AVATAR_URL'),
    languages:   $languages,
    logger:      $logger,
);

$monitor = new StreamMonitor(
    twitch_client             : $twitch_client,
    discord_notifier          : $discord_notifier,
    state_storage             : new StateStorage($state_file),
    logger                    : $logger,
    category_ids              : $category_ids,
    verification_delay_seconds: $verification_delay_seconds,
    offline_grace_seconds     : $offline_grace_seconds,
    embed_refresh_seconds     : $embed_refresh_seconds
);

// Graceful shutdown handling for Docker SIGTERM/SIGINT
$should_run = true;
if (\function_exists('pcntl_async_signals')) {
    \pcntl_async_signals(true);
    $shutdown_handler = static function () use (&$should_run, $logger): void {
        $logger->info('Shutdown signal received. Exiting cleanly...');
        $should_run = false;
    };
    \pcntl_signal(\SIGTERM, $shutdown_handler);
    \pcntl_signal(\SIGINT, $shutdown_handler);
}

$logger->info(\sprintf(
    'DiscordTwitchLiveBot started. Monitoring categories [%s] every %ds (delay: %ds, offline grace: %ds, embed refresh: %ds).',
    \implode(', ', $category_ids),
    $poll_interval_seconds,
    $verification_delay_seconds,
    $offline_grace_seconds,
    $embed_refresh_seconds
));

$consecutive_errors = 0;

while ($should_run) {
    try {
        $monitor->poll();
        $consecutive_errors = 0;
        \touch($heartbeat_file);
    } catch (\Throwable $ex) {
        $consecutive_errors++;
        $logger->error(\sprintf('Poll error (%d/5): %s', $consecutive_errors, $ex->getMessage()));

        // Exit non-zero after 5 consecutive failures so Docker restarts the container
        if ($consecutive_errors >= 5) {
            $logger->error('Too many consecutive failures. Exiting for container restart.');
            exit(1);
        }
    }

    // Sleep in 1s increments so SIGTERM interrupts immediately
    for ($i = 0; $i < $poll_interval_seconds && $should_run; $i++) {
        \sleep(1);
    }
}
