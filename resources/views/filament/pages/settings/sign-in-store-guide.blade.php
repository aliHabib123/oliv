{{-- Card 8.12: set up the store's own sign-in (Shopify Customer Account API) for the client's app. --}}
<ol class="list-decimal space-y-3 ps-5 text-sm text-gray-700 dark:text-gray-200" data-sign-in-guide="store">
    <li>
        In your Shopify admin, open <strong>Settings</strong> &gt; <strong>Customer accounts</strong> &gt; <strong>Authentication</strong>
        and turn on the sign-in options you want, such as <strong>Google</strong> and <strong>Apple</strong>. Your app shows the same ones.
    </li>
    <li>
        Install the free <a href="https://apps.shopify.com/headless" target="_blank" rel="noopener" class="font-medium text-primary-600 underline dark:text-primary-400">Headless</a> sales channel.
        Open <strong>Sales channels</strong> &gt; <strong>Headless</strong> and click <strong>Create storefront</strong>. Name it after your app.
    </li>
    <li>
        In that storefront, under <strong>Manage API access</strong>, click <strong>Manage</strong> beside <strong>Customer Account API</strong>.
        Set the <strong>Client type</strong> to <strong>Public</strong> (for mobile apps).
    </li>
    <li>
        Under <strong>Application setup</strong>, add this <strong>Callback URL</strong> exactly:
        @if ($callbackUrl)
            <code class="rounded bg-gray-100 px-1 py-0.5 text-xs dark:bg-white/10" data-callback-url>{{ $callbackUrl }}</code>
        @else
            we show it here once we've checked your store.
        @endif
        Leave the logout URL empty.
    </li>
    <li>Under <strong>Permissions</strong>, keep customer details, addresses and orders on.</li>
    <li>Copy the <strong>Client ID</strong> from <strong>Credentials</strong>, paste it above and save.</li>
</ol>
