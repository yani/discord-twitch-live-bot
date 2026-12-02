# Discord Twitch Live Bot

A lightweight PHP bot running in Docker that monitors specific Twitch game categories and posts live stream notifications to a Discord channel via webhook.

Built for small and niche gaming communities to keep track of everyone streaming their favorite game.

> **Note:** This project was mostly generated with the assistance of AI. 

## Features

- **Category Monitoring:** Tracks one or multiple Twitch game/category IDs simultaneously.
- **Live Embed Updates:** Automatically updates active Discord embeds with current stream info (title, viewer count, thumbnail, etc.).
- **Offline Status:** Edits the Discord message to mark the stream as offline once the broadcast ends.
- **Persistent State:** Saves message/stream state in a `/data` volume so container restarts won't cause duplicate posts.
- **Configurable Timing:** Fine-tune polling intervals, stream start delays, offline grace periods, and embed refresh rates.

## Quick Start (Docker Compose)

1. Create a `docker-compose.yml` file with the following configuration:

```yaml
services:
  discord-twitch-live-bot:
    image: yanikore/discord-twitch-live-bot:latest
    container_name: discord-twitch-live-bot
    restart: unless-stopped
    environment:
      TWITCH_CLIENT_ID: "<CLIENT_ID>"
      TWITCH_CLIENT_SECRET: "<CLIENT_SECRET>"
      TWITCH_MONITOR_CATEGORIES: "16169,4411,118212"
      DISCORD_WEBHOOK_URL: "<WEBHOOK_URL>"
      DISCORD_USERNAME: "Twitch"
      DISCORD_AVATAR_URL: "https://i.imgur.com/WpVEvel.png"
      # POLL_INTERVAL_SECONDS: "5"
      # STREAM_DELAY_SECONDS: "0"
      # OFFLINE_GRACE_SECONDS: "15"
      # EMBED_REFRESH_SECONDS: "60"
    volumes:
      - ./data:/data
    healthcheck:
      test: ["CMD-SHELL", "test $(( $(date +%s) -$(stat -c %Y /tmp/bot_heartbeat) )) -lt 120"]
      interval: 30s
      timeout: 5s
      retries: 3
      start_period: 15s
```

2. Start the container:

```bash
docker compose up -d
```

## Configuration

| Variable | Required | Default | Description |
| :--- | :---: | :--- | :--- |
| `TWITCH_CLIENT_ID` | **Yes** | - | Your Twitch Developer Application Client ID. |
| `TWITCH_CLIENT_SECRET` | **Yes** | - | Your Twitch Developer Application Client Secret. |
| `TWITCH_MONITOR_CATEGORIES` | **Yes** | - | Comma-separated list of Twitch Game/Category IDs to monitor. |
| `DISCORD_WEBHOOK_URL` | **Yes** | - | The target Discord channel webhook URL. |
| `DISCORD_USERNAME` | **Yes** | - | Custom display name for the webhook bot. |
| `DISCORD_AVATAR_URL` | **Yes** | - | Custom avatar image URL for the webhook bot. |
| `POLL_INTERVAL_SECONDS` | No | `5` | How often (in seconds) to query the Twitch API for stream changes. |
| `STREAM_DELAY_SECONDS` | No | `0` | Delay (in seconds) before posting a newly detected live stream. |
| `OFFLINE_GRACE_SECONDS` | No | `15` | Grace period (in seconds) before marking a stream offline (prevents brief disconnects from triggering offline edits). |
| `EMBED_REFRESH_SECONDS` | No | `60` | How often (in seconds) to update active stream embeds with fresh metadata/thumbnails. |

### Getting Required Credentials & IDs

- **Twitch Credentials:** Register an application in the [Twitch Developer Console](https://dev.twitch.tv/console/apps) to get your `Client ID` and `Client Secret`.
- **Twitch Category IDs:** You can find a game's numeric Category ID via the Twitch API (`GET https://api.twitch.tv/helix/games?name=<GameName>`, which requires an OAuth App Access Token generated using your Client ID and Client Secret) or third-party Twitch database lookup tools.
- **Discord Webhook:** In Discord, go to **Channel Settings → Integrations → Webhooks → New Webhook** and copy the Webhook URL.

## Maintainer: Build & Push

```bash
# Build the image
docker build -t yanikore/discord-twitch-live-bot:latest .

# Push to Docker Hub
docker push yanikore/discord-twitch-live-bot:latest
```