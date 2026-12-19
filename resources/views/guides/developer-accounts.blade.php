{{-- Card 5.5: the client's own Apple and Google developer accounts, with YottoCode as Admin. --}}
<p class="yc-guide-lead">Your app is published under your business’s name, from your own Apple and Google developer accounts. Open them as an organization, then invite YottoCode as Admin so we can build and publish the app for you.</p>
<p class="yc-guide-note">Start early: Apple and Google check your business before the accounts open, which can take a few days to a few weeks.</p>

<h2 id="duns">Get a D-U-N-S number</h2>
<p>Apple and Google use a D-U-N-S number to check your business. It’s free from Dun &amp; Bradstreet.</p>
<ol>
    <li>Check whether your business already has one: Apple’s enrollment page has a D-U-N-S lookup.</li>
    <li>If not, request one for free from Dun &amp; Bradstreet. Use your business’s legal name and address exactly as they’re registered.</li>
</ol>

<h2 id="apple">Apple Developer account</h2>
<ol>
    <li>Go to <a href="https://developer.apple.com/programs/enroll/" target="_blank" rel="noopener">developer.apple.com/programs/enroll</a> and sign in with an Apple Account for your business (not a personal one).</li>
    <li>Enroll as an <strong>organization</strong>, not as an individual. An individual account shows your own name in the App Store.</li>
    <li>Enter your D-U-N-S number, legal business name and website, and pay the yearly fee.</li>
    <li>Wait for Apple to confirm your enrollment by email.</li>
</ol>
<x-guide.screenshot label="Apple enrollment: choosing organization" />

<h3 id="apple-invite">Invite YottoCode as Admin</h3>
<ol>
    <li>Sign in to <a href="https://appstoreconnect.apple.com" target="_blank" rel="noopener">App Store Connect</a> and open <strong>Users and Access</strong>.</li>
    <li>Click the add button and enter <strong>{{ config('guides.invite_email') }}</strong>.</li>
    <li>Choose the role <strong>Admin</strong> and send the invite. This also gives us access to your Apple Developer account.</li>
</ol>
<x-guide.screenshot label="App Store Connect: Users and Access, inviting a user as Admin" />

<h2 id="google">Google Play Console account</h2>
<ol>
    <li>Go to <a href="https://play.google.com/console/signup" target="_blank" rel="noopener">play.google.com/console/signup</a> and sign in with your business Google account.</li>
    <li>Choose an <strong>organization</strong> account, not a personal one.</li>
    <li>Enter your D-U-N-S number and business details, pay the one-time fee and verify your identity.</li>
    <li>Wait for Google to confirm your account.</li>
</ol>
<x-guide.screenshot label="Google Play Console sign-up: choosing an organization account" />

<h3 id="google-invite">Invite YottoCode as Admin</h3>
<ol>
    <li>In Play Console, open <strong>Users and permissions</strong> and click <strong>Invite new users</strong>.</li>
    <li>Enter <strong>{{ config('guides.invite_email') }}</strong>.</li>
    <li>Under account permissions, choose <strong>Admin (all permissions)</strong> and send the invite.</li>
</ol>
<x-guide.screenshot label="Play Console: Users and permissions, inviting a user as Admin" />

<p>When you’ve sent an invite, open <strong>Setup</strong> and press <strong>I’ve invited YottoCode</strong> for that store. We accept it and tick it off; the App store accounts step is done when both are accepted.</p>
