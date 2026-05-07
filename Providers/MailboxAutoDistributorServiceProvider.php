<?php

namespace Modules\MailboxAutoDistributor\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\MailboxAutoDistributor\Services\Settings;

if (!defined('MAILBOXAUTODISTRIBUTOR_MODULE')) {
    define('MAILBOXAUTODISTRIBUTOR_MODULE', 'mailboxautodistributor');
}

class MailboxAutoDistributorServiceProvider extends ServiceProvider
{
    /**
     * Boot the application events.
     */
    public function boot()
    {
        $this->registerTranslations();
        $this->registerViews();

        // Migrations.
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');

        // Make the module audit category available in FreeScout's Manage > Logs screen.
        \Eventy::addFilter('activity_log.available_logs', function ($logs) {
            if (!is_array($logs)) {
                $logs = [];
            }
            $logs[] = 'mailbox_auto_distributor';
            return array_values(array_unique($logs));
        }, 20, 1);

        // Page-specific JS (CSP-safe external script).
        \Eventy::addFilter('javascripts', function ($javascripts) {
            try {
                // Mailbox settings screen (GET edit + POST update). FreeScout route names may vary by version,
                // so we use path matching for maximum compatibility.
                if (\Request::is('mailboxes/*')) {
                    $javascripts[] = \Module::getPublicPath(MAILBOXAUTODISTRIBUTOR_MODULE) . '/js/mad.js';
                }
            } catch (\Throwable $e) {
                // Ignore.
            }
            return $javascripts;
        }, 20, 1);

        // Mailbox settings UI.
        \Eventy::addAction('mailbox.update.after_signature', [$this, 'mailboxSettingsSection'], 20, 1);

        // Validation and persistence for mailbox settings form.
        \Eventy::addFilter('mailbox.settings_validator', [$this, 'mailboxSettingsValidator'], 20, 3);
        \Eventy::addAction('mailbox.settings_before_save', [$this, 'mailboxSettingsBeforeSave'], 20, 2);

        // Auto-assign on incoming customer conversation.
        // FreeScout triggers both a filter and an action for this hook.
        // We hook into both for maximum compatibility across versions and to ensure
        // assignment happens before folder counters are updated when possible.
        \Eventy::addFilter('conversation.created_by_customer', function ($conversation, $thread = null, $customer = null) {
            $this->onConversationCreatedByCustomer($conversation, $thread, $customer);
            return $conversation;
        }, 20, 3);

        \Eventy::addAction('conversation.created_by_customer', [$this, 'onConversationCreatedByCustomer'], 20, 3);

        // Optional auto-assign when a moved conversation lands unassigned in the destination mailbox.
        \Eventy::addAction('conversation.moved', [$this, 'onConversationMoved'], 20, 3);

        // Scheduler integration for deferred processing.
        // FreeScout expects a system cron running `php artisan schedule:run`.
        \Eventy::addFilter('schedule', function ($schedule) {
            try {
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
            } catch (\Throwable $e) {
                // Ignore.
            }
            return $schedule;
        });
    }

    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../Config/config.php', MAILBOXAUTODISTRIBUTOR_MODULE);

        // Bind services.
        $this->app->singleton(Settings::class, function () {
            return new Settings();
        });
        $this->app->singleton(\Modules\MailboxAutoDistributor\Services\Assigner::class, function () {
            return new \Modules\MailboxAutoDistributor\Services\Assigner();
        });

        $this->app->singleton(\Modules\MailboxAutoDistributor\Services\PendingProcessor::class, function ($app) {
            return new \Modules\MailboxAutoDistributor\Services\PendingProcessor($app->make(\Modules\MailboxAutoDistributor\Services\Assigner::class));
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\MailboxAutoDistributor\Console\Commands\ProcessPendingAssignments::class,
            ]);
        }
    }

    public function mailboxSettingsSection($mailbox)
    {
        if (!\Auth::check()) {
            return;
        }
        // Only allow users who can update mailbox settings.
        if (!\Auth::user()->can('updateSettings', $mailbox)) {
            return;
        }

        /** @var Settings $settings */
        $settings = app(Settings::class);
        $meta = $settings->forMailbox($mailbox);

        echo view(MAILBOXAUTODISTRIBUTOR_MODULE . '::partials/mailbox_settings', [
            'mailbox' => $mailbox,
            'mad' => is_array($meta) ? $meta : [],
        ])->render();
    }

    public function mailboxSettingsValidator($validator, $mailbox, $request)
    {
        // Only validate if the user can update settings (same as core gate).
        if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
            return $validator;
        }

        $enabled = (bool)$request->input('mad_enabled');

        if ($enabled) {
            $validator->after(function ($validator) use ($request) {
                $users = $request->input('mad_users', []);
                if (!is_array($users)) {
                    $validator->errors()->add('mad_users', __('Please choose a valid agent selection.'));
                }

                $mode = $request->input('mad_mode');
                if (!in_array($mode, ['round_robin', 'least_open'], true)) {
                    $validator->errors()->add('mad_mode', __('Please choose a valid distribution mode.'));
                }
            });
        }

        return $validator;
    }

    public function mailboxSettingsBeforeSave($mailbox, $request)
    {
        if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
            return;
        }

        $enabled = (bool)$request->input('mad_enabled');
        $mode = $request->input('mad_mode', 'round_robin');
        $users = $request->input('mad_users', []);

        $deferEnabled = (bool)$request->input('mad_defer_enabled');
        $deferMinutes = (int)$request->input('mad_defer_minutes', 5);
        $deferMinutes = max(1, min(60, $deferMinutes));
        $webFallback = (bool)$request->input('mad_web_fallback');

        $stickyEnabled = (bool)$request->input('mad_sticky_enabled');
        $stickyDays = (int)$request->input('mad_sticky_days', 60);
        $stickyDays = max(1, min(365, $stickyDays));

        $excludeTags = (string)$request->input('mad_exclude_tags', '');

        $overrideDefaultAssignee = (bool)$request->input('mad_override_default_assignee');

        $assignMovedUnassigned = (bool)$request->input('mad_assign_moved_unassigned');

        $fallbackUserId = (int)$request->input('mad_fallback_user_id', 0);

        $auditEnabled = (bool)$request->input('mad_audit_enabled');

        if (!is_array($users)) {
            $users = [];
        }

        // Normalize IDs.
        $users = array_values(array_unique(array_map('intval', $users)));
        $users = array_values(array_filter($users, function ($id) {
            return $id > 0;
        }));

        $meta = $mailbox->meta[MAILBOXAUTODISTRIBUTOR_MODULE] ?? [];
        if (!is_array($meta)) {
            $meta = [];
        }

        $meta['enabled'] = $enabled ? 1 : 0;
        $meta['mode'] = in_array($mode, ['round_robin', 'least_open'], true) ? $mode : 'round_robin';
        $meta['users'] = $users;

        $meta['defer_enabled'] = $deferEnabled ? 1 : 0;
        $meta['defer_minutes'] = $deferMinutes;
        $meta['web_fallback'] = $webFallback ? 1 : 0;

        $meta['sticky_enabled'] = $stickyEnabled ? 1 : 0;
        $meta['sticky_days'] = $stickyDays;

        $meta['exclude_tags'] = trim($excludeTags);

        $meta['fallback_user_id'] = $fallbackUserId > 0 ? $fallbackUserId : 0;

        $meta['override_default_assignee'] = $overrideDefaultAssignee ? 1 : 0;

        $meta['assign_moved_unassigned'] = $assignMovedUnassigned ? 1 : 0;

        $meta['audit_enabled'] = $auditEnabled ? 1 : 0;

        // If the pool is intentionally cleared, or the saved pointer is no longer in the pool, reset it.
        if (empty($users)) {
            $meta['last_assigned_user_id'] = 0;
        } elseif (!empty($meta['last_assigned_user_id'])
            && !in_array((int)$meta['last_assigned_user_id'], $users, true)
        ) {
            $meta['last_assigned_user_id'] = 0;
        }

        $mailbox->setMetaParam(MAILBOXAUTODISTRIBUTOR_MODULE, $meta);
    }

    /**
     * Triggers mailbox-scoped deferred-assignment processing when enabled and attempts automatic assignment for the conversation.
     *
     * If the mailbox's auto-distributor settings have defer and web fallback enabled, this will initiate a mailbox-scoped web-fallback run
     * (rate-limited to once per 60 seconds) that processes up to 20 pending assignments, then invokes the assigner to assign the provided conversation
     * if auto-assignment is enabled for that mailbox.
     *
     * @param mixed $conversation The conversation model created by a customer.
     * @param mixed|null $thread Optional thread model associated with the conversation.
     * @param mixed|null $customer Optional customer model who created the conversation.
     */
    public function onConversationCreatedByCustomer($conversation, $thread = null, $customer = null)
    {
        static $handledConversationIds = [];

        $conversationKey = null;
        if (is_object($conversation) && isset($conversation->id) && (int)$conversation->id > 0) {
            $conversationKey = 'id:' . (int)$conversation->id;
        } elseif (is_array($conversation) && !empty($conversation['id'])) {
            $conversationKey = 'id:' . (int)$conversation['id'];
        } elseif (is_object($conversation)) {
            $conversationKey = 'obj:' . spl_object_hash($conversation);
        }

        if ($conversationKey !== null) {
            if (isset($handledConversationIds[$conversationKey])) {
                return;
            }
            $handledConversationIds[$conversationKey] = true;
        }

        // Optional "web fallback" processing for deferred assignments (for installs without cron).
        try {
            $mailbox = \App\Mailbox::find((int)$conversation->mailbox_id);
            if ($mailbox) {
                $meta = $mailbox->meta[MAILBOXAUTODISTRIBUTOR_MODULE] ?? [];
                if (is_array($meta) && !empty($meta['defer_enabled']) && !empty($meta['web_fallback'])) {
                    $mailboxId = (int)$mailbox->id;
                    $key = 'mad_web_fallback_process_'.$mailboxId;
                    if (\Cache::add($key, 1, 60)) {
                        /** @var \Modules\MailboxAutoDistributor\Services\PendingProcessor $processor */
                        $processor = app(\Modules\MailboxAutoDistributor\Services\PendingProcessor::class);
                        $processor->processDue(20);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Ignore.
        }

        /** @var \Modules\MailboxAutoDistributor\Services\Assigner $assigner */
        $assigner = app(\Modules\MailboxAutoDistributor\Services\Assigner::class);
        $assigner->assignIfEnabled($conversation);
    }


    /**
     * Optionally distributes conversations that become unassigned after being moved into this mailbox.
     *
     * This only runs when the destination mailbox setting is enabled. It keeps manual assignments intact
     * and uses the existing assignment pipeline, including Workflows-first defer mode, sticky assignment,
     * exclusions, fallback assignee, and audit logging.
     *
     * @param mixed $conversation Conversation moved into a destination mailbox.
     * @param mixed|null $user User who moved the conversation.
     * @param mixed|null $prevMailbox Previous mailbox model.
     */
    public function onConversationMoved($conversation, $user = null, $prevMailbox = null)
    {
        static $handledConversationIds = [];

        if (!is_object($conversation) || empty($conversation->id)) {
            return;
        }

        $conversationId = (int)$conversation->id;
        if ($conversationId <= 0 || isset($handledConversationIds[$conversationId])) {
            return;
        }
        $handledConversationIds[$conversationId] = true;

        try {
            /** @var \App\Conversation|null $conversationFresh */
            $conversationFresh = \App\Conversation::find($conversationId);
            if (!$conversationFresh) {
                return;
            }

            // Only react when the moved ticket is still unassigned in the destination mailbox.
            if (!empty($conversationFresh->user_id)) {
                return;
            }

            // Keep this focused on normal open mailbox queues.
            if ((int)$conversationFresh->state !== \App\Conversation::STATE_PUBLISHED) {
                return;
            }

            if (!in_array((int)$conversationFresh->status, [
                \App\Conversation::STATUS_ACTIVE,
                \App\Conversation::STATUS_PENDING,
            ], true)) {
                return;
            }

            /** @var \App\Mailbox|null $mailbox */
            $mailbox = \App\Mailbox::find((int)$conversationFresh->mailbox_id);
            if (!$mailbox) {
                return;
            }

            /** @var Settings $settings */
            $settings = app(Settings::class);
            $meta = $settings->forMailbox($mailbox);
            if (empty($meta['enabled']) || empty($meta['assign_moved_unassigned'])) {
                return;
            }

            /** @var \Modules\MailboxAutoDistributor\Services\Assigner $assigner */
            $assigner = app(\Modules\MailboxAutoDistributor\Services\Assigner::class);
            $assigner->assignIfEnabled($conversationFresh, [
                'source' => 'moved_unassigned',
                'moved_by_user_id' => (is_object($user) && !empty($user->id)) ? (int)$user->id : null,
                'previous_mailbox_id' => (is_object($prevMailbox) && !empty($prevMailbox->id)) ? (int)$prevMailbox->id : null,
            ]);
        } catch (\Throwable $e) {
            \Helper::logException($e);
        }
    }

    protected function registerTranslations()
    {
        $langPath = resource_path('lang/modules/' . MAILBOXAUTODISTRIBUTOR_MODULE);

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, MAILBOXAUTODISTRIBUTOR_MODULE);
        } else {
            $this->loadTranslationsFrom(__DIR__ . '/../Resources/lang', MAILBOXAUTODISTRIBUTOR_MODULE);
        }
    }

    protected function registerViews()
    {
        $viewPath = resource_path('views/modules/' . MAILBOXAUTODISTRIBUTOR_MODULE);
        $sourcePath = __DIR__ . '/../Resources/views';

        $this->loadViewsFrom([$viewPath, $sourcePath], MAILBOXAUTODISTRIBUTOR_MODULE);
    }
}
