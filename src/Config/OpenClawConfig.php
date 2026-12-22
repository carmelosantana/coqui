<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Config;

use CarmeloSantana\PHPAgents\Config\ModelDefinition;
use CarmeloSantana\PHPAgents\Contract\ConfigInterface;
use CoquiBot\Coqui\Contract\CoquiDefaults;
use CoquiBot\Coqui\Exception\ConfigNotFoundException;

final class OpenClawConfig implements ConfigInterface
{
    /** @var array<string, mixed> */
    private array $data;

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, ModelDefinition> */
    private array $modelDefinitions = [];

    public static function fromFile(string $path): self
    {
        if (!file_exists($path)) {
            throw ConfigNotFoundException::forPath($path);
        }

        $json = file_get_contents($path);
        if ($json === false) {
            throw ConfigNotFoundException::unreadable($path);
        }

        $data = json_decode($json, true, CoquiDefaults::JSON_DECODE_DEPTH, JSON_THROW_ON_ERROR);

        return new self($data, realpath($path) ?: $path);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(array $data, public readonly ?string $path = null)
    {
        $this->data = $data;
        $this->buildAliasMap();
        $this->buildModelDefinitions();
    }

    public function withSandbox(): self
    {
        $copy = clone $this;
        $copy->data['tools']['sandbox'] = true;
        return $copy;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $keys = explode('.', $key);
        $value = $this->data;

        foreach ($keys as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    public function has(string $key): bool
    {
        $keys = explode('.', $key);
        $value = $this->data;

        foreach ($keys as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return false;
            }
            $value = $value[$segment];
        }

        return true;
    }

    public function resolveModel(string $modelOrAlias): string
    {
        return $this->aliases[$modelOrAlias] ?? $modelOrAlias;
    }

    public function getPrimaryModel(): string
    {
        $primary = $this->get('agents.defaults.model.primary', '');

        return is_string($primary) ? $primary : '';
    }

    public function getImageModel(): ?string
    {
        $model = $this->get('agents.defaults.model.imageModel');

        return is_string($model) ? $model : null;
    }

    /**
     * @return string[]
     */
    public function getImageFallbacks(): array
    {
        $fallbacks = $this->get('agents.defaults.model.imageFallbacks', []);

        return is_array($fallbacks) ? array_values(array_filter($fallbacks, 'is_string')) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getImageProviders(): array
    {
        $providers = $this->get('images.providers', []);

        return is_array($providers) ? $providers : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getImageConfig(): array
    {
        $config = [
            'primary' => $this->getImageModel(),
            'fallbacks' => $this->getImageFallbacks(),
            'providers' => $this->getImageProviders(),
        ];

        $ownerName = $this->get('images.ownerName');
        if (is_string($ownerName) && trim($ownerName) !== '') {
            $config['ownerName'] = trim($ownerName);
        }

        return array_filter(
            $config,
            static fn(mixed $value): bool => $value !== null,
        );
    }
    public function getProviderConfig(string $provider): array
    {
        $config = $this->get("models.providers.{$provider}", []);

        return is_array($config) ? $config : [];
    }

    public function getModelDefinition(string $model): ?ModelDefinition
    {
        return $this->modelDefinitions[$model] ?? null;
    }

    /**
     * Apply a single setting to a model entry in place.
     *
     * Mutates this shared runtime instance so long-lived consumers
     * (ProviderFactory, AgentRunner) pick up the change on the next
     * provider construction without a restart. Pass null to remove
     * the key. Returns false when the model entry does not exist.
     */
    public function applyModelSetting(string $provider, string $modelId, string $key, mixed $value): bool
    {
        $models = $this->data['models']['providers'][$provider]['models'] ?? null;
        if (!is_array($models)) {
            return false;
        }

        foreach ($models as $index => $modelData) {
            if (!is_array($modelData) || ($modelData['id'] ?? null) !== $modelId) {
                continue;
            }

            if ($value === null) {
                unset($this->data['models']['providers'][$provider]['models'][$index][$key]);
            } else {
                $this->data['models']['providers'][$provider]['models'][$index][$key] = $value;
            }

            $this->modelDefinitions["{$provider}/{$modelId}"] = ModelDefinition::fromOpenClaw(
                $provider,
                $this->data['models']['providers'][$provider]['models'][$index],
            );

            return true;
        }

        return false;
    }
    private function buildAliasMap(): void
    {
        $models = $this->get('agents.defaults.models', []);

        if (!is_array($models)) {
            return;
        }

        foreach ($models as $fullModel => $config) {
            if (is_array($config) && isset($config['alias']) && is_string($config['alias'])) {
                $this->aliases[$config['alias']] = $fullModel;
            }
        }
    }

    private function buildModelDefinitions(): void
    {
        $providers = $this->get('models.providers', []);

        if (!is_array($providers)) {
            return;
        }

        foreach ($providers as $providerName => $providerConfig) {
            if (!is_array($providerConfig) || !isset($providerConfig['models'])) {
                continue;
            }

            $models = $providerConfig['models'];
            if (!is_array($models)) {
                continue;
            }

            foreach ($models as $modelData) {
                if (!is_array($modelData) || !isset($modelData['id'])) {
                    continue;
                }

                $fullId = "{$providerName}/{$modelData['id']}";
                $this->modelDefinitions[$fullId] = ModelDefinition::fromOpenClaw(
                    $providerName,
                    $modelData,
                );
            }
        }
    }
}
