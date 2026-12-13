{{--
    Card 5.5: connecting Shopify and the most common issue after it. Shown on the Setup guides page
    and inside onboarding's Shopify step, so it uses no portal-only components.
--}}
<p class="yc-guide-lead">YottoCode reads your products, collections and orders from Shopify. You connect your store once; you never share a password or copy keys.</p>

<h2 id="connect">Connect your store</h2>
<ol>
    <li>Type your store’s Shopify address. It ends in <code>.myshopify.com</code>; you’ll find it in Shopify under <strong>Settings &rsaquo; Domains</strong>. Your own domain (like <code>yourstore.com</code>) won’t work here.</li>
    <li>Click <strong>Connect with Shopify</strong> and sign in to Shopify as the store owner, or as staff allowed to install apps.</li>
    <li>Approve the access YottoCode asks for. You come back here when it’s done.</li>
</ol>
<x-guide.screenshot label="Shopify’s screen asking you to approve YottoCode" />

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
