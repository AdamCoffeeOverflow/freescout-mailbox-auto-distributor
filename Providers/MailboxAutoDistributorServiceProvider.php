<?php

namespace Modules\MailboxAutoDistributor\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\MailboxAutoDistributor\Services\Settings;

if (!defined('MAILBOXAUTODISTRIBUTOR_MODULE')) {
    define('MAILBOXAUTODISTRIBUTOR_MODULE', 'mailboxautodistributor');
}

class MailboxAutoDistributorServiceProvider extends ServiceProvider
{
    /** @var array<int,bool> Conversation IDs queued in the current FreeScout lifecycle. */
    protected $queuedLifecycleConversationIds = [];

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

        // Keep settings independent of the core Edit Mailbox form and its UI layout.
        $this->loadRoutesFrom(__DIR__.'/../Http/routes.php');
        \Eventy::addAction('mailboxes.settings.menu', function ($mailbox) {
            if (!\Auth::check() || !\Auth::user()->can('updateSettings', $mailbox)) {
                return;
            }
            echo view(MAILBOXAUTODISTRIBUTOR_MODULE.'::mailboxes.menu_item', ['mailbox' => $mailbox])->render();
        }, 20, 1);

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
