<?php

namespace App\Services\Commerce\Shopify;

use App\Models\Tenant;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAddress;
use App\Services\Commerce\Data\CustomerUpdate;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\Page;
use App\Services\Commerce\Data\VerifiedEmail;
use App\Services\Commerce\Exceptions\AccountExistsException;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\Exceptions\InvalidInputException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Shopify\ShopifyAdminService;
use Closure;
use Illuminate\Support\Arr;

/**
 * Card 8.12: the account of a shopper who signed in through the store's own sign-in page or with
 * Google/Apple, read and written through the Admin API by customer id (AccountSession hosted and
 * linked). Same behaviour as the classic Storefront calls in ShopifyProvider: default address first,
 * deleting the default makes the newest remaining one the default, area kept in `company`.
 *
 * Email and password belong to the shopper's sign-in (Shopify's page, Google or Apple), so they
 * can't be changed here.
 */
final class AdminCustomerAccounts
{
    /** Admin input field names → the API's field names. */
    private const FIELDS = [
        'firstName' => 'first_name',
        'lastName' => 'last_name',
        'phone' => 'phone',
        'email' => 'email',
        'address1' => 'address1',
        'address2' => 'address2',
        'city' => 'city',
        'company' => 'province',
        'provinceCode' => 'province_code',
        'countryCode' => 'country_code',
        'zip' => 'zip',
    ];

    /**
     * @param  Closure(callable): mixed  $guard  ShopifyProvider's Admin error handling
     */
    public function __construct(
        private Tenant $tenant,
        private ShopifyAdminService $admin,
        private ShopifyMapper $mapper,
        private Closure $guard,
    ) {}

    /**
     * The customer with this email (Shopify search, then an exact, case-insensitive match), or a new
     * one with the names given. Returns the customer id and whether it was created now.
     *
     * An existing customer is only used when nobody holds a password for it (DISABLED, INVITED or
     * DECLINED: created by an order or by staff, or never activated). An ENABLED account has a
     * password, and someone may have signed it up with the shopper's email first: it signs in with
     * that password only.
     *
     * @return array{0: string, 1: bool}
     *
     * @throws AccountExistsException
     */
    public function findOrCreate(VerifiedEmail $identity): array
    {
        $email = mb_strtolower(trim($identity->email));
        $nodes = $this->query(AdminCustomerQueries::FIND_BY_EMAIL, ['query' => 'email:"'.addcslashes($email, '"\\').'"'])['customers']['nodes'] ?? [];

        foreach ($nodes as $node) {
            if (is_array($node) && ! empty($node['id']) && mb_strtolower((string) Arr::get($node, 'defaultEmailAddress.emailAddress')) === $email) {
                if (! in_array($node['state'] ?? null, ['DISABLED', 'INVITED', 'DECLINED'], true)) {
                    throw new AccountExistsException('A password account has this email.');
                }

                return [$node['id'], false];
            }
        }

        $payload = $this->query(AdminCustomerQueries::CREATE, ['input' => array_filter([
            'email' => $email,
            'firstName' => $identity->firstName,
            'lastName' => $identity->lastName,
        ], fn ($value) => $value !== null && $value !== '')])['customerCreate'] ?? [];

        $this->throwErrors($payload['userErrors'] ?? [], 'email');

        return [$payload['customer']['id'] ?? throw new CommerceException('The store did not create the customer.'), true];
    }

    /** Null when the customer no longer exists. */
    public function customer(string $customerId): ?Customer
    {
        $node = $this->query(AdminCustomerQueries::CUSTOMER.AdminCustomerQueries::ADDRESS_FRAGMENT, ['id' => $customerId])['customer'] ?? null;

        return is_array($node) && ! empty($node['id']) ? $this->mapper->adminCustomer($node) : null;
    }

    public function update(string $customerId, CustomerUpdate $update): Customer
    {
        $unsupported = array_filter(['email' => $update->email !== null, 'password' => $update->password !== null]);

        if ($unsupported !== []) {
            throw new InvalidInputException(array_map(fn () => ['not_supported'], $unsupported));
        }

        $input = array_filter([
            'firstName' => $update->firstName,
            'lastName' => $update->lastName,
            'phone' => $update->phone,
        ], fn ($value) => $value !== null);

        if ($update->removePhone) {
            $input['phone'] = null;
        }

        if ($input !== []) {
            $payload = $this->query(AdminCustomerQueries::UPDATE, ['input' => ['id' => $customerId] + $input])['customerUpdate'] ?? [];
            $this->throwErrors($payload['userErrors'] ?? []);

            if (empty($payload['customer']['id'])) {
                throw new InvalidCustomerTokenException('The customer no longer exists.');
            }
        }

        if ($update->acceptsMarketing !== null) {
            $payload = $this->query(AdminCustomerQueries::EMAIL_MARKETING, ['input' => [
                'customerId' => $customerId,
                'emailMarketingConsent' => [
                    'marketingState' => $update->acceptsMarketing ? 'SUBSCRIBED' : 'UNSUBSCRIBED',
                    'marketingOptInLevel' => 'SINGLE_OPT_IN',
                ],
            ]])['customerEmailMarketingConsentUpdate'] ?? [];
            $this->throwErrors($payload['userErrors'] ?? []);
        }

        return $this->customer($customerId) ?? throw new InvalidCustomerTokenException('The customer no longer exists.');
    }

    /**
     * Default first, then newest first, keyed by the Admin address id.
     *
     * @return array<string, CustomerAddress>
     */
    public function addresses(string $customerId): array
    {
        $customer = $this->query(AdminCustomerQueries::ADDRESSES.AdminCustomerQueries::ADDRESS_FRAGMENT, ['id' => $customerId])['customer'] ?? null;

        if (! is_array($customer)) {
            throw new InvalidCustomerTokenException('The customer no longer exists.');
        }

        $defaultId = $this->mapper->addressId((string) Arr::get($customer, 'defaultAddress.id', ''));
        $book = [];

        foreach (Arr::get($customer, 'addressesV2.nodes', []) as $node) {
            if (is_array($node) && ! empty($node['id'])) {
                $book[$node['id']] = $this->mapper->customerAddress($node, $this->mapper->addressId($node['id']) === $defaultId);
            }
        }

        uasort($book, fn (CustomerAddress $a, CustomerAddress $b) => [$b->isDefault, self::number($b->id)] <=> [$a->isDefault, self::number($a->id)]);

        return $book;
    }

    public function createAddress(string $customerId, AddressInput $address, bool $makeDefault): string
    {
        // The first address always becomes the default.
        $makeDefault = $makeDefault || $this->addresses($customerId) === [];
        $payload = $this->query(AdminCustomerQueries::ADDRESS_CREATE, [
            'customerId' => $customerId,
            'address' => $this->mailingAddress($address),
            'setAsDefault' => $makeDefault,
        ])['customerAddressCreate'] ?? [];

        $this->throwErrors($payload['userErrors'] ?? [], 'address1');

        return $this->mapper->addressId($payload['address']['id'] ?? throw new CommerceException('The store did not save the address.'));
    }

    public function updateAddress(string $customerId, string $addressId, AddressInput $address, bool $makeDefault): string
    {
        $rawId = $this->rawAddressId($customerId, $addressId);
        $payload = $this->query(AdminCustomerQueries::ADDRESS_UPDATE, [
            'customerId' => $customerId,
            'addressId' => $rawId,
            'address' => $this->mailingAddress($address),
            'setAsDefault' => $makeDefault ?: null,
        ])['customerAddressUpdate'] ?? [];

        $this->throwErrors($payload['userErrors'] ?? [], 'address1');

        return $this->mapper->addressId($payload['address']['id'] ?? $rawId);
    }

    public function deleteAddress(string $customerId, string $addressId): void
    {
        $book = $this->addresses($customerId);
        $rawId = $this->rawAddressId($customerId, $addressId, $book);
        $payload = $this->query(AdminCustomerQueries::ADDRESS_DELETE, ['customerId' => $customerId, 'addressId' => $rawId])['customerAddressDelete'] ?? [];

        $this->throwErrors($payload['userErrors'] ?? [], 'id');

        if ($book[$rawId]->isDefault) {
            unset($book[$rawId]);
            $newest = collect($book)->sortByDesc(fn (CustomerAddress $address) => self::number($address->id))->keys()->first();

            if ($newest !== null) {
                $this->makeDefault($customerId, $newest);
            }
        }
    }

    public function setDefaultAddress(string $customerId, string $addressId): void
    {
        $this->makeDefault($customerId, $this->rawAddressId($customerId, $addressId));
    }

    /**
     * Newest first. Items carry the summary fields the order list shows.
     *
     * @return Page<Order>
     */
    public function orders(string $customerId, int $first, ?string $after): Page
    {
        $customer = $this->query(AdminCustomerQueries::ORDERS, ['id' => $customerId, 'first' => $first, 'after' => $after])['customer'] ?? null;

        if (! is_array($customer)) {
            throw new InvalidCustomerTokenException('The customer no longer exists.');
        }

        $nodes = array_values(array_filter(Arr::get($customer, 'orders.nodes', []), fn ($node) => is_array($node) && ! empty($node['id'])));

        return new Page(
            items: array_map(fn (array $node) => $this->mapper->adminCustomerOrder($node), $nodes),
            hasNextPage: (bool) Arr::get($customer, 'orders.pageInfo.hasNextPage', false),
            endCursor: Arr::get($customer, 'orders.pageInfo.endCursor'),
        );
    }

    /**
     * @param  array<string, CustomerAddress>|null  $book
     *
     * @throws NotFoundException when the address isn't the shopper's
     */
    private function rawAddressId(string $customerId, string $addressId, ?array $book = null): string
    {
        $wanted = $this->mapper->addressId($addressId);

        foreach ($book ?? $this->addresses($customerId) as $rawId => $address) {
            if ($address->id === $wanted) {
                return $rawId;
            }
        }

        throw new NotFoundException('Address not found.');
    }

    private function makeDefault(string $customerId, string $rawId): void
    {
        $payload = $this->query(AdminCustomerQueries::DEFAULT_ADDRESS, ['customerId' => $customerId, 'addressId' => $rawId])['customerUpdateDefaultAddress'] ?? [];

        $this->throwErrors($payload['userErrors'] ?? [], 'id');
    }

    /** Blank optional fields are sent as empty strings so an update clears them. */
    private function mailingAddress(AddressInput $address): array
    {
        return [
            'firstName' => $address->firstName,
            'lastName' => $address->lastName,
            'address1' => $address->address1,
            'address2' => $address->address2 ?? '',
            'city' => $address->city,
            'company' => $address->province ?? '',
            'provinceCode' => $address->provinceCode ?? '',
            'countryCode' => $address->countryCode,
            'zip' => $address->zip ?? '',
            'phone' => $address->phone ?? '',
        ];
    }

    /**
     * @throws InvalidInputException
     */
    private function throwErrors(array $errors, string $defaultField = 'fields'): void
    {
        $fields = [];

        foreach (array_filter($errors, 'is_array') as $error) {
            $path = (array) ($error['field'] ?? []);
            $field = self::FIELDS[(string) end($path)] ?? $defaultField;
            $fields[$field][] = str_contains(strtolower((string) ($error['message'] ?? '')), 'taken') ? 'taken' : 'invalid';
        }

        if ($fields !== []) {
            throw new InvalidInputException(array_map(fn (array $codes) => array_values(array_unique($codes)), $fields));
        }
    }

    private function query(string $document, array $variables): array
    {
        return ($this->guard)(fn () => $this->admin->graphql($this->tenant, $document, $variables));
    }

    private static function number(string $addressId): int
    {
        return preg_match('~/(\d+)~', $addressId, $m) ? (int) $m[1] : 0;
    }
}
