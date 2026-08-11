<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAttemptsToMailboxAutoDistributorPendingTable extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('mailbox_auto_distributor_pending')
            || Schema::hasColumn('mailbox_auto_distributor_pending', 'attempts')
        ) {
            return;
        }

        Schema::table('mailbox_auto_distributor_pending', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down()
    {
        if (!Schema::hasTable('mailbox_auto_distributor_pending')
            || !Schema::hasColumn('mailbox_auto_distributor_pending', 'attempts')
        ) {
            return;
        }

        Schema::table('mailbox_auto_distributor_pending', function (Blueprint $table) {
            $table->dropColumn('attempts');
        });
    }
}
