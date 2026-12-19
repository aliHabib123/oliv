<?php

namespace App\Services\Commerce\Shopify;

/**
 * Card 8.12: Admin API documents for shoppers who signed in through the store's own sign-in page
 * or with Google/Apple (AccountSession hosted and linked): their account is read and written by
 * customer id. Needs `read_customers` and `write_customers`.
 */
final class AdminCustomerQueries
{
    public const ADDRESS_FRAGMENT = <<<'GRAPHQL'
        fragment AdminAddressFields on MailingAddress {
            id
            firstName
            lastName
            address1
            address2
            city
            company
            provinceCode
            countryCodeV2
            zip
            phone
        }
    GRAPHQL;

    public const CUSTOMER = <<<'GRAPHQL'
        query AdminCustomer($id: ID!) {
            customer(id: $id) {
                id
                firstName
                lastName
                defaultEmailAddress { emailAddress marketingState }
                defaultPhoneNumber { phoneNumber }
                defaultAddress { ...AdminAddressFields }
            }
        }
    GRAPHQL;

    public const ADDRESSES = <<<'GRAPHQL'
        query AdminCustomerAddresses($id: ID!) {
            customer(id: $id) {
                id
                defaultAddress { id }
                addressesV2(first: 100) { nodes { ...AdminAddressFields } }
            }
        }
    GRAPHQL;

    public const ORDERS = <<<'GRAPHQL'
        query AdminCustomerOrders($id: ID!, $first: Int!, $after: String) {
            customer(id: $id) {
                id
                orders(first: $first, after: $after, sortKey: PROCESSED_AT, reverse: true) {
                    nodes {
                        id
                        name
                        processedAt
                        cancelledAt
                        cancelReason
                        displayFinancialStatus
                        displayFulfillmentStatus
                        totalPriceSet { shopMoney { amount currencyCode } }
                        subtotalPriceSet { shopMoney { amount currencyCode } }
                        lineItems(first: 50) { nodes { title quantity } }
                        fulfillments(first: 20) { status deliveredAt }
                    }
                    pageInfo { hasNextPage endCursor }
                }
            }
        }
    GRAPHQL;

    public const UPDATE = <<<'GRAPHQL'
        mutation AdminCustomerUpdate($input: CustomerInput!) {
            customerUpdate(input: $input) {
                customer { id }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const EMAIL_MARKETING = <<<'GRAPHQL'
        mutation AdminEmailMarketing($input: CustomerEmailMarketingConsentUpdateInput!) {
            customerEmailMarketingConsentUpdate(input: $input) {
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const ADDRESS_CREATE = <<<'GRAPHQL'
        mutation AdminAddressCreate($customerId: ID!, $address: MailingAddressInput!, $setAsDefault: Boolean) {
            customerAddressCreate(customerId: $customerId, address: $address, setAsDefault: $setAsDefault) {
                address { id }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const ADDRESS_UPDATE = <<<'GRAPHQL'
        mutation AdminAddressUpdate($customerId: ID!, $addressId: ID!, $address: MailingAddressInput!, $setAsDefault: Boolean) {
            customerAddressUpdate(customerId: $customerId, addressId: $addressId, address: $address, setAsDefault: $setAsDefault) {
                address { id }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const ADDRESS_DELETE = <<<'GRAPHQL'
        mutation AdminAddressDelete($customerId: ID!, $addressId: ID!) {
            customerAddressDelete(customerId: $customerId, addressId: $addressId) {
                deletedAddressId
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const DEFAULT_ADDRESS = <<<'GRAPHQL'
        mutation AdminDefaultAddress($customerId: ID!, $addressId: ID!) {
            customerUpdateDefaultAddress(customerId: $customerId, addressId: $addressId) {
                customer { id }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const FIND_BY_EMAIL = <<<'GRAPHQL'
        query AdminCustomerByEmail($query: String!) {
            customers(first: 5, query: $query) {
                nodes { id state verifiedEmail defaultEmailAddress { emailAddress } }
            }
        }
    GRAPHQL;

    public const CREATE = <<<'GRAPHQL'
        mutation AdminCustomerCreate($input: CustomerInput!) {
            customerCreate(input: $input) {
                customer { id }
                userErrors { field message }
            }
        }
    GRAPHQL;
}
