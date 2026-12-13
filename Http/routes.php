<?php

use Illuminate\Support\Facades\Route;

Route::group([
    'middleware' => ['web', 'auth'],
    'prefix' => \Helper::getSubdirectory(),
    'namespace' => 'Modules\MailboxAutoDistributor\Http\Controllers',
], function () {
    Route::get('/mailbox/settings/{id}/auto-distributor', 'MailboxSettingsController@edit')
        ->name('mailboxautodistributor.mailboxes.settings');
    Route::post('/mailbox/settings/{id}/auto-distributor', 'MailboxSettingsController@save')
        ->name('mailboxautodistributor.mailboxes.settings.save');
});
