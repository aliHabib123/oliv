<?php

namespace App\Services\Commerce\Data;

enum FacetType: string
{
    case List = 'list';
    case PriceRange = 'price_range';
    case Boolean = 'boolean';
}
