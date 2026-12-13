@extends('layouts.app')

@section('title_full', __('Mailbox Auto-Distributor').' - '.$mailbox->name)
@section('body_attrs')@parent data-mailbox_id="{{ $mailbox->id }}"@endsection

@section('sidebar')
    @include('partials/sidebar_menu_toggle')
    @include('mailboxes/sidebar_menu')
@endsection

@section('content')
    <div class="section-heading">{{ __('Mailbox Auto-Distributor') }}</div>

    @include('partials/flash_messages')

    <div class="row-container form-container">
        <div class="row">
            <div class="col-xs-12">
                <form class="form-horizontal margin-top" method="POST" action="{{ route('mailboxautodistributor.mailboxes.settings.save', ['id' => $mailbox->id]) }}">
                    {{ csrf_field() }}
                    <input type="hidden" name="mad_enabled" value="0">
                    @include('mailboxautodistributor::partials.mailbox_settings')
                    <div class="form-group">
                        <div class="col-sm-6 col-sm-offset-2">
                            <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@section('body_bottom')
    @parent
    <script defer src="{{ asset(\Module::getPublicPath('mailboxautodistributor').'/js/mad.js') }}?v=dedicated-settings-1"></script>
@endsection
