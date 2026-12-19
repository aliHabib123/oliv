<?php

namespace App\Filament\Guides;

use App\Enums\PaymentGatewayType;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\SetupGuides;
use App\Filament\Resources\PaymentGatewayResource;

/**
 * Setup guides (card 5.5): short written steps linked next to the form they explain, read on the
 * Setup guides page (SetupGuides). Each guide's text is a Blade view in resources/views/guides;
 * screenshots are marked with <x-guide.screenshot> until Ali adds them.
 *
 * Who may read a guide follows the form it explains: payment guides whoever may open Payments,
 * the home screen guide whoever may open the Home screen editor, and the account-level guides
 * (Shopify, Firebase, developer accounts) a client's owner or admin, and staff.
 */
enum Guide: string
{
    case Tabby = 'tabby';
    case Tamara = 'tamara';
    case Tap = 'tap';
    case AmazonPaymentServices = 'amazon-payment-services';
    case Stripe = 'stripe';
    case PayPal = 'paypal';
    case HomeScreen = 'home-screen';
    case Shopify = 'shopify';
    case Firebase = 'firebase';
    case DeveloperAccounts = 'developer-accounts';
    case StoreListing = 'store-listing';

    /** Roles that set up the client's accounts (Shopify, Firebase, Apple, Google). */
    public const ACCOUNT_ROLES = ['super_admin', 'owner', 'admin'];

    /** Headings on the Setup guides page, in screen order. */
    public const GROUPS = ['Your store', 'Payments', 'Your app in the stores'];

    public function title(): string
    {
        return match ($this) {
            self::Tabby => 'Set up Tabby',
            self::Tamara => 'Set up Tamara',
            self::Tap => 'Set up Tap Payments',
            self::AmazonPaymentServices => 'Set up Amazon Payment Services',
            self::Stripe => 'Set up Stripe',
            self::PayPal => 'Set up PayPal',
            self::HomeScreen => 'Build your home screen',
            self::Shopify => 'Connecting your Shopify store',
            self::Firebase => 'Create a Firebase project for push notifications',
            self::DeveloperAccounts => 'Open your Apple and Google developer accounts',
            self::StoreListing => 'Your store listing (optional)',
        };
    }

    public function summary(): string
    {
        return match ($this) {
            self::Tabby, self::Tamara, self::Tap, self::AmazonPaymentServices, self::Stripe, self::PayPal => 'Where your '.$this->gateway()->getLabel().' keys are and which Payments field each one goes in.',
            self::HomeScreen => 'Tabs, sections, drafts and publishing.',
            self::Shopify => 'Connecting your store, what to do when Shopify shows an error (like two-step authentication), and why products might not show in your app.',
            self::Firebase => 'Create a Firebase project, or use one you have, and add YottoCode as Owner.',
            self::DeveloperAccounts => 'Organization accounts, your D-U-N-S number, and inviting YottoCode as Admin.',
            self::StoreListing => 'What your App Store and Google Play pages show, the screenshot sizes, and what we write for you.',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::Shopify, self::HomeScreen => 'Your store',
            self::Tabby, self::Tamara, self::Tap, self::AmazonPaymentServices, self::Stripe, self::PayPal => 'Payments',
            self::Firebase, self::DeveloperAccounts, self::StoreListing => 'Your app in the stores',
        };
    }

    public function view(): string
    {
        return 'guides.'.$this->value;
    }

    /** The payment provider a payment guide explains. */
    public function gateway(): ?PaymentGatewayType
    {
        return match ($this) {
            self::Tabby => PaymentGatewayType::TABBY,
            self::Tamara => PaymentGatewayType::TAMARA,
            self::Tap => PaymentGatewayType::TAP,
            self::AmazonPaymentServices => PaymentGatewayType::AMAZON_PAYMENT_SERVICES,
            self::Stripe => PaymentGatewayType::STRIPE,
            self::PayPal => PaymentGatewayType::PAYPAL,
            default => null,
        };
    }

    /** The guide for a payment provider, if it has one. */
    public static function forGateway(PaymentGatewayType|string|null $type): ?self
    {
        $type = is_string($type) ? PaymentGatewayType::tryFrom($type) : $type;

        foreach (self::cases() as $guide) {
            if ($type !== null && $guide->gateway() === $type) {
                return $guide;
            }
        }

        return null;
    }

    /** Whether the signed-in user may read this guide: the same people who may open its form. */
    public function canRead(): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        return match ($this) {
            self::Tabby, self::Tamara, self::Tap, self::AmazonPaymentServices, self::Stripe, self::PayPal => PaymentGatewayResource::canViewAny(),
            self::HomeScreen => HomeScreen::canAccess(),
            self::Shopify, self::Firebase, self::DeveloperAccounts, self::StoreListing => $user->hasAnyRole(self::ACCOUNT_ROLES),
        };
    }

    /**
     * The guides the signed-in user may read, by group in screen order.
     *
     * @return array<string, list<self>>
     */
    public static function readableByGroup(): array
    {
        $groups = array_fill_keys(self::GROUPS, []);

        foreach (self::cases() as $guide) {
            if ($guide->canRead()) {
                $groups[$guide->group()][] = $guide;
            }
        }

        return array_filter($groups);
    }

    /** The guide's page; $section jumps to a part of it (e.g. "apple-pay"). */
    public function url(?string $section = null): string
    {
        return SetupGuides::getUrl(['guide' => $this->value]).($section !== null ? '#'.$section : '');
    }
}
