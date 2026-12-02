<?php

declare(strict_types=1);

namespace Yani\DiscordTwitchLiveBot;

final class Logger
{
    public function info(string $message): void
    {
        $this->write('INFO', $message);
    }

    public function warn(string $message): void
    {
        $this->write('WARN', $message);
    }

    public function error(string $message): void
    {
        $this->write('ERROR', $message);
    }

    private function write(string $level, string $message): void
    {
        $timestamp = \date('Y-m-d H:i:s');
        \fwrite(\STDOUT, \sprintf("[%s] [%s] %s\n", $timestamp, $level, $message));
    }
}
