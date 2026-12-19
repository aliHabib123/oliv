{{-- Card 8.12: create the Google client IDs for the client's own Google sign-in. --}}
<ol class="list-decimal space-y-3 ps-5 text-sm text-gray-700 dark:text-gray-200" data-sign-in-guide="google">
    <li>
        Open <a href="https://console.cloud.google.com" target="_blank" rel="noopener" class="font-medium text-primary-600 underline dark:text-primary-400">console.cloud.google.com</a>
        and pick your Firebase project at the top: it is a Google Cloud project too, the same one your push notifications use.
    </li>
    <li>
        Open <strong>APIs &amp; Services</strong> &gt; <strong>OAuth consent screen</strong>. Fill in your app's name, support email, logo and privacy policy link,
        then publish it to <strong>In production</strong>. Shoppers see this name when they continue with Google.
    </li>
    <li>
        Open <strong>Credentials</strong> &gt; <strong>Create credentials</strong> &gt; <strong>OAuth client ID</strong>. Choose <strong>iOS</strong>
        and enter your app's bundle ID (ask us if you don't have it). Copy the client ID into <strong>iOS client ID</strong>.
    </li>
    <li>
        Create another one for <strong>Android</strong> with your app's package name and the SHA-1 fingerprint of its signing key (we send you both).
        Copy the client ID into <strong>Android client ID</strong>.
    </li>
    <li>
        Create one more for <strong>Web application</strong>, named "YottoCode server", with no addresses. Copy its client ID into <strong>Web client ID</strong>.
    </li>
    <li>Turn on <strong>Offer Google sign-in</strong>, turn on Apple below too, and save.</li>
</ol>
