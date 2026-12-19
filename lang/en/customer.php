<?php

// Shopper-facing messages of /v1/customer/* (card 2.4). Keep lang/ar/customer.php in step.
return [
    'errors' => [
        'token_missing' => 'Sign in to continue.',
        'token_invalid' => 'Your session has ended. Please sign in again.',
        'invalid_credentials' => 'The email or password is incorrect.',
        'not_found' => 'We couldn\'t find that.',
        'validation_failed' => 'Please check the highlighted fields.',
        'wishlist_full' => 'Your wishlist is full. Remove some items to save new ones.',
        'rate_limited' => 'Too many attempts. Please try again in a minute.',
        'store_unavailable' => 'The store isn\'t available right now. Please try again shortly.',
        'client_not_found' => 'This app isn\'t set up yet.',
        'landing_page_not_found' => 'This page is no longer available.',
        'sign_in_not_offered' => 'This way of signing in isn\'t available for this store.',
        'email_unverified' => 'Your email address isn\'t verified. Verify it with your account provider, or sign in another way.',
        'account_exists_sign_in_with_password' => 'An account with this email already exists. Sign in with your email and password.',
    ],

    'input' => [
        'taken' => 'This :attribute is already in use.',
        'invalid' => 'The :attribute is not valid.',
        'blank' => 'The :attribute is required.',
        'too_short' => 'The :attribute is too short.',
        'too_long' => 'The :attribute is too long.',
        'not_supported' => 'The :attribute can\'t be changed here. Change it where you signed in.',
        'email' => [
            'taken' => 'An account with this email already exists.',
        ],
        'current_password' => [
            'invalid' => 'The current password is incorrect.',
        ],
        'province_code' => [
            'invalid' => 'The :attribute is not valid for this country.',
        ],
        'addresses' => [
            'limit_reached' => 'You can save up to 100 addresses. Delete one to add another.',
        ],
        'fields' => [
            'blank' => 'Send at least one field to change.',
        ],
    ],

    'messages' => [
        'logged_out' => 'You\'re signed out.',
        'reset_sent' => 'If an account exists for that email, we\'ve sent a link to reset the password.',
        'deleted' => 'We\'ve received your request. Your account and personal data will be deleted.',
    ],
];
