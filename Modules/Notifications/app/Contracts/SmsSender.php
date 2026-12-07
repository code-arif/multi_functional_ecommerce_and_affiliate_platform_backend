<?php

namespace Modules\Notifications\Contracts;

interface SmsSender
{
    /** @throws \RuntimeException when the provider rejects the message */
    public function send(string $to, string $message): void;
}
