<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Exception;

final class ChatGPTLoginRequired extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('ChatGPT sign-in required. Run codex login and choose ChatGPT.');
    }
}
