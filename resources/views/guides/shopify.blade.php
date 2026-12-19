{{--
    Card 5.5: connecting Shopify and the most common issue after it; card 8.3 added what to do when
    connecting doesn't work ("Having trouble?" next to the Connect button links to #trouble).
    Shown on the Setup guides page and inside onboarding's Shopify step, so it uses no portal-only components.
--}}
<p class="yc-guide-lead">YottoCode reads your products, collections and orders from Shopify. You connect your store once; you never share a password or copy keys.</p>

<h2 id="connect">Connect your store</h2>
<ol>
    <li>Type your store’s Shopify address. It ends in <code>.myshopify.com</code>; you’ll find it in Shopify under <strong>Settings &rsaquo; Domains</strong>. Your own domain (like <code>yourstore.com</code>) won’t work here.</li>
    <li>Click <strong>Connect with Shopify</strong> and sign in to Shopify as the store owner, or as staff allowed to install apps.</li>
    <li>Approve the access YottoCode asks for. You come back here when it’s done.</li>
</ol>
<x-guide.screenshot label="Shopify’s screen asking you to approve YottoCode" />

<h2 id="trouble">If connecting doesn’t work</h2>
<p>Shopify uses the account you’re signed in to <em>in this browser</em>. Most problems come from that account, so check it first.</p>

<h3 id="two-step">Shopify says “[TFA] Unauthorized Access. This store requires two-factor authentication.”</h3>
<p>Your store requires two-step authentication for everyone who works on it, and the Shopify account signed in to this browser doesn’t have it turned on. Shopify shows this on its own page, so we can’t fix it from here.</p>
<ol>
    <li>In Shopify, open your account menu (your name, top right) and choose <strong>Manage account &rsaquo; Security</strong>.</li>
    <li>Turn on <strong>two-step authentication</strong> and finish the steps Shopify shows.</li>
    <li>Come back here and click <strong>Connect with Shopify</strong> again.</li>
</ol>
<p>Store owners decide whether two-step authentication is required in Shopify under <strong>Settings &rsaquo; Users and permissions</strong>. You can also connect with another account that already has it turned on.</p>

<h3 id="wrong-account">Shopify opens the wrong store or account</h3>
<p>If you use more than one Shopify account, Shopify picks the one you last signed in with. Either use the browser where you work on this store, or sign out of your other Shopify accounts and try again. A private (incognito) window also works: sign in there with the right account first.</p>

<h3 id="permissions">You don’t have permission to install apps</h3>
<p>Connecting installs YottoCode on your store, so the account needs to be the <strong>store owner</strong>, or staff with the <strong>Manage and install apps and channels</strong> permission. The owner gives it in <strong>Settings &rsaquo; Users and permissions</strong> under your name. Or ask the owner to connect the store.</p>

<h3 id="declined">You came back with “Your store isn’t connected yet”</h3>
<ul>
    <li><strong>The request wasn’t approved</strong>: you closed Shopify’s screen or chose not to install. Click <strong>Try again</strong> and approve YottoCode.</li>
    <li><strong>Some access wasn’t approved</strong>: your app needs everything YottoCode asks for. Try again and approve it all.</li>
    <li><strong>The attempt timed out or finished in a different browser</strong>: start again from this page, in the browser where you’re signed in to Shopify.</li>
    <li><strong>Shopify answered for a different store</strong>: you’re signed in to another store’s account. See <a href="#wrong-account">the wrong store or account</a>.</li>
</ul>

<h2 id="products-missing">Products or collections don’t show in your app</h2>
<p>Shopify only shows products to a sales channel they’re published to. Your app is the <strong>{{ config('guides.shopify_channel') }}</strong> sales channel.</p>
<ol>
    <li>In Shopify, open <strong>Products</strong> and select the products you want in your app.</li>
    <li>Choose <strong>Include in sales channels</strong> (under the more actions menu) and tick <strong>{{ config('guides.shopify_channel') }}</strong>.</li>
    <li>Do the same for your collections under <strong>Products &rsaquo; Collections</strong>.</li>
    <li>New products need this too: when you add a product, check that <strong>{{ config('guides.shopify_channel') }}</strong> is ticked under its sales channels.</li>
</ol>
<x-guide.screenshot label="Shopify: including products in the {{ config('guides.shopify_channel') }} sales channel" />

<h2 id="other-issues">Other things to check</h2>
<ul>
    <li><strong>Draft or archived products</strong> don’t show. Set them to Active in Shopify.</li>
    <li><strong>“This Shopify store is already connected to another client”</strong>: each Shopify store can be connected to one YottoCode account. Contact us if this is your store.</li>
    <li><strong>Connected the wrong store?</strong> Your account’s owner can connect a different one.</li>
</ul>
