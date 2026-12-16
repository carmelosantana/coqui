<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Api;

use CoquiBot\Coqui\Agent\TurnWorker;
use CoquiBot\Coqui\Config\BootManager;
use CoquiBot\Coqui\Config\OpenClawConfig;

final readonly class ChatApi
{
    public function __construct(private BootManager $boot, private OpenClawConfig $config) {}

    /** @return array{int, array<string, mixed>} */
    public function handle(string $method, string $path, string $raw): array
    {
        $storage = $this->boot->storage;
        $model = $this->config->resolveModel($this->config->getPrimaryModel() ?: 'codex/default');
        if ($method === 'GET' && $path === '/api/v1/health') {
            return [200, ['status' => 'ok']];
        }
        $body = [];
        if ($method === 'POST' && $raw !== '') {
            if (strlen($raw) > 131072) {
                return [413, ['error' => 'Request too large']];
            }
            $json = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
            if (!$json instanceof \stdClass) {
                return [400, ['error' => 'Expected an object']];
            }
            $body = (array) $json;
        }
        if ($path === '/api/v1/sessions') {
            return match ($method) {
                'GET' => [200, ['sessions' => $storage->sessions()]],
                'POST' => $body === []
                    ? [201, ['id' => $storage->createSession($model), 'model' => $model]]
                    : [400, ['error' => 'Session settings are server-controlled']],
                default => [405, ['error' => 'Unsupported method']],
            };
        }

        if (!preg_match('~^/api/v1/sessions/([a-f0-9]{32})(?:/(messages|turns|children)(?:/([a-f0-9]{32}))?)?$~D', $path, $match)) {
            return [404, ['error' => 'Unknown endpoint']];
        }
        $id = $match[1];
        $section = $match[2] ?? '';
        $session = $storage->session($id);
        unset($session['thread_id']);
        if (isset($match[3])) {
            return $section === 'turns' && $method === 'GET'
                ? [200, $storage->turn($id, $match[3])] : [404, ['error' => 'Unknown endpoint']];
        }
        if ($method === 'GET') {
            return match ($section) {
                'messages' => [200, ['messages' => $storage->loadConversation($id)->toArray()]],
                'turns' => [200, ['turns' => $storage->turns($id)]],
                'children' => [200, ['children' => $storage->children($id)]],
                default => [200, $session + ['turns' => $storage->turns($id), 'children' => $storage->children($id)]],
            };
        }
        if ($method !== 'POST' || $section !== 'messages') {
            return [405, ['error' => 'Unsupported method']];
        }
        if ($session['parent_id'] !== null || $session['model'] !== $model) {
            return [409, ['error' => 'Session is read-only on this server']];
        }

        $prompt = $body['prompt'] ?? null;
        $key = $body['request_id'] ?? null;
        if (!is_string($prompt) || trim($prompt) === '' || array_diff(array_keys($body), ['prompt', 'request_id'])
            || ($key !== null && (!is_string($key) || !preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D', $key)))) {
            return [400, ['error' => 'Expected a prompt and optional request_id']];
        }
        $worker = new TurnWorker($storage, $this->boot->workspace, $this->config);
        try {
            $turn = $worker->submit($id, $prompt, $key);
            return [202, $storage->turn($id, $turn)];
        } catch (\DomainException $e) {
            if ($key !== null) {
                foreach ($storage->turns($id) as $previous) {
                    if ($previous['request_id'] === $key && $previous['prompt'] === $prompt) {
                        return [200, $previous];
                    }
                }
            }
            throw $e;
        }
    }
}
