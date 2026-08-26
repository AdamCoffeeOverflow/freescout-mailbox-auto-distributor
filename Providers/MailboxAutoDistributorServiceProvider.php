<?php

namespace Modules\MailboxAutoDistributor\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\MailboxAutoDistributor\Services\Settings;

if (!defined('MAILBOXAUTODISTRIBUTOR_MODULE')) {
    define('MAILBOXAUTODISTRIBUTOR_MODULE', 'mailboxautodistributor');
}

class MailboxAutoDistributorServiceProvider extends ServiceProvider
{
    const MAX_POOL_SIZE = 100;

    /** @var array<int,bool> Conversation IDs queued in the current FreeScout lifecycle. */
    protected $queuedLifecycleConversationIds = [];
    const MAX_EXCLUDE_TAGS_LENGTH = 1000;

    /**
     * Boot the application events.
     */
    public function boot()
    {
        $this->registerTranslations();
        $this->registerViews();
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        \Eventy::addFilter('activity_log.available_logs', function ($logs) {
            if (!is_array($logs)) {
                $logs = [];
            }
            $logs[] = 'mailbox_auto_distributor';
            return array_values(array_unique($logs));
        }, 20, 1);

        // FreeScout 1.8.233 route: GET /mailbox/settings/{id}, name mailboxes.update.
        \Eventy::addFilter('javascripts', function ($javascripts) {
            if (\Route::currentRouteName() === 'mailboxes.update') {
                $javascripts[] = \Module::getPublicPath(MAILBOXAUTODISTRIBUTOR_MODULE).'/js/mad.js';
            }
            return array_values(array_unique($javascripts));
        }, 20, 1);

        \Eventy::addAction('mailbox.update.after_signature', [$this, 'mailboxSettingsSection'], 20, 1);
        \Eventy::addFilter('mailbox.settings_validator', [$this, 'mailboxSettingsValidator'], 20, 3);
        \Eventy::addAction('mailbox.settings_before_save', [$this, 'mailboxSettingsBeforeSave'], 20, 2);

        // FreeScout 1.8.233 fires this action after the new conversation is saved and after
        // CustomerCreatedConversation has been dispatched. Do not also hook the pre-save filter:
        // mutating assignment state there changes core notification recipients during creation.
        \Eventy::addAction('conversation.created_by_customer', [$this, 'onConversationCreatedByCustomer'], 20, 3);

        \Eventy::addAction('conversation.moved', [$this, 'onConversationMoved'], 20, 3);

        // Exact FreeScout 1.8.233 Subscription::processEvents() calls this action only after
        // notification recipients/broadcasts have been built. Release this process's waiting
        // outbox rows here; actual assignment still happens later in the scheduler.
        \Eventy::addAction('subscription.process_events', [$this, 'releaseQueuedAfterSubscriptionProcessing'], 100, 1);

        \Eventy::addFilter('schedule', [$this, 'registerSchedule'], 20, 1);
    }

    public function register()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', MAILBOXAUTODISTRIBUTOR_MODULE);

        $this->app->singleton(Settings::class, function () {
            return new Settings();
        });
        $this->app->singleton(\Modules\MailboxAutoDistributor\Services\Assigner::class, function () {
            return new \Modules\MailboxAutoDistributor\Services\Assigner();
        });
        $this->app->singleton(\Modules\MailboxAutoDistributor\Services\PendingProcessor::class, function ($app) {
            return new \Modules\MailboxAutoDistributor\Services\PendingProcessor(
                $app->make(\Modules\MailboxAutoDistributor\Services\Assigner::class)
            );
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\MailboxAutoDistributor\Console\Commands\ProcessPendingAssignments::class,
            ]);
        }
    }

    public function registerSchedule($schedule)
    {
        $minutes = (int)config(MAILBOXAUTODISTRIBUTOR_MODULE.'.pending_process.every_minutes', 1);
        $minutes = max(1, min(60, $minutes));
        $limit = (int)config(MAILBOXAUTODISTRIBUTOR_MODULE.'.pending_process.limit', 50);
        $limit = max(1, min(500, $limit));

        $event = $schedule->command('mailboxautodistributor:process --limit='.$limit);
        if ($minutes === 1) {
            $event->everyMinute();
        } else {
            $event->cron('*/'.$minutes.' * * * *');
        }

        return $schedule;
    }

    public function mailboxSettingsSection($mailbox)
    {
        if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
            return;
        }

        $settings = app(Settings::class);
        $meta = $settings->forMailbox($mailbox);
        $mailboxUserIds = $this->mailboxUserIds($mailbox);
        $mailboxUsers = $mailboxUserIds
            ? \App\User::whereIn('id', $mailboxUserIds)->orderBy('first_name')->orderBy('last_name')->get()
            : collect();

        echo view(MAILBOXAUTODISTRIBUTOR_MODULE.'::partials.mailbox_settings', [
            'mailbox' => $mailbox,
            'mad' => is_array($meta) ? $meta : [],
            'mailbox_users' => $mailboxUsers,
        ])->render();
    }

    public function mailboxSettingsValidator($validator, $mailbox, $request)
    {
        if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
            return $validator;
        }

        $validator->after(function ($validator) use ($mailbox, $request) {
            $enabled = (bool)$request->input('mad_enabled');

            // Hidden/inactive module fields must never veto a core mailbox save.
            if (!$enabled) {
                return;
            }

            $mode = (string)$request->input('mad_mode', 'round_robin');
            if (!in_array($mode, ['round_robin', 'least_open'], true)) {
                $validator->errors()->add('mad_mode', __('Please choose a valid distribution mode.'));
            }

            $usersValid = true;
            $users = $this->normalizePostedIds($request->input('mad_users', []), $usersValid);
            if (!$usersValid) {
                $validator->errors()->add('mad_users', __('Please choose a valid agent selection.'));
            } elseif (count($users) > self::MAX_POOL_SIZE) {
                $validator->errors()->add('mad_users', __('Too many assignees were selected.'));
            }

            $allowedIds = $this->mailboxUserIds($mailbox);
            if ($users && array_diff($users, $allowedIds)) {
                $validator->errors()->add('mad_users', __('One or more selected assignees are not available for this mailbox.'));
            }

            $fallbackRaw = $request->input('mad_fallback_user_id', 0);
            if (!$this->isIntegerInput($fallbackRaw)) {
                $validator->errors()->add('mad_fallback_user_id', __('Please choose a valid fallback assignee.'));
            } else {
                $fallbackId = (int)$fallbackRaw;
                if ($fallbackId > 0 && !in_array($fallbackId, $allowedIds, true)) {
                    $validator->errors()->add('mad_fallback_user_id', __('The fallback assignee is not available for this mailbox.'));
                }
            }

            $this->validateIntegerRange($validator, $request->input('mad_defer_minutes', 5), 1, 60, 'mad_defer_minutes', __('Defer minutes must be between 1 and 60.'));
            $this->validateIntegerRange($validator, $request->input('mad_sticky_days', 60), 1, 365, 'mad_sticky_days', __('Sticky lookback must be between 1 and 365 days.'));

            $excludeTags = $request->input('mad_exclude_tags', '');
            if (!is_string($excludeTags) || mb_strlen($excludeTags) > self::MAX_EXCLUDE_TAGS_LENGTH) {
                $validator->errors()->add('mad_exclude_tags', __('Exclusion tags are too long.'));
            }
        });

        return $validator;
    }

    public function mailboxSettingsBeforeSave($mailbox, $request)
    {
        if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
            return;
        }

        $enabled = (bool)$request->input('mad_enabled');

        $meta = isset($mailbox->meta[MAILBOXAUTODISTRIBUTOR_MODULE])
            ? $mailbox->meta[MAILBOXAUTODISTRIBUTOR_MODULE]
            : [];
        if (!is_array($meta)) {
            $meta = [];
        }

        // Keep core mailbox edits independent from inactive module configuration.
        // Disabling Auto-Distributor also remains safe if stored assignees changed.
        if (!$enabled) {
            $meta['enabled'] = 0;
            $mailbox->setMetaParam(MAILBOXAUTODISTRIBUTOR_MODULE, $meta);
            return;
        }

        $mode = (string)$request->input('mad_mode', 'round_robin');

        $idsValid = true;
        $users = $this->normalizePostedIds($request->input('mad_users', []), $idsValid);
        $allowedIds = $this->mailboxUserIds($mailbox);
        $users = array_values(array_intersect($users, $allowedIds));
        $users = array_slice($users, 0, self::MAX_POOL_SIZE);

        $deferEnabled = (bool)$request->input('mad_defer_enabled');
        $deferMinutes = max(1, min(60, (int)$request->input('mad_defer_minutes', 5)));
        // In-request fallback processing is intentionally disabled on 1.8.233 compatibility builds.
        $webFallback = false;

        $stickyEnabled = (bool)$request->input('mad_sticky_enabled');
        $stickyDays = max(1, min(365, (int)$request->input('mad_sticky_days', 60)));

        $excludeTags = trim((string)$request->input('mad_exclude_tags', ''));
        if (mb_strlen($excludeTags) > self::MAX_EXCLUDE_TAGS_LENGTH) {
            $excludeTags = mb_substr($excludeTags, 0, self::MAX_EXCLUDE_TAGS_LENGTH);
        }

        $fallbackUserId = max(0, (int)$request->input('mad_fallback_user_id', 0));
        if ($fallbackUserId > 0 && !in_array($fallbackUserId, $allowedIds, true)) {
            $fallbackUserId = 0;
        }

        $meta['enabled'] = 1;
        $meta['mode'] = in_array($mode, ['round_robin', 'least_open'], true) ? $mode : 'round_robin';
        $meta['users'] = $users;
        $meta['defer_enabled'] = $deferEnabled ? 1 : 0;
        $meta['defer_minutes'] = $deferMinutes;
        $meta['web_fallback'] = $webFallback ? 1 : 0;
        $meta['sticky_enabled'] = $stickyEnabled ? 1 : 0;
        $meta['sticky_days'] = $stickyDays;
        $meta['exclude_tags'] = $excludeTags;
        $meta['fallback_user_id'] = $fallbackUserId;
        $meta['override_default_assignee'] = (bool)$request->input('mad_override_default_assignee') ? 1 : 0;
        $meta['assign_moved_unassigned'] = (bool)$request->input('mad_assign_moved_unassigned') ? 1 : 0;
        $meta['audit_enabled'] = (bool)$request->input('mad_audit_enabled') ? 1 : 0;

        if (empty($users)
            || (!empty($meta['last_assigned_user_id'])
                && !in_array((int)$meta['last_assigned_user_id'], $users, true))
        ) {
            $meta['last_assigned_user_id'] = 0;
        }

        $mailbox->setMetaParam(MAILBOXAUTODISTRIBUTOR_MODULE, $meta);
    }

    public function onConversationCreatedByCustomer($conversation, $thread = null, $customer = null)
    {
        if (!$conversation instanceof \App\Conversation || empty($conversation->id)) {
            return;
        }

        // Compatibility boundary for FreeScout 1.8.233: never mutate Conversation assignment
        // inside the customer-created lifecycle. FreeScout registers notification events before
        // this action and processes them later. Queue a module-owned pending row only; the
        // scheduler applies the assignment in a separate execution context.
        try {
            $assigner = app(\Modules\MailboxAutoDistributor\Services\Assigner::class);
            if ($assigner->queueIfEnabled($conversation, ['source' => 'customer_created_post_save'])) {
                $this->queuedLifecycleConversationIds[(int)$conversation->id] = true;
            }
        } catch (\Throwable $e) {
            $this->logUnexpected('customer-created enqueue', $e);
        }
    }

    public function onConversationMoved($conversation, $user = null, $prevMailbox = null)
    {
        if (!$conversation instanceof \App\Conversation || empty($conversation->id)) {
            return;
        }

        try {
            $conversationFresh = \App\Conversation::find((int)$conversation->id);
            if (!$conversationFresh || !empty($conversationFresh->user_id)) {
                return;
            }
            if ((int)$conversationFresh->state !== \App\Conversation::STATE_PUBLISHED) {
                return;
            }
            if (!in_array((int)$conversationFresh->status, [
                \App\Conversation::STATUS_ACTIVE,
                \App\Conversation::STATUS_PENDING,
            ], true)) {
                return;
            }

            $mailbox = \App\Mailbox::find((int)$conversationFresh->mailbox_id);
            if (!$mailbox) {
                return;
            }

            $settings = app(Settings::class);
            $meta = $settings->forMailbox($mailbox);
            if (empty($meta['enabled']) || empty($meta['assign_moved_unassigned'])) {
                return;
            }

            $assigner = app(\Modules\MailboxAutoDistributor\Services\Assigner::class);
            if ($assigner->queueIfEnabled($conversationFresh, [
                'source' => 'moved_unassigned',
                'moved_by_user_id' => (is_object($user) && !empty($user->id)) ? (int)$user->id : null,
                'previous_mailbox_id' => (is_object($prevMailbox) && !empty($prevMailbox->id)) ? (int)$prevMailbox->id : null,
            ])) {
                $this->queuedLifecycleConversationIds[(int)$conversationFresh->id] = true;
            }
        } catch (\Throwable $e) {
            $this->logUnexpected('moved-conversation enqueue', $e);
        }
    }

    /**
     * Release only rows enqueued by this PHP process after FreeScout has finished building
     * subscription notifications. This method never mutates Conversation state.
     */
    public function releaseQueuedAfterSubscriptionProcessing($notify = null)
    {
        if (!$this->queuedLifecycleConversationIds) {
            return;
        }

        $ids = array_values(array_unique(array_map('intval', array_keys($this->queuedLifecycleConversationIds))));
        $this->queuedLifecycleConversationIds = [];
        $ids = array_values(array_filter($ids, function ($id) {
            return $id > 0;
        }));
        if (!$ids) {
            return;
        }

        try {
            \Modules\MailboxAutoDistributor\Models\PendingAssignment::whereIn('conversation_id', $ids)
                ->where('status', 'waiting')
                ->update([
                    'status' => 'pending',
                    'reason' => null,
                ]);
        } catch (\Throwable $e) {
            // Rows remain waiting and the scheduler's stale-wait recovery can release them later.
            $this->logUnexpected('post-notification pending release', $e);
        }
    }

    protected function normalizePostedIds($values, &$valid)
    {
        $valid = true;
        if (!is_array($values)) {
            $valid = false;
            return [];
        }

        $ids = [];
        foreach ($values as $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (!$this->isIntegerInput($value) || (int)$value <= 0) {
                $valid = false;
                continue;
            }
            $ids[] = (int)$value;
        }

        return array_values(array_unique($ids));
    }

    protected function mailboxUserIds($mailbox)
    {
        $ids = \DB::table('mailbox_user')
            ->where('mailbox_id', (int)$mailbox->id)
            ->pluck('user_id')
            ->toArray();

        return array_values(array_unique(array_map('intval', $ids)));
    }

    protected function isIntegerInput($value)
    {
        if (is_int($value)) {
            return true;
        }
        return is_string($value) && preg_match('/^-?\d+$/', $value) === 1;
    }

    protected function validateIntegerRange($validator, $value, $min, $max, $field, $message)
    {
        if (!$this->isIntegerInput($value) || (int)$value < $min || (int)$value > $max) {
            $validator->errors()->add($field, $message);
        }
    }

    protected function logUnexpected($operation, \Throwable $e)
    {
        try {
            \Log::error(
                '[MailboxAutoDistributor] '.$operation.' failed: '.get_class($e).' code='.(string)$e->getCode()
            );
        } catch (\Throwable $ignored) {
            // Logging must not break mailbox processing.
        }
    }

    protected function registerTranslations()
    {
        $langPath = resource_path('lang/modules/'.MAILBOXAUTODISTRIBUTOR_MODULE);
        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, MAILBOXAUTODISTRIBUTOR_MODULE);
        } else {
            $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', MAILBOXAUTODISTRIBUTOR_MODULE);
        }
    }

    protected function registerViews()
    {
        $viewPath = resource_path('views/modules/'.MAILBOXAUTODISTRIBUTOR_MODULE);
        $sourcePath = __DIR__.'/../Resources/views';
        $this->loadViewsFrom([$viewPath, $sourcePath], MAILBOXAUTODISTRIBUTOR_MODULE);
    }
}
