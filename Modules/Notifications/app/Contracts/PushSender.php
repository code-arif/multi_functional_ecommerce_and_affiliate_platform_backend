<?php

namespace Modules\Notifications\Contracts;

interface PushSender
{
    /**
     * @throws \RuntimeException when the provider rejects the message
     */
    public function send(string $userId, string $title, string $body, array $data = []): void;
}
