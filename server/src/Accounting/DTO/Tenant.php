<?php

namespace Fleetbase\Ledger\Accounting\DTO;

/**
 * An organisation in the accounting system that an authorisation covers.
 */
final class Tenant
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $country = null,
        public ?string $currency = null,
        public array $attributes = [],
    ) {
    }

    /**
     * @return array{id: string, name: string, country: ?string, currency: ?string, attributes: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'country' => $this->country, 'currency' => $this->currency, 'attributes' => $this->attributes];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self((string) ($data['id'] ?? ''), (string) ($data['name'] ?? ''), $data['country'] ?? null, $data['currency'] ?? null, (array) ($data['attributes'] ?? []));
    }
}
