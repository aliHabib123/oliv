<?php

namespace App\Http\Resources\Commerce;

use OpenApi\Attributes as OA;

/**
 * OpenAPI header and query parameters shared by the store-backed endpoints.
 */
#[OA\Parameter(parameter: 'CommerceLanguage', name: 'Accept-Language', in: 'header', required: false, description: 'Shopper language for titles and descriptions: en or ar. Without it (or with no supported language) the store\'s main language is used. Standard Accept-Language values such as "ar-AE,ar;q=0.9" work.', schema: new OA\Schema(type: 'string', example: 'ar'))]
#[OA\Parameter(parameter: 'CommerceCountryHeader', name: 'X-Country', in: 'header', required: false, description: 'Shopper country (ISO 3166-1 alpha-2) for prices and availability; the `country` query param wins. Unknown codes return 422.', schema: new OA\Schema(type: 'string', example: 'AE'))]
#[OA\Parameter(parameter: 'CommerceCountryQuery', name: 'country', in: 'query', required: false, description: 'Same as X-Country', schema: new OA\Schema(type: 'string', example: 'AE'))]
#[OA\Parameter(parameter: 'CommerceCustomerToken', name: 'X-Customer-Token', in: 'header', required: false, description: 'Signed-in shopper\'s store session token. X-Shopify-Customer-Token is still accepted.', schema: new OA\Schema(type: 'string'))]
#[OA\Parameter(parameter: 'CommerceDeviceId', name: 'X-Device-ID', in: 'header', required: true, description: 'The app\'s random device id (a UUID), which keys the shopper\'s cart: 8 to 255 letters, digits or . _ : -. Required on every cart and checkout route; missing or malformed returns 422 with error "device_id_required".', schema: new OA\Schema(type: 'string', format: 'uuid'))]
class CommerceParameters {}
