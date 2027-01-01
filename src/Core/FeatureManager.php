<?php

declare(strict_types=1);

namespace kintai\Core;

final class FeatureManager
{
    private array $enabledFeatures = [];

    public function __construct(array $enabledFeatures = [], private readonly ?array $allowedFeatures = null)
    {
        $this->enabledFeatures = $enabledFeatures;
    }

    /**
     * Check if a specific feature or bundle is enabled.
     */
    public function isEnabled(string $feature): bool
    {
        return in_array($feature, $this->enabledFeatures, true) && $this->isAllowed($feature);
    }

    public function isAllowed(string $feature): bool
    {
        return $this->allowedFeatures === null || in_array($feature, $this->allowedFeatures, true);
    }

    /**
     * Enable a feature dynamically (e.g. after verifying a license).
     */
    public function enable(string $feature): void
    {
        if (!$this->isAllowed($feature)) {
            throw new \DomainException("La licence active n'autorise pas le bundle [{$feature}].");
        }
        if (!$this->isEnabled($feature)) {
            $this->enabledFeatures[] = $feature;
        }
    }

    /**
     * Get all enabled features.
     */
    public function getEnabledFeatures(): array
    {
        return array_values(array_filter($this->enabledFeatures, fn(string $feature): bool => $this->isAllowed($feature)));
    }
}
