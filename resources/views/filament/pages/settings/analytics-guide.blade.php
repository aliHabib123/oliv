{{-- Card 8.11: link the client's Firebase project to a GA4 property, and where its property ID is. --}}
<ol class="list-decimal space-y-3 ps-5 text-sm text-gray-700 dark:text-gray-200" data-analytics-guide>
    <li>
        Open <a href="https://console.firebase.google.com" target="_blank" rel="noopener" class="font-medium text-primary-600 underline dark:text-primary-400">console.firebase.google.com</a>
        and your project{!! $projectId ? ' (<strong>'.e($projectId).'</strong>)' : '' !!}: the same one your push notifications use.
    </li>
    <li>
        Click the gear icon next to <strong>Project overview</strong>, then <strong>Project settings</strong> &gt; <strong>Integrations</strong>.
        On <strong>Google Analytics</strong>, click <strong>Enable</strong> (or <strong>Manage</strong> if it is on already), pick your Google Analytics account
        and let Firebase create a property, or choose one you have. Your iPhone and Android apps join it on their own.
    </li>
    <li>
        Find the property ID: in <a href="https://analytics.google.com" target="_blank" rel="noopener" class="font-medium text-primary-600 underline dark:text-primary-400">Google Analytics</a>,
        click <strong>Admin</strong> (gear, bottom left), then <strong>Property details</strong>. The <strong>Property ID</strong> is a number like 123456789, at the top right.
        It is not the measurement ID that starts with G-.
    </li>
    <li>Paste it above, keep the switch on and save.</li>
</ol>
