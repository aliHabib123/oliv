<?php

namespace App\Services\Commerce\Data;

/**
 * Product list order. `Default` is the collection's own order, or relevance for
 * search. Where the store can't sort a list a certain way, the provider falls back to Default.
 */
enum ProductSort: string
{
    case Default = 'default';
    case BestSelling = 'best_selling';
    case Newest = 'newest';
    case PriceAsc = 'price_asc';
    case PriceDesc = 'price_desc';
    case TitleAsc = 'title_asc';
    case TitleDesc = 'title_desc';
}
