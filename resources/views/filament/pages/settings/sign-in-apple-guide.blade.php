{{-- Card 8.12: set up Sign in with Apple for the client's app. --}}
<ol class="list-decimal space-y-3 ps-5 text-sm text-gray-700 dark:text-gray-200" data-sign-in-guide="apple">
    <li>
        Sign in to <a href="https://developer.apple.com/account/resources/identifiers/list" target="_blank" rel="noopener" class="font-medium text-primary-600 underline dark:text-primary-400">Certificates, Identifiers &amp; Profiles</a>.
        Under <strong>Identifiers</strong>, open your app's App ID, tick <strong>Sign in with Apple</strong> and save.
    </li>
    <li>
        Click <strong>+</strong> next to Identifiers, choose <strong>Services IDs</strong>, describe it as your app's sign-in and give it an identifier such as
        <code class="rounded bg-gray-100 px-1 py-0.5 text-xs dark:bg-white/10">com.yourstore.app.signin</code>. Open it, tick <strong>Sign in with Apple</strong>, click
        <strong>Configure</strong>, pick your app's App ID, add the domain <code class="rounded bg-gray-100 px-1 py-0.5 text-xs dark:bg-white/10" data-apple-domain>{{ $domain }}</code>
        and the return URL <code class="rounded bg-gray-100 px-1 py-0.5 text-xs dark:bg-white/10" data-apple-return-url>{{ $returnUrl }}</code> (Android uses them), then save.
        The identifier is your <strong>Services ID</strong>.
    </li>
    <li>
        Under <strong>Keys</strong>, click <strong>+</strong>, name the key, tick <strong>Sign in with Apple</strong>, click <strong>Configure</strong> and pick your app's App ID.
        Register it and download the .p8 file: Apple lets you download it only once. The 10-character code shown with it is your <strong>Key ID</strong>.
    </li>
    <li>Your <strong>Team ID</strong> is the 10-character code under your name at the top right, or under <strong>Membership details</strong>.</li>
    <li>Turn on <strong>Offer Sign in with Apple</strong>, fill in the three IDs, paste the whole .p8 file into <strong>Private key</strong> and save.</li>
</ol>
