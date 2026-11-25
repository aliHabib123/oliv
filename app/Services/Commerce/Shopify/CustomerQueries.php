<?php

namespace App\Services\Commerce\Shopify;

/**
 * Storefront API documents for classic customer accounts. The shopper's access token
 * travels as a variable, never in the document.
 */
final class CustomerQueries
{
    public const ADDRESS_FRAGMENT = <<<'GRAPHQL'
        fragment AddressFields on MailingAddress {
            id
            firstName
            lastName
            address1
            address2
            city
            company
            province
            provinceCode
            countryCodeV2
            zip
            phone
        }
    GRAPHQL;

    public const CUSTOMER_FRAGMENT = <<<'GRAPHQL'
        fragment CustomerFields on Customer {
            id
            email
            firstName
            lastName
            phone
            acceptsMarketing
            defaultAddress { ...AddressFields }
        }
    GRAPHQL;

    public const CUSTOMER_CREATE = <<<'GRAPHQL'
        mutation CustomerCreate($input: CustomerCreateInput!) {
            customerCreate(input: $input) {
                customer { id }
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const ACCESS_TOKEN_CREATE = <<<'GRAPHQL'
        mutation CustomerAccessTokenCreate($input: CustomerAccessTokenCreateInput!) {
            customerAccessTokenCreate(input: $input) {
                customerAccessToken { accessToken expiresAt }
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const ACCESS_TOKEN_RENEW = <<<'GRAPHQL'
        mutation CustomerAccessTokenRenew($token: String!) {
            customerAccessTokenRenew(customerAccessToken: $token) {
                customerAccessToken { accessToken expiresAt }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const ACCESS_TOKEN_DELETE = <<<'GRAPHQL'
        mutation CustomerAccessTokenDelete($token: String!) {
            customerAccessTokenDelete(customerAccessToken: $token) {
                deletedAccessToken
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const RECOVER = <<<'GRAPHQL'
        mutation CustomerRecover($email: String!) {
            customerRecover(email: $email) {
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const CUSTOMER = <<<'GRAPHQL'
        query Customer($token: String!) {
            customer(customerAccessToken: $token) { ...CustomerFields }
        }
    GRAPHQL;

    public const CUSTOMER_ID = <<<'GRAPHQL'
        query CustomerId($token: String!) {
            customer(customerAccessToken: $token) { id }
        }
    GRAPHQL;

    public const CUSTOMER_UPDATE = <<<'GRAPHQL'
        mutation CustomerUpdate($token: String!, $customer: CustomerUpdateInput!) {
            customerUpdate(customerAccessToken: $token, customer: $customer) {
                customer { ...CustomerFields }
                customerAccessToken { accessToken expiresAt }
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const ADDRESSES = <<<'GRAPHQL'
        query CustomerAddresses($token: String!) {
            customer(customerAccessToken: $token) {
                id
                defaultAddress { id }
                addresses(first: 100) { nodes { ...AddressFields } }
            }
        }
    GRAPHQL;

    public const ADDRESS_CREATE = <<<'GRAPHQL'
        mutation CustomerAddressCreate($token: String!, $address: MailingAddressInput!) {
            customerAddressCreate(customerAccessToken: $token, address: $address) {
                customerAddress { id }
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const ADDRESS_UPDATE = <<<'GRAPHQL'
        mutation CustomerAddressUpdate($token: String!, $id: ID!, $address: MailingAddressInput!) {
            customerAddressUpdate(customerAccessToken: $token, id: $id, address: $address) {
                customerAddress { id }
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const ADDRESS_DELETE = <<<'GRAPHQL'
        mutation CustomerAddressDelete($token: String!, $id: ID!) {
            customerAddressDelete(customerAccessToken: $token, id: $id) {
                deletedCustomerAddressId
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const DEFAULT_ADDRESS_UPDATE = <<<'GRAPHQL'
        mutation CustomerDefaultAddressUpdate($token: String!, $addressId: ID!) {
            customerDefaultAddressUpdate(customerAccessToken: $token, addressId: $addressId) {
                customer { id }
                customerUserErrors { code field message }
            }
        }
    GRAPHQL;

    public const ORDERS = <<<'GRAPHQL'
        query CustomerOrders($token: String!, $first: Int!, $after: String) {
            customer(customerAccessToken: $token) {
                orders(first: $first, after: $after, sortKey: PROCESSED_AT, reverse: true) {
                    nodes {
                        id
                        name
                        processedAt
                        canceledAt
                        cancelReason
                        financialStatus
                        fulfillmentStatus
                        totalPrice { amount currencyCode }
                        subtotalPrice { amount currencyCode }
                        lineItems(first: 100) { nodes { title quantity } }
                        successfulFulfillments(first: 1) { trackingCompany }
                    }
                    pageInfo { hasNextPage endCursor }
                }
            }
        }
    GRAPHQL;
}
