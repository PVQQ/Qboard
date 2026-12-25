<?php

namespace Plugin\Telegram;

final class Markdown
{
    /** TelegramService::sendMessage() already escapes underscores. */
    public static function escape(string $text): string
    {
        return str_replace(['*', '`', '['], ['\*', '\`', '\['], $text);
    }
}
