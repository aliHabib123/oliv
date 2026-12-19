<?php

// The app's own words around a client's content (card 3.18): drawn in the portal's phone previews
// and used as starting text a client can change (e.g. the welcome button). One file per language the
// app supports (config yottocode.supported_languages); a language without a file gets English in the
// previews and English starting text under its code (App\Services\ClientLanguages::builtInText).
// Keep the other languages' files (lang/{ar,fr,es,it}/storefront.php) in step.
return [
    'welcome' => [
        'skip' => 'Skip',
        'next' => 'Next',
        'button_label' => 'Get started',
    ],
    'home' => [
        // Card 8.16: Grocery's last Shop by category tile (show_view_all).
        'view_all_categories' => 'View All Categories',
        'view_all' => 'View All',
        'shop' => 'Shop',
    ],
    'screens' => [
        // Card 8.6: the Branding phone's Home header, product page, bag, tab bar and sign-in (app_localizations.dart).
        'greeting_prefix' => 'Good ',
        'greeting_morning' => 'morning!',
        'greeting_afternoon' => 'afternoon!',
        'greeting_evening' => 'evening!',
        'search' => 'Search',
        'grocery_search' => 'Search groceries, bakery…',
        'tab_home' => 'Home',
        'tab_categories' => 'Categories',
        'tab_favorites' => 'Favorites',
        'tab_bag' => 'Bag',
        'tab_more' => 'More',
        'including_vat' => 'Including VAT',
        'off' => '% OFF',
        'available_options' => 'Available Options',
        'add_to_bag' => 'ADD TO BAG',
        'product_description' => 'Product Description',
        'your_bag' => 'Your Bag',
        'qty' => 'Qty',
        'grand_total' => 'Grand Total',
        'vat_inclusive' => 'VAT inclusive',
        'proceed_to_checkout' => 'PROCEED TO CHECKOUT',
        'log_in_register' => 'Log In / Register',
        'welcome' => 'Welcome',
        'log_in_to_continue' => 'Log in to continue',
        'log_in' => 'Log in',
        'register' => 'Register',
        'email_address' => 'Email address*',
        'password' => 'Password*',
        'log_in_button' => 'LOG IN',
        'forgot_password' => 'FORGOT PASSWORD',
        // Grocery (grocery_pdp_view.dart, grocery_basket_view.dart, grocery_bottom_nav.dart).
        'tab_basket' => 'Basket',
        'tab_wishlist' => 'Wishlist',
        'add_to_basket' => 'Add to Basket',
        'grocery_percent_off' => '% Off',
        'read_more' => 'Read More',
        'basket_title' => 'Basket (:count)',
        'coupon_code' => 'Coupon Code',
        'enter_code' => 'Enter code',
        'apply_code' => 'Apply',
        'order_summary' => 'Order Summary',
        'subtotal' => 'Subtotal',
        'delivery_fee' => 'Delivery Fee',
        'delivery_at_checkout' => 'At checkout',
        'place_order' => 'Place Order',
        // Card 8.7: the Top-level categories phone's tiles (the starter templates' category section title; the app's 'shop').
        'shop_by_category' => 'Shop by category',
        'shop' => 'SHOP',
        // Card 8.9: the landing page phone (landing_page_screen.dart) when the page's categories and brands hold no products.
        'landing_no_products_title' => 'No products here yet',
        'landing_no_products_subtitle' => 'Check back soon.',
        // Card 8.16: the discount pill on the landing page's product cards (product_card.dart, percentOff).
        'percent_off' => '% off',
    ],
];
