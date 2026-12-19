{{-- Card 5.5: the client's Firebase project for push notifications, with YottoCode as Owner. --}}
<p class="yc-guide-lead">Push notifications to your app go through your own Firebase project, a free Google service. You create the project (or use one you already have) and add YottoCode to it. We do the rest.</p>

<h2 id="project">Create a project, or use one you have</h2>
<ol>
    <li>Go to <a href="https://console.firebase.google.com" target="_blank" rel="noopener">console.firebase.google.com</a> and sign in with your business Google account.</li>
    <li>If you already have a Firebase project for your store, you can use it: open it and skip to the next part.</li>
    <li>Otherwise click <strong>Create a project</strong>, give it your store’s name and follow the steps. Turn Google Analytics on if you want app analytics (you can also link it later on the Analytics page).</li>
</ol>
<x-guide.screenshot label="Firebase console: creating a project" />

<h2 id="owner">Add YottoCode as Owner</h2>
<ol>
    <li>In your project, click the gear icon next to <strong>Project overview</strong>, then <strong>Users and permissions</strong>.</li>
    <li>Click <strong>Add member</strong>.</li>
    <li>Enter <strong>{{ config('guides.invite_email') }}</strong> and choose the role <strong>Owner</strong>.</li>
    <li>Click <strong>Add member</strong> and let us know it’s done.</li>
</ol>
<x-guide.screenshot label="Firebase: Users and permissions, adding a member as Owner" />
<p class="yc-guide-note">We need Owner so we can add your iPhone and Android apps to the project and set up push notifications. You stay the project’s owner too, and you can remove us any time.</p>
