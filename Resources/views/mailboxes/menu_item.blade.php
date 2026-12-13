<li @if (Route::currentRouteName() == 'mailboxautodistributor.mailboxes.settings')class="active"@endif>
    <a href="{{ route('mailboxautodistributor.mailboxes.settings', ['id' => $mailbox->id]) }}">
        <i class="glyphicon glyphicon-random"></i> {{ __('Mailbox Auto-Distributor') }}
    </a>
</li>
