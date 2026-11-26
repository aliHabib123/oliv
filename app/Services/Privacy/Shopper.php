<?php

namespace App\Services\Privacy;

/**
 * Who a privacy request is about, in the forms YottoCode stores them: the store's
 * customer id (every form it appears in, e.g. a GID and the bare number), email, phone
 * and the store order ids the request names.
 */
final class Shopper
{
    /**
     * @param  list<string>  $customerIds
     * @param  list<string>  $orderIds
     */
    public function __construct(
        public readonly array $customerIds = [],
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
        public readonly array $orderIds = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->customerIds === [] && $this->email === null && $this->phone === null && $this->orderIds === [];
    }

    public function customerId(): ?string
    {
        return $this->customerIds[0] ?? null;
    }

    public function toArray(): array
    {
        return [
            'customer_ids' => $this->customerIds,
            'email' => $this->email,
            'phone' => $this->phone,
            'order_ids' => $this->orderIds,
        ];
    }

    public static function fromArray(array $data): self
    {
        $strings = fn (mixed $values): array => array_values(array_filter(array_map('strval', (array) $values), fn (string $value) => $value !== ''));

        return new self(
            $strings($data['customer_ids'] ?? []),
            filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : null,
            filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null,
            $strings($data['order_ids'] ?? []),
        );
    }
}
