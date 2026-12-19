{{--
    Card 8.3: what to check before connecting Shopify. Shown on onboarding's Connect store step and in
    the portal's Connect/Reconnect Shopify window, so it uses no portal-only components (styled by
    .yc-connect-tips in public/css/yottocode.css and the admin theme).

    $helpUrl: where "Having trouble?" goes. $helpNewTab: open it in a new tab (the portal form).
    $helpOpens: id of a <details> on the page to open first (onboarding's inline guide).
--}}
<div class="yc-connect-tips" data-connect-tips>
    <p class="yc-connect-tips-title">Before you connect</p>
    <ul>
        <li>Sign in to Shopify as the <strong>store owner</strong>, or as staff allowed to install apps.</li>
        <li>If your store requires <strong>two-step authentication</strong>, that Shopify account must have it turned on (on the account’s <strong>Security</strong> page). Store owners set the rule in <strong>Settings &rsaquo; Users and permissions</strong>.</li>
        <li>Use the browser where you’re signed in to this store, or sign out of other Shopify accounts first.</li>
    </ul>
    @if (filled($helpUrl ?? null))
        <a href="{{ $helpUrl }}" class="yc-connect-tips-help"
            @if ($helpNewTab ?? false) target="_blank" rel="noopener" @endif
            @if (filled($helpOpens ?? null)) onclick="document.getElementById(@js($helpOpens)).open = true" @endif
        >Having trouble?</a>
    @endif
</div>
