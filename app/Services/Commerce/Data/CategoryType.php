<?php

namespace App\Services\Commerce\Data;

enum CategoryType: string
{
    case Collection = 'collection';
    case Url = 'url';
    case Page = 'page';
    case Product = 'product';
    case Other = 'other';
}
